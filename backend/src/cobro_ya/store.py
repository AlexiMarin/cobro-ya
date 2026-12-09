"""DynamoDB single-table access.

Items:
    MERCHANT#{id} / PROFILE          merchant profile (secrets encrypted with KMS)
    TOKEN#{sha256} / TOKEN           site token hash -> merchant id
    MERCHANT#{id} / CHARGE#{id}      charge; GSI1PK=PENDING and GSI1SK=next check time while it can still be paid
    MERCHANT#{id} / IDEM#{key}       idempotency of charge creation
    PEYREF#{pey id} / REF            pey identifier (QR id, transaction id, payment link id) -> charge
    MERCHANT#{id} / WEBHOOK#{id}     pey webhook deliveries already processed
    SHOP#{domain} / SHOP             Shopify shop: merchant id, OAuth tokens (encrypted with KMS), payment window
"""

import time
from decimal import Decimal

from boto3.dynamodb.conditions import Key
from boto3.dynamodb.types import TypeSerializer
from botocore.exceptions import ClientError

from cobro_ya import aws, config

PENDING = "PENDING"
CHARGE_TTL_SECONDS = 90 * 24 * 3600
IDEMPOTENCY_TTL_SECONDS = 2 * 24 * 3600
WEBHOOK_TTL_SECONDS = 7 * 24 * 3600

_serializer = TypeSerializer()


def merchant_key(merchant_id: str) -> dict:
    """Return the key of a merchant profile."""
    return {"pk": f"MERCHANT#{merchant_id}", "sk": "PROFILE"}


def charge_key(merchant_id: str, charge_id: str) -> dict:
    """Return the key of a charge."""
    return {"pk": f"MERCHANT#{merchant_id}", "sk": f"CHARGE#{charge_id}"}


def plain(item: dict | None) -> dict | None:
    """Convert DynamoDB Decimals into int (or float) values."""
    if item is None:
        return None
    return {key: _plain_value(value) for key, value in item.items()}


def _plain_value(value):
    if isinstance(value, Decimal):
        return int(value) if value == value.to_integral_value() else float(value)
    if isinstance(value, set):
        return sorted(value)
    return value


def _put(item: dict, condition: str | None = None) -> dict:
    entry = {"TableName": config.table_name(), "Item": {k: _serializer.serialize(v) for k, v in item.items()}}
    if condition:
        entry["ConditionExpression"] = condition
    return {"Put": entry}


def _is_conditional_failure(error: ClientError) -> bool:
    return error.response["Error"]["Code"] in {"ConditionalCheckFailedException", "TransactionCanceledException"}


def create_merchant(profile: dict, token_hash: str) -> None:
    """Store a new merchant and its token hash atomically."""
    merchant_id = profile["merchantId"]
    aws.dynamodb_client().transact_write_items(
        TransactItems=[
            _put({**merchant_key(merchant_id), **profile}, "attribute_not_exists(pk)"),
            _put({"pk": f"TOKEN#{token_hash}", "sk": "TOKEN", "merchantId": merchant_id}, "attribute_not_exists(pk)"),
        ]
    )


def get_merchant(merchant_id: str) -> dict | None:
    """Return a merchant profile."""
    return plain(aws.table().get_item(Key=merchant_key(merchant_id)).get("Item"))


def merchant_id_for_token(token_hash: str) -> str | None:
    """Return the merchant that owns a site token hash."""
    item = aws.table().get_item(Key={"pk": f"TOKEN#{token_hash}", "sk": "TOKEN"}).get("Item")
    return item["merchantId"] if item else None


def update_merchant(merchant_id: str, fields: dict, remove: tuple[str, ...] = ()) -> None:
    """Set (and optionally remove) attributes of a merchant profile."""
    fields = {**fields, "updatedAt": int(time.time())}
    names = {f"#f{i}": name for i, name in enumerate(fields)}
    values = {f":v{i}": value for i, value in enumerate(fields.values())}
    expression = "SET " + ", ".join(f"#f{i} = :v{i}" for i in range(len(fields)))
    if remove:
        names.update({f"#r{i}": name for i, name in enumerate(remove)})
        expression += " REMOVE " + ", ".join(f"#r{i}" for i in range(len(remove)))
    aws.table().update_item(
        Key=merchant_key(merchant_id),
        UpdateExpression=expression,
        ExpressionAttributeNames=names,
        ExpressionAttributeValues=values,
        ConditionExpression="attribute_exists(pk)",
    )


def reserve_idempotency(merchant_id: str, key: str) -> dict | None:
    """Reserve an idempotency key. Return None when reserved now, or the existing record."""
    item = {
        "pk": f"MERCHANT#{merchant_id}",
        "sk": f"IDEM#{key}",
        "state": "pending",
        "ttl": int(time.time()) + IDEMPOTENCY_TTL_SECONDS,
    }
    try:
        aws.table().put_item(Item=item, ConditionExpression="attribute_not_exists(pk)")
        return None
    except ClientError as error:
        if not _is_conditional_failure(error):
            raise
    existing = aws.table().get_item(Key={"pk": item["pk"], "sk": item["sk"]}, ConsistentRead=True).get("Item")
    return plain(existing) or {"state": "pending"}


def complete_idempotency(merchant_id: str, key: str, charge_id: str, qr_image: str | None) -> None:
    """Link an idempotency key to the charge it created. The QR image is kept here because it is written once."""
    fields = {":state": "done", ":charge": charge_id}
    expression = "SET #state = :state, chargeId = :charge"
    if qr_image:
        fields[":image"] = qr_image
        expression += ", qrImage = :image"
    aws.table().update_item(
        Key={"pk": f"MERCHANT#{merchant_id}", "sk": f"IDEM#{key}"},
        UpdateExpression=expression,
        ExpressionAttributeNames={"#state": "state"},
        ExpressionAttributeValues=fields,
    )


def get_idempotency(merchant_id: str, key: str) -> dict | None:
    """Return an idempotency record, or None when the key was never used."""
    item = aws.table().get_item(Key={"pk": f"MERCHANT#{merchant_id}", "sk": f"IDEM#{key}"}, ConsistentRead=True)
    return plain(item.get("Item"))


def release_idempotency(merchant_id: str, key: str) -> None:
    """Free an idempotency key whose charge could not be created, so the caller can retry."""
    aws.table().delete_item(Key={"pk": f"MERCHANT#{merchant_id}", "sk": f"IDEM#{key}"})


def create_charge(charge: dict, pey_ref: str) -> None:
    """Store a charge and the lookup from its pey identifier atomically."""
    merchant_id = charge["merchantId"]
    expires_ttl = int(time.time()) + CHARGE_TTL_SECONDS
    aws.dynamodb_client().transact_write_items(
        TransactItems=[
            _put({**charge_key(merchant_id, charge["chargeId"]), **charge, "ttl": expires_ttl},
                 "attribute_not_exists(pk)"),
            _put({"pk": f"PEYREF#{pey_ref}", "sk": "REF", "merchantId": merchant_id,
                  "chargeId": charge["chargeId"], "ttl": expires_ttl}),
        ]
    )


def get_charge(merchant_id: str, charge_id: str) -> dict | None:
    """Return a charge."""
    return plain(aws.table().get_item(Key=charge_key(merchant_id, charge_id), ConsistentRead=True).get("Item"))


def find_reference(pey_ref: str) -> dict | None:
    """Return merchantId and chargeId for a pey identifier."""
    return plain(aws.table().get_item(Key={"pk": f"PEYREF#{pey_ref}", "sk": "REF"}).get("Item"))


def record_payment(merchant_id: str, charge_id: str, transaction_id: str, amount_cents: int,
                   paid_at: int) -> dict | None:
    """Add a pey transaction to a charge once. Return the updated charge, or None if it was already recorded."""
    try:
        result = aws.table().update_item(
            Key=charge_key(merchant_id, charge_id),
            UpdateExpression=(
                "ADD paidAmountCents :amount, transactionIds :ids SET lastTransactionId = :tx, paidAt = :at"
            ),
            ConditionExpression=(
                "attribute_exists(pk) AND "
                "(attribute_not_exists(transactionIds) OR NOT contains(transactionIds, :tx))"
            ),
            ExpressionAttributeValues={":amount": amount_cents, ":ids": {transaction_id}, ":tx": transaction_id,
                                       ":at": paid_at},
            ReturnValues="ALL_NEW",
        )
    except ClientError as error:
        if _is_conditional_failure(error):
            return None
        raise
    return plain(result["Attributes"])


def set_charge_status(merchant_id: str, charge_id: str, status: str, keep_pending: bool) -> None:
    """Change the status of a charge and, when it can no longer be paid, take it out of the pending index."""
    expression = "SET #status = :status"
    if not keep_pending:
        expression += " REMOVE GSI1PK, GSI1SK"
    aws.table().update_item(
        Key=charge_key(merchant_id, charge_id),
        UpdateExpression=expression,
        ExpressionAttributeNames={"#status": "status"},
        ExpressionAttributeValues={":status": status},
    )


def update_charge(merchant_id: str, charge_id: str, fields: dict) -> None:
    """Set attributes of an existing charge."""
    names = {f"#f{i}": name for i, name in enumerate(fields)}
    values = {f":v{i}": value for i, value in enumerate(fields.values())}
    aws.table().update_item(
        Key=charge_key(merchant_id, charge_id),
        UpdateExpression="SET " + ", ".join(f"#f{i} = :v{i}" for i in range(len(fields))),
        ExpressionAttributeNames=names,
        ExpressionAttributeValues=values,
        ConditionExpression="attribute_exists(pk)",
    )


def schedule_check(merchant_id: str, charge_id: str, next_check_at: int) -> None:
    """Set when the reconciler should look at a charge again."""
    aws.table().update_item(
        Key=charge_key(merchant_id, charge_id),
        UpdateExpression="SET GSI1PK = :pending, GSI1SK = :at ADD checks :one",
        ExpressionAttributeValues={":pending": PENDING, ":at": next_check_at, ":one": 1},
    )


def due_charges(now: int, limit: int = 50) -> list[dict]:
    """Return the keys of pending charges whose next check time has passed."""
    result = aws.table().query(
        IndexName="GSI1",
        KeyConditionExpression=Key("GSI1PK").eq(PENDING) & Key("GSI1SK").lte(now),
        Limit=limit,
    )
    return [plain(item) for item in result.get("Items", [])]


def set_notify_status(merchant_id: str, charge_id: str, status: str) -> None:
    """Record the outcome of the last notification to the store."""
    aws.table().update_item(
        Key=charge_key(merchant_id, charge_id),
        UpdateExpression="SET notifyStatus = :status, notifiedAt = :at",
        ExpressionAttributeValues={":status": status, ":at": int(time.time())},
    )


def webhook_seen(merchant_id: str, webhook_id: str) -> bool:
    """Tell whether a pey webhook delivery was already processed."""
    item = aws.table().get_item(Key={"pk": f"MERCHANT#{merchant_id}", "sk": f"WEBHOOK#{webhook_id}"}).get("Item")
    return item is not None


def mark_webhook_seen(merchant_id: str, webhook_id: str) -> None:
    """Remember a processed pey webhook delivery for a week."""
    aws.table().put_item(Item={
        "pk": f"MERCHANT#{merchant_id}",
        "sk": f"WEBHOOK#{webhook_id}",
        "ttl": int(time.time()) + WEBHOOK_TTL_SECONDS,
    })


def shop_key(shop: str) -> dict:
    """Return the key of a Shopify shop."""
    return {"pk": f"SHOP#{shop}", "sk": "SHOP"}


def get_shop(shop: str) -> dict | None:
    """Return a Shopify shop."""
    return plain(aws.table().get_item(Key=shop_key(shop), ConsistentRead=True).get("Item"))


def save_shop(shop: str, fields: dict) -> None:
    """Create or update a Shopify shop with the given attributes (used after OAuth)."""
    fields = {**fields, "shop": shop, "updatedAt": int(time.time())}
    names = {f"#f{i}": name for i, name in enumerate(fields)}
    values = {f":v{i}": value for i, value in enumerate(fields.values())}
    values[":now"] = fields["updatedAt"]
    expression = "SET " + ", ".join(f"#f{i} = :v{i}" for i in range(len(fields)))
    expression += ", installedAt = if_not_exists(installedAt, :now)"
    aws.table().update_item(
        Key=shop_key(shop),
        UpdateExpression=expression,
        ExpressionAttributeNames=names,
        ExpressionAttributeValues=values,
    )


def update_shop(shop: str, fields: dict) -> None:
    """Set attributes of an existing Shopify shop."""
    fields = {**fields, "updatedAt": int(time.time())}
    names = {f"#f{i}": name for i, name in enumerate(fields)}
    values = {f":v{i}": value for i, value in enumerate(fields.values())}
    aws.table().update_item(
        Key=shop_key(shop),
        UpdateExpression="SET " + ", ".join(f"#f{i} = :v{i}" for i in range(len(fields))),
        ExpressionAttributeNames=names,
        ExpressionAttributeValues=values,
        ConditionExpression="attribute_exists(pk)",
    )


def forget_shop_tokens(shop: str) -> None:
    """Delete the OAuth tokens of a shop that uninstalled the app; its merchant link and settings are kept."""
    aws.table().update_item(
        Key=shop_key(shop),
        UpdateExpression="REMOVE accessToken, refreshToken, accessTokenExpiresAt, refreshTokenExpiresAt "
                         "SET uninstalledAt = :now",
        ExpressionAttributeValues={":now": int(time.time())},
    )


def delete_shop(shop: str) -> None:
    """Delete everything stored about a shop (shop/redact)."""
    aws.table().delete_item(Key=shop_key(shop))

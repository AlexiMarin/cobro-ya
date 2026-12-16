"""Charges: creation in pey, payment recording and notification to the store."""

import json
import re
import time

from cobro_ya import aws, config, crypto, ids, log, store
from cobro_ya.errors import ApiError
from cobro_ya.pey import PeyClient, PeyError

METHOD_QR = "qr"
METHOD_PUSH = "pn"
METHOD_LINK = "link"
METHODS = {METHOD_QR, METHOD_PUSH, METHOD_LINK}
# Idempotency key of the pey payment page of a Shopify order: "shopify:{orderId}" + this suffix.
SHOPIFY_LINK_KEY_SUFFIX = ":link"
MIN_EXPIRATION = 360
MAX_EXPIRATION = 3600
CONCEPT_MAX_LENGTH = 40
FIRST_CHECK_DELAY = 60
FINAL_CHECK_DELAY = 600
AMOUNT_TOLERANCE_CENTS = 1


def pey_client(merchant: dict) -> PeyClient:
    """Return a pey client with the decrypted API key of a merchant."""
    return PeyClient(crypto.decrypt(merchant["apiKey"], merchant["merchantId"], "apiKey"))


def validate_request(body: dict) -> dict:
    """Validate and normalize a charge request, or raise a 400 error."""
    method = str(body.get("method", ""))
    if method not in METHODS:
        raise ApiError(400, "INVALID_PARAMETER", "method must be qr, pn or link.")

    try:
        amount_cents = round(float(body.get("amount")) * 100)
    except (TypeError, ValueError) as exc:
        raise ApiError(400, "INVALID_AMOUNT", "amount must be a number.") from exc
    if amount_cents <= 0 or amount_cents > 100_000_000:
        raise ApiError(400, "INVALID_AMOUNT", "amount must be greater than 0 and up to 1,000,000.")

    currency = str(body.get("currency") or "MXN").upper()
    if currency != "MXN":
        raise ApiError(400, "INVALID_PARAMETER", "Only MXN is supported.")

    concept = re.sub(r"[^A-Za-z0-9 .,#\-]", "", str(body.get("concept") or ""))[:CONCEPT_MAX_LENGTH].strip()
    num_ref = str(body.get("numRef") or "0")
    if not re.fullmatch(r"[0-9]{1,7}", num_ref):
        raise ApiError(400, "INVALID_PARAMETER", "numRef must have 1 to 7 digits.")

    try:
        expiration = int(body.get("expiration") or 600)
    except (TypeError, ValueError) as exc:
        raise ApiError(400, "INVALID_PARAMETER", "expiration must be a number of seconds.") from exc

    request = {
        "orderId": str(body.get("orderId") or "")[:64],
        "method": method,
        "amountCents": amount_cents,
        "currency": currency,
        "concept": concept or "Pago",
        "numRef": num_ref,
        "expiration": min(MAX_EXPIRATION, max(MIN_EXPIRATION, expiration)),
    }

    if method == METHOD_PUSH:
        phone = re.sub(r"\D+", "", str(body.get("phoneNumber") or ""))[-10:]
        if len(phone) != 10:
            raise ApiError(400, "INVALID_PARAMETER", "phoneNumber must have 10 digits.")
        request["phoneNumber"] = phone

    if method == METHOD_LINK:
        for field in ("successUrl", "backUrl"):
            url = str(body.get(field) or "")
            if not url.startswith("https://"):
                raise ApiError(400, "INVALID_PARAMETER", f"{field} must be an HTTPS URL.")
            request[field] = url

    return request


def create(merchant: dict, body: dict, idempotency_key: str, extra: dict | None = None) -> dict:
    """Create a charge in pey and store it. A repeated idempotency key returns the charge it created.

    extra holds channel fields stored with the charge, such as {"channel": "shopify", "shopDomain": ...}.
    """
    request = validate_request(body)
    merchant_id = merchant["merchantId"]

    if idempotency_key:
        existing = store.reserve_idempotency(merchant_id, idempotency_key)
        if existing is not None:
            if existing.get("state") != "done":
                raise ApiError(409, "IN_PROGRESS", "This charge is being created. Retry in a few seconds.")
            charge = store.get_charge(merchant_id, existing["chargeId"])
            return public(charge, existing.get("qrImage"))

    charge_id = ids.new_id("ch")
    try:
        created = _create_in_pey(merchant, charge_id, request)
    except PeyError as error:
        if idempotency_key:
            store.release_idempotency(merchant_id, idempotency_key)
        raise _api_error(error) from error

    now = int(time.time())
    expires_at = now + request["expiration"]
    charge = {
        "chargeId": charge_id,
        "merchantId": merchant_id,
        "orderId": request["orderId"],
        "method": request["method"],
        "amountCents": request["amountCents"],
        "currency": request["currency"],
        "concept": request["concept"],
        "numRef": request["numRef"],
        "peyRef": created["peyRef"],
        "status": "pending",
        "paidAmountCents": 0,
        "createdAt": now,
        "expiresAt": expires_at,
        "GSI1PK": store.PENDING,
        "GSI1SK": expires_at + FIRST_CHECK_DELAY,
        **(extra or {}),
    }
    for field in ("qrString", "paymentUrl"):
        if created.get(field):
            charge[field] = created[field]

    store.create_charge(charge, created["peyRef"])
    if idempotency_key:
        store.complete_idempotency(merchant_id, idempotency_key, charge_id, created.get("qrImage"))

    log.info("charge created", merchantId=merchant_id, chargeId=charge_id, method=request["method"],
             amountCents=request["amountCents"])
    return public(charge, created.get("qrImage"))


def _create_in_pey(merchant: dict, charge_id: str, request: dict) -> dict:
    client = pey_client(merchant)
    amount = request["amountCents"] / 100
    metadata = {"chargeId": charge_id, "merchantId": merchant["merchantId"], "orderId": request["orderId"]}
    bank_account_id = merchant.get("bankAccountId", "")

    if request["method"] == METHOD_QR:
        answer = client.create_qr(amount, request["concept"], request["expiration"], request["numRef"], metadata,
                                  bank_account_id)
        return {"peyRef": answer["id"], "qrString": answer.get("qrString"), "qrImage": answer.get("qrImage")}

    if request["method"] == METHOD_PUSH:
        answer = client.create_push(amount, request["phoneNumber"], request["concept"], request["expiration"],
                                    request["numRef"], metadata, bank_account_id)
        return {"peyRef": answer["transactionId"]}

    answer = client.create_payment_link(amount, request["successUrl"], request["backUrl"], charge_id, metadata)
    return {"peyRef": answer["id"], "paymentUrl": answer["url"]}


def _api_error(error: PeyError) -> ApiError:
    if error.status == 400:
        return ApiError(400, error.code, error.message)
    if error.status in {401, 403}:
        return ApiError(502, "PEY_UNAUTHORIZED", "pey rejected the API key of this store.")
    if error.status == 429:
        return ApiError(503, "PEY_RATE_LIMITED", "pey is receiving too many requests. Retry in a moment.")
    return ApiError(502, "PEY_UNAVAILABLE", "pey is not available right now. Retry in a moment.")


def public(charge: dict, qr_image: str | None = None) -> dict:
    """Return the charge fields the plugin sees."""
    result = {
        "chargeId": charge["chargeId"],
        "orderId": charge.get("orderId", ""),
        "method": charge["method"],
        "amount": charge["amountCents"] / 100,
        "currency": charge.get("currency", "MXN"),
        "status": charge.get("status", "pending"),
        "paidAmount": charge.get("paidAmountCents", 0) / 100,
        "transactionId": charge.get("lastTransactionId"),
        "expiresAt": charge.get("expiresAt"),
    }
    if charge.get("qrString"):
        result["qrString"] = charge["qrString"]
    if qr_image:
        result["qrImage"] = qr_image
    if charge.get("paymentUrl"):
        result["paymentUrl"] = charge["paymentUrl"]
    return result


def refund_info(merchant: dict, charge: dict) -> list[dict]:
    """Return what the store needs to refund each payment of a charge by SPEI. pey has no refunds API."""
    client = pey_client(merchant)
    payments = []
    for transaction_id in sorted(charge.get("transactionIds") or []):
        transaction = client.get_transaction(transaction_id)
        metadata = transaction.get("metadata") or {}
        clabe = str(metadata.get("clabe") or "")
        payments.append({
            "transactionId": transaction_id,
            "amount": transaction.get("amount", 0),
            "paymentMethod": transaction.get("paymentMethod") or "",
            "datePaid": transaction.get("datePaid"),
            "clabe": clabe if re.fullmatch(r"[0-9]{18}", clabe) else "",
            "bankCode": str(metadata.get("bankCode") or ""),
            "trackingKey": str(metadata.get("trackingKey") or ""),
        })
    return payments


def shopify_order_charges(merchant_id: str, order_id: str) -> list[dict]:
    """Return the charges of a Shopify order: its CoDi QR and, if the buyer opened it, its pey payment page."""
    found = []
    for key in (f"shopify:{order_id}", f"shopify:{order_id}{SHOPIFY_LINK_KEY_SUFFIX}"):
        record = store.get_idempotency(merchant_id, key)
        charge = store.get_charge(merchant_id, record["chargeId"]) if record and record.get("chargeId") else None
        if charge:
            found.append(charge)
    return found


def record_payment(merchant_id: str, charge_id: str, transaction_id: str, amount: float, paid_at: int) -> bool:
    """Record a pey transaction on a charge, update its status and notify the store. Return False if already known."""
    amount_cents = round(float(amount) * 100)
    charge = store.record_payment(merchant_id, charge_id, transaction_id, amount_cents, int(paid_at or time.time()))
    if charge is None:
        return False

    fully_paid = charge["paidAmountCents"] + AMOUNT_TOLERANCE_CENTS >= charge["amountCents"]
    status = "paid" if fully_paid else "partial"
    store.set_charge_status(merchant_id, charge_id, status, keep_pending=not fully_paid)

    log.info("payment recorded", merchantId=merchant_id, chargeId=charge_id, transactionId=transaction_id,
             amountCents=amount_cents, status=status)
    enqueue_notification(merchant_id, charge_id, transaction_id)
    return True


def enqueue_notification(merchant_id: str, charge_id: str, transaction_id: str) -> None:
    """Queue the notification of a payment to the store."""
    aws.sqs().send_message(
        QueueUrl=config.notify_queue_url(),
        MessageBody=json.dumps({"merchantId": merchant_id, "chargeId": charge_id, "transactionId": transaction_id}),
    )


def enqueue_shopify_cancel(merchant_id: str, charge_id: str) -> None:
    """Queue the cancellation of a Shopify order whose CoDi payment window ended without a payment."""
    aws.sqs().send_message(
        QueueUrl=config.notify_queue_url(),
        MessageBody=json.dumps({"kind": "shopify_cancel", "merchantId": merchant_id, "chargeId": charge_id}),
    )

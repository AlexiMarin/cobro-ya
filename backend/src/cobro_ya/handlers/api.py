"""Lambda behind the /v1 routes used by the WordPress plugin."""

import time

from cobro_ya import apigw, auth, charges, config, crypto, ids, log, store, urls
from cobro_ya.errors import ApiError
from cobro_ya.pey import PeyClient, PeyError


def handler(event: dict, context) -> dict:
    """Dispatch an HTTP API request to its route."""
    route = ROUTES.get(event.get("routeKey", ""))
    try:
        if route is None:
            raise ApiError(404, "NOT_FOUND", "Route not found.")
        return route(event)
    except ApiError as error:
        return apigw.error_response(error)
    except Exception:
        log.error("unhandled error", routeKey=event.get("routeKey"), exc_info=True)
        return apigw.error_response(ApiError(500, "INTERNAL_ERROR", "Unexpected error. Please retry."))


def register_merchant(event: dict) -> dict:
    """POST /v1/merchants: validate the pey API key with pey and register the store."""
    body = apigw.json_body(event)
    api_key = str(body.get("peyApiKey") or "").strip()
    site_url = urls.validate_store_url(str(body.get("siteUrl") or ""), "siteUrl")
    notify_url = urls.validate_store_url(str(body.get("notifyUrl") or ""), "notifyUrl")

    _validate_api_key(api_key)

    merchant_id = ids.new_id("m")
    site_token = ids.new_site_token()
    notify_secret = ids.new_secret()

    store.create_merchant(
        {
            "merchantId": merchant_id,
            "apiKey": crypto.encrypt(api_key, merchant_id, "apiKey"),
            "notifySecret": crypto.encrypt(notify_secret, merchant_id, "notifySecret"),
            "tokenHash": ids.hash_token(site_token),
            "siteUrl": site_url,
            "notifyUrl": notify_url,
            "webhookConfigured": False,
            "createdAt": _now(),
        },
        ids.hash_token(site_token),
    )
    log.info("merchant registered", merchantId=merchant_id, siteUrl=site_url)

    return apigw.response(201, {
        "merchantId": merchant_id,
        "siteToken": site_token,
        "notifySecret": notify_secret,
        "webhookUrl": _webhook_url(event, merchant_id),
        "webhookConfigured": False,
    })


def get_merchant(event: dict) -> dict:
    """GET /v1/merchants/me: return the registration status of the store."""
    merchant = auth.authenticate(event)
    return apigw.response(200, _public_merchant(event, merchant))


def update_merchant(event: dict) -> dict:
    """PUT /v1/merchants/me: change the API key, webhook secret, URLs or bank account of the store."""
    merchant = auth.authenticate(event)
    merchant_id = merchant["merchantId"]
    body = apigw.json_body(event)
    fields: dict = {}
    remove: tuple[str, ...] = ()

    if "peyApiKey" in body:
        api_key = str(body["peyApiKey"] or "").strip()
        _validate_api_key(api_key)
        fields["apiKey"] = crypto.encrypt(api_key, merchant_id, "apiKey")
        fields["webhookConfigured"] = False
        remove = ("webhookSecret",)

    if "webhookSecret" in body:
        secret = str(body["webhookSecret"] or "").strip()
        if not secret.startswith("whsec_"):
            raise ApiError(400, "INVALID_PARAMETER", "webhookSecret must start with whsec_.")
        fields["webhookSecret"] = crypto.encrypt(secret, merchant_id, "webhookSecret")
        fields["webhookConfigured"] = True
        remove = ()

    for field in ("siteUrl", "notifyUrl"):
        if field in body:
            fields[field] = urls.validate_store_url(str(body[field] or ""), field)

    if "bankAccountId" in body:
        fields["bankAccountId"] = str(body["bankAccountId"] or "")[:40]

    if not fields:
        raise ApiError(400, "INVALID_PARAMETER", "Nothing to update.")

    store.update_merchant(merchant_id, fields, remove)
    log.info("merchant updated", merchantId=merchant_id, fields=sorted(fields))
    return apigw.response(200, _public_merchant(event, {**merchant, **fields}))


def create_charge(event: dict) -> dict:
    """POST /v1/charges: create a CoDi QR, push request or payment link."""
    merchant = auth.authenticate(event)
    idempotency_key = apigw.header(event, "idempotency-key")[:200]
    charge = charges.create(merchant, apigw.json_body(event), idempotency_key)
    return apigw.response(201, charge)


def get_charge(event: dict) -> dict:
    """GET /v1/charges/{chargeId}: return the stored state of a charge."""
    merchant = auth.authenticate(event)
    charge = store.get_charge(merchant["merchantId"], apigw.path_parameter(event, "chargeId"))
    if not charge:
        raise ApiError(404, "NOT_FOUND", "Charge not found.")
    return apigw.response(200, charges.public(charge))


def list_transactions(event: dict) -> dict:
    """GET /v1/transactions: one page of the pey transactions of the store."""
    merchant = auth.authenticate(event)
    try:
        page = charges.pey_client(merchant).list_transactions(apigw.query_parameter(event, "nextToken"))
    except PeyError as error:
        raise ApiError(502, "PEY_UNAVAILABLE", error.message) from error
    return apigw.response(200, {"items": page.get("items") or [], "nextToken": page.get("nextToken")})


def _validate_api_key(api_key: str) -> None:
    if not api_key:
        raise ApiError(400, "INVALID_API_KEY", "Enter your pey API key.")
    try:
        PeyClient(api_key).list_transactions()
    except PeyError as error:
        if error.status in {401, 403}:
            raise ApiError(400, "INVALID_API_KEY", "pey did not accept this API key.") from error
        raise ApiError(502, "PEY_UNAVAILABLE", "Could not validate the API key with pey. Retry in a moment.") from error


def _public_merchant(event: dict, merchant: dict) -> dict:
    return {
        "merchantId": merchant["merchantId"],
        "webhookUrl": _webhook_url(event, merchant["merchantId"]),
        "webhookConfigured": bool(merchant.get("webhookConfigured")),
    }


def _webhook_url(event: dict, merchant_id: str) -> str:
    return f"{apigw.base_url(event, config.public_api_url())}/v1/webhooks/{merchant_id}"


def _now() -> int:
    return int(time.time())


ROUTES = {
    "POST /v1/merchants": register_merchant,
    "GET /v1/merchants/me": get_merchant,
    "PUT /v1/merchants/me": update_merchant,
    "POST /v1/charges": create_charge,
    "GET /v1/charges/{chargeId}": get_charge,
    "GET /v1/transactions": list_transactions,
}

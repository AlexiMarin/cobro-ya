"""Lambda behind the /v1 routes used by the WordPress plugin."""

from cobro_ya import apigw, auth, charges, config, log, merchants, store, urls
from cobro_ya.errors import ApiError
from cobro_ya.pey import PeyError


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

    created = merchants.register(api_key, site_url, notify_url)
    return apigw.response(201, {
        **created,
        "webhookUrl": _webhook_url(event, created["merchantId"]),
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
        changes, remove = merchants.api_key_fields(merchant_id, str(body["peyApiKey"] or "").strip())
        fields.update(changes)

    if "webhookSecret" in body:
        fields.update(merchants.webhook_secret_fields(merchant_id, str(body["webhookSecret"] or "").strip()))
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


def get_refund_info(event: dict) -> dict:
    """GET /v1/charges/{chargeId}/refund-info: the payer accounts of a charge, read from pey and never stored."""
    merchant = auth.authenticate(event)
    charge = store.get_charge(merchant["merchantId"], apigw.path_parameter(event, "chargeId"))
    if not charge:
        raise ApiError(404, "NOT_FOUND", "Charge not found.")
    try:
        payments = charges.refund_info(merchant, charge)
    except PeyError as error:
        raise ApiError(502, "PEY_UNAVAILABLE", error.message) from error
    return apigw.response(200, {"chargeId": charge["chargeId"], "payments": payments})


def list_transactions(event: dict) -> dict:
    """GET /v1/transactions: one page of the pey transactions of the store."""
    merchant = auth.authenticate(event)
    try:
        page = charges.pey_client(merchant).list_transactions(apigw.query_parameter(event, "nextToken"))
    except PeyError as error:
        raise ApiError(502, "PEY_UNAVAILABLE", error.message) from error
    return apigw.response(200, {"items": page.get("items") or [], "nextToken": page.get("nextToken")})


def _public_merchant(event: dict, merchant: dict) -> dict:
    return {
        "merchantId": merchant["merchantId"],
        "webhookUrl": _webhook_url(event, merchant["merchantId"]),
        "webhookConfigured": bool(merchant.get("webhookConfigured")),
    }


def _webhook_url(event: dict, merchant_id: str) -> str:
    return f"{apigw.base_url(event, config.public_api_url())}/v1/webhooks/{merchant_id}"


ROUTES = {
    "POST /v1/merchants": register_merchant,
    "GET /v1/merchants/me": get_merchant,
    "PUT /v1/merchants/me": update_merchant,
    "POST /v1/charges": create_charge,
    "GET /v1/charges/{chargeId}": get_charge,
    "GET /v1/charges/{chargeId}/refund-info": get_refund_info,
    "GET /v1/transactions": list_transactions,
}

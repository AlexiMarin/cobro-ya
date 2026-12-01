"""Lambda behind POST /v1/webhooks/{merchantId}: payment events signed by pey (Standard Webhooks)."""

import json

from cobro_ya import apigw, charges, crypto, log, signing, store
from cobro_ya.errors import ApiError

QR_PAID = "codi.qr.payment_received"
PUSH_PAID = "codi.pn.payment_received"
LINK_UPDATED = "payment_link.status_updated"


def handler(event: dict, context) -> dict:
    """Verify, deduplicate and apply a pey webhook. Errors answer 5xx so pey retries the delivery."""
    try:
        return _handle(event)
    except ApiError as error:
        return apigw.error_response(error)
    except Exception:
        log.error("webhook failed", exc_info=True)
        return apigw.error_response(ApiError(500, "INTERNAL_ERROR", "Unexpected error."))


def _handle(event: dict) -> dict:
    merchant_id = apigw.path_parameter(event, "merchantId")
    merchant = store.get_merchant(merchant_id) if merchant_id else None
    if not merchant:
        raise ApiError(404, "NOT_FOUND", "Unknown store.")

    if not merchant.get("webhookSecret"):
        log.warning("webhook without secret", merchantId=merchant_id)
        raise ApiError(401, "WEBHOOK_NOT_CONFIGURED", "The webhook secret of this store is not configured.")

    body = apigw.raw_body(event)
    headers = {name: apigw.header(event, name) for name in ("webhook-id", "webhook-timestamp", "webhook-signature")}
    secret = crypto.decrypt(merchant["webhookSecret"], merchant_id, "webhookSecret")

    if not signing.verify_standard_webhook(secret, headers, body):
        log.warning("invalid webhook signature", merchantId=merchant_id, webhookId=headers["webhook-id"])
        raise ApiError(401, "INVALID_SIGNATURE", "Invalid signature.")

    webhook_id = headers["webhook-id"]
    if store.webhook_seen(merchant_id, webhook_id):
        return apigw.response(200, {"received": True, "duplicate": True})

    try:
        payload = json.loads(body)
    except ValueError as exc:
        raise ApiError(400, "INVALID_JSON", "Invalid payload.") from exc

    handled = apply_event(merchant_id, payload)
    store.mark_webhook_seen(merchant_id, webhook_id)
    log.info("webhook processed", merchantId=merchant_id, webhookId=webhook_id, type=payload.get("type"),
             handled=handled)
    return apigw.response(200, {"received": True, "handled": handled})


def apply_event(merchant_id: str, payload: dict) -> bool:
    """Record the payments carried by a pey event. Return False when the event does not belong to a known charge."""
    event_type = payload.get("type")

    if event_type in (QR_PAID, PUSH_PAID):
        reference = payload.get("codiQrId") if event_type == QR_PAID else payload.get("transactionId")
        charge_id = _charge_for(merchant_id, reference, payload)
        if not charge_id:
            return False
        charges.record_payment(merchant_id, charge_id, str(payload["transactionId"]), payload.get("amount", 0),
                               payload.get("datePaid") or 0)
        return True

    if event_type == LINK_UPDATED:
        charge_id = _charge_for(merchant_id, payload.get("paymentLinkId"), payload)
        reference_id = str(payload.get("clientReferenceId") or "")
        if not charge_id and reference_id.startswith("ch_") and store.get_charge(merchant_id, reference_id):
            charge_id = reference_id
        if not charge_id:
            return False
        for transaction in payload.get("transactions") or []:
            charges.record_payment(merchant_id, charge_id, str(transaction["transactionId"]),
                                   transaction.get("amount", 0), transaction.get("datePaid") or 0)
        return True

    return False


def _charge_for(merchant_id: str, reference, payload: dict) -> str | None:
    if reference:
        found = store.find_reference(str(reference))
        if found and found["merchantId"] == merchant_id:
            return found["chargeId"]

    metadata = payload.get("metadata") or {}
    external = metadata.get("externalMetadata") or {}
    charge_id = str(external.get("chargeId") or metadata.get("chargeId") or "")
    if charge_id and store.get_charge(merchant_id, charge_id):
        return charge_id
    return None

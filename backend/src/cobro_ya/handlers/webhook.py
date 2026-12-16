"""Lambda behind POST /v1/webhooks/{merchantId}: payment events signed by pey (Standard Webhooks)."""

import json

from cobro_ya import apigw, charges, crypto, log, signing, store
from cobro_ya.errors import ApiError
from cobro_ya.pey import PeyError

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

    handled = apply_event(merchant, payload)
    store.mark_webhook_seen(merchant_id, webhook_id)
    log.info("webhook processed", merchantId=merchant_id, webhookId=webhook_id, type=payload.get("type"),
             handled=handled)
    return apigw.response(200, {"received": True, "handled": handled})


def apply_event(merchant: dict, payload: dict) -> bool:
    """Record the payments carried by a pey event. Return False when the event does not belong to a known charge."""
    merchant_id = merchant["merchantId"]
    event_type = payload.get("type")

    if event_type in (QR_PAID, PUSH_PAID):
        reference = payload.get("codiQrId") if event_type == QR_PAID else payload.get("transactionId")
        charge_id = _charge_for(merchant_id, reference, payload)
        if not charge_id:
            return False
        transaction_id = str(payload["transactionId"])
        confirmed = _confirm_with_pey(merchant, charge_id, transaction_id)
        amount = confirmed["amount"] if confirmed and "amount" in confirmed else payload.get("amount", 0)
        charges.record_payment(merchant_id, charge_id, transaction_id, amount, payload.get("datePaid") or 0)
        return True

    if event_type == LINK_UPDATED:
        charge_id = _charge_for(merchant_id, payload.get("paymentLinkId"), payload)
        reference_id = str(payload.get("clientReferenceId") or "")
        if not charge_id and reference_id.startswith("ch_") and store.get_charge(merchant_id, reference_id):
            charge_id = reference_id
        if not charge_id:
            return False
        for transaction in payload.get("transactions") or []:
            _confirm_with_pey(merchant, charge_id, str(transaction["transactionId"]))
            charges.record_payment(merchant_id, charge_id, str(transaction["transactionId"]),
                                   transaction.get("amount", 0), transaction.get("datePaid") or 0)
        return True

    return False


def _confirm_with_pey(merchant: dict, charge_id: str, transaction_id: str) -> dict | None:
    """Ask pey for a transaction before recording it, so a signed webhook alone never marks an order as paid.

    Only for WordPress charges; returns None for Shopify. When pey does not answer or does not confirm the payment,
    the webhook is answered with 503 so pey delivers it again; the reconciler is the safety net.
    """
    merchant_id = merchant["merchantId"]
    charge = store.get_charge(merchant_id, charge_id)
    if charge and charge.get("channel") == "shopify":
        return None

    try:
        transaction = charges.pey_client(merchant).get_transaction(transaction_id)
    except PeyError as error:
        log.warning("payment not confirmed: pey did not answer", merchantId=merchant_id, chargeId=charge_id,
                    transactionId=transaction_id, status=error.status)
        raise ApiError(503, "NOT_CONFIRMED", "The payment could not be confirmed with pey yet.") from error

    if str(transaction.get("status", "")).upper() != "PAID":
        log.warning("payment not confirmed by pey", merchantId=merchant_id, chargeId=charge_id,
                    transactionId=transaction_id, status=transaction.get("status"))
        raise ApiError(503, "NOT_CONFIRMED", "pey has not confirmed this payment yet.")
    return transaction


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

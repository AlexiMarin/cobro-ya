"""Lambda run every few minutes: safety net for webhooks that never arrived.

Each charge is checked against pey once shortly after it expires and once more a few minutes later; after that it is
marked as expired. Charges confirmed by a webhook leave the pending index and are never checked.

When a WordPress charge expires unpaid, the store is notified (status "expired") so it can cancel the order.
Shopify charges are closed after the first check, because their order holds stock: when pey confirms there was no
payment, the order is cancelled and its items go back in stock.
"""

import time

from cobro_ya import charges, log, store
from cobro_ya.pey import PeyError

BATCH_SIZE = 50
MAX_CHECKS = 2


def handler(event: dict, context) -> dict:
    """Check the pending charges that are due."""
    now = int(time.time())
    due = store.due_charges(now, BATCH_SIZE)
    checked = 0
    for key in due:
        merchant_id = key["pk"].removeprefix("MERCHANT#")
        charge_id = key["sk"].removeprefix("CHARGE#")
        try:
            check(merchant_id, charge_id, now)
            checked += 1
        except Exception:
            log.error("reconcile failed", merchantId=merchant_id, chargeId=charge_id, exc_info=True)
    log.info("reconcile finished", due=len(due), checked=checked)
    return {"due": len(due), "checked": checked}


def check(merchant_id: str, charge_id: str, now: int) -> None:
    """Ask pey for the payments of one charge, record any that were missed and decide what happens next."""
    charge = store.get_charge(merchant_id, charge_id)
    merchant = store.get_merchant(merchant_id)
    if not charge or not merchant or charge.get("status") == "paid":
        if charge:
            store.set_charge_status(merchant_id, charge_id, charge.get("status", "expired"), keep_pending=False)
        return

    try:
        payments = paid_transactions(merchant, charge)
    except PeyError as error:
        log.warning("reconcile could not reach pey", merchantId=merchant_id, chargeId=charge_id, status=error.status)
        store.schedule_check(merchant_id, charge_id, now + 300)
        return

    for transaction_id, amount, paid_at in payments:
        if charges.record_payment(merchant_id, charge_id, transaction_id, amount, paid_at):
            log.warning("payment recovered by reconcile", merchantId=merchant_id, chargeId=charge_id,
                        transactionId=transaction_id)

    charge = store.get_charge(merchant_id, charge_id)
    if charge["status"] == "paid":
        return

    shopify_order = charge.get("channel") == "shopify"
    max_checks = 1 if shopify_order else MAX_CHECKS
    if int(charge.get("checks", 0)) + 1 >= max_checks:
        final_status = "partial" if charge["status"] == "partial" else "expired"
        store.set_charge_status(merchant_id, charge_id, final_status, keep_pending=False)
        log.info("charge closed", merchantId=merchant_id, chargeId=charge_id, status=final_status)
        if final_status == "expired":
            if shopify_order:
                charges.enqueue_shopify_cancel(merchant_id, charge_id)
            else:
                # WordPress cancels the order (and restocks it) when its latest charge expired unpaid.
                charges.enqueue_notification(merchant_id, charge_id, "")
        return

    store.schedule_check(merchant_id, charge_id, now + charges.FINAL_CHECK_DELAY)


def paid_transactions(merchant: dict, charge: dict) -> list[tuple[str, float, int]]:
    """Return (transactionId, amount, datePaid) of every paid pey transaction of a charge."""
    client = charges.pey_client(merchant)
    method = charge["method"]
    reference = charge["peyRef"]

    if method == charges.METHOD_QR:
        items = client.list_qr_transactions(reference)
    elif method == charges.METHOD_PUSH:
        items = [client.get_transaction(reference)]
    else:
        link = client.get_payment_link(reference)
        items = [{**item, "id": item.get("transactionId"), "status": "PAID"} for item in link.get("transactions") or []]

    return [
        (str(item["id"]), item.get("amount", 0), item.get("datePaid") or 0)
        for item in items
        if str(item.get("status", "")).upper() == "PAID" and item.get("id")
    ]

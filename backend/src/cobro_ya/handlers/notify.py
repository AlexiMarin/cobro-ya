"""Lambda fed by SQS: tells the store about payments and expired charges, retrying with backoff.

WordPress stores get a signed POST. Shopify orders are marked as paid through the Admin API, and orders whose CoDi
payment window ended without a payment are cancelled.
"""

import json
import time
import urllib.error
import urllib.request

from cobro_ya import aws, charges, config, crypto, log, shopify, signing, store

TIMEOUT_SECONDS = 8
MAX_BACKOFF_SECONDS = 900
PERMANENT_STATUSES = {400, 401, 403, 404, 405, 410, 422}
SHOPIFY_CANCEL = "shopify_cancel"
CANCEL_NOTE = "Cobro Ya: cancelado porque el tiempo para pagar con CoDi terminó sin pago."


class RetryLater(Exception):
    """The store could not take the notification now; SQS will deliver it again."""


def handler(event: dict, context) -> dict:
    """Deliver each queued notification; report the failed ones so only those are retried."""
    failures = []
    for record in event.get("Records", []):
        try:
            deliver(json.loads(record["body"]))
        except RetryLater as reason:
            log.warning("notification will be retried", messageId=record["messageId"], reason=str(reason))
            _delay(record)
            failures.append({"itemIdentifier": record["messageId"]})
        except Exception:
            log.error("notification failed", messageId=record["messageId"], exc_info=True)
            _delay(record)
            failures.append({"itemIdentifier": record["messageId"]})
    return {"batchItemFailures": failures}


def deliver(message: dict) -> None:
    """Process one queued message according to its kind and the sales channel of its charge."""
    merchant_id = message["merchantId"]
    charge_id = message["chargeId"]
    charge = store.get_charge(merchant_id, charge_id)
    if charge and charge.get("channel") == "shopify":
        try:
            if message.get("kind") == SHOPIFY_CANCEL:
                cancel_shopify_order(charge)
            else:
                mark_shopify_order_paid(charge)
        except shopify.ReauthorizeRequired as error:
            raise RetryLater(f"shop must open the app again: {error.message}") from error
        except shopify.ShopifyError as error:
            if error.retryable:
                raise RetryLater(error.message) from error
            store.set_notify_status(merchant_id, charge_id, f"rejected:{error.status}")
            log.error("shopify rejected the update", merchantId=merchant_id, chargeId=charge_id, error=error.message)
        return
    deliver_to_wordpress(message, charge)


def mark_shopify_order_paid(charge: dict) -> None:
    """Mark the Shopify order of a fully paid charge as paid; tag it when the order had already been cancelled."""
    merchant_id, charge_id = charge["merchantId"], charge["chargeId"]
    if charge.get("status") != "paid":
        log.info("shopify order not fully paid yet", merchantId=merchant_id, chargeId=charge_id,
                 status=charge.get("status"))
        return
    shop_record = store.get_shop(charge["shopDomain"])
    if not shop_record:
        log.error("payment for an unknown shop", merchantId=merchant_id, chargeId=charge_id)
        return

    order_id = charge["shopifyOrderId"]
    # An order can have two charges (its QR and its pey payment page): look at both.
    order_charges = charges.shopify_order_charges(merchant_id, order_id)
    if charge.get("shopifyCancelled") or any(item.get("shopifyCancelled") for item in order_charges):
        shopify.tag_late_payment(shop_record, order_id)
        store.set_notify_status(merchant_id, charge_id, "late_payment")
        log.error("payment received after the order was cancelled: refund it or reopen the order",
                  merchantId=merchant_id, chargeId=charge_id, shop=charge["shopDomain"], orderId=order_id)
        return

    shopify.mark_paid(shop_record, order_id)
    if any(item["chargeId"] != charge_id and item.get("status") == "paid" for item in order_charges):
        shopify.tag_order(shop_record, order_id, shopify.DOUBLE_PAYMENT_TAG)
        store.set_notify_status(merchant_id, charge_id, "double_payment")
        log.error("order paid twice (QR and payment page): refund one of the payments",
                  merchantId=merchant_id, chargeId=charge_id, shop=charge["shopDomain"], orderId=order_id)
        return
    store.set_notify_status(merchant_id, charge_id, "delivered")
    log.info("shopify order marked as paid", merchantId=merchant_id, chargeId=charge_id, orderId=order_id)


def cancel_shopify_order(charge: dict) -> None:
    """Cancel the Shopify order of a charge that expired unpaid, unless it was paid in the meantime."""
    merchant_id, charge_id = charge["merchantId"], charge["chargeId"]
    if charge.get("status") != "expired" or charge.get("shopifyCancelled"):
        return
    others = [item for item in charges.shopify_order_charges(merchant_id, charge["shopifyOrderId"])
              if item["chargeId"] != charge_id]
    if any(item.get("status") != "expired" or item.get("shopifyCancelled") for item in others):
        # The other charge of the order is still open, was paid or already cancelled the order. When it expires,
        # its own message cancels the order.
        log.info("shopify order has another open charge", merchantId=merchant_id, chargeId=charge_id)
        return
    shop_record = store.get_shop(charge["shopDomain"])
    if not shop_record:
        return

    order = shopify.get_order(shop_record, charge["shopifyOrderId"])
    if not order or order.get("cancelledAt") or order.get("displayFinancialStatus") in {"PAID", "PARTIALLY_PAID"}:
        log.info("shopify order left as is", merchantId=merchant_id, chargeId=charge_id,
                 financialStatus=(order or {}).get("displayFinancialStatus"))
        return

    shopify.cancel_unpaid(shop_record, charge["shopifyOrderId"], CANCEL_NOTE)
    store.update_charge(merchant_id, charge_id, {"shopifyCancelled": True})
    log.info("shopify order cancelled", merchantId=merchant_id, chargeId=charge_id, orderId=charge["shopifyOrderId"])


def deliver_to_wordpress(message: dict, charge: dict | None) -> None:
    """Send one signed notification to a WordPress store. Permanent rejections are logged and dropped."""
    merchant_id = message["merchantId"]
    charge_id = message["chargeId"]
    merchant = store.get_merchant(merchant_id)
    if not merchant or not charge or not merchant.get("notifyUrl"):
        log.warning("notification dropped", merchantId=merchant_id, chargeId=charge_id, reason="missing data")
        return

    transaction_id = message.get("transactionId") or charge.get("lastTransactionId")
    public = charges.public(charge)
    payload = {
        "eventId": f"{charge_id}:{transaction_id or public['status']}",
        "chargeId": charge_id,
        "orderId": public["orderId"],
        "status": public["status"],
        "amount": public["amount"],
        "paidAmount": public["paidAmount"],
        "transactionId": transaction_id,
        "paidAt": charge.get("paidAt"),
    }
    body = json.dumps(payload).encode("utf-8")
    timestamp = int(time.time())
    secret = crypto.decrypt(merchant["notifySecret"], merchant_id, "notifySecret")

    status = _post(merchant["notifyUrl"], body, {
        "Content-Type": "application/json",
        "User-Agent": "CobroYa-Notify/1.0",
        "X-Cobro-Ya-Timestamp": str(timestamp),
        "X-Cobro-Ya-Signature": signing.sign_notification(secret, timestamp, body),
    })

    if 200 <= status < 300:
        store.set_notify_status(merchant_id, charge_id, "delivered")
        log.info("notification delivered", merchantId=merchant_id, chargeId=charge_id, status=status)
        return

    if status in PERMANENT_STATUSES:
        store.set_notify_status(merchant_id, charge_id, f"rejected:{status}")
        log.error("notification rejected by store", merchantId=merchant_id, chargeId=charge_id, status=status)
        return

    raise RetryLater(f"store answered HTTP {status}")


def _post(url: str, body: bytes, headers: dict) -> int:
    request = urllib.request.Request(url, data=body, method="POST", headers=headers)
    try:
        with urllib.request.urlopen(request, timeout=TIMEOUT_SECONDS) as answer:
            return answer.status
    except urllib.error.HTTPError as answer:
        return answer.code
    except (urllib.error.URLError, TimeoutError, OSError) as exc:
        raise RetryLater(f"store unreachable: {exc}") from exc


def _delay(record: dict) -> None:
    receive_count = int(record.get("attributes", {}).get("ApproximateReceiveCount", "1"))
    delay = min(MAX_BACKOFF_SECONDS, 10 * 2 ** receive_count)
    try:
        aws.sqs().change_message_visibility(
            QueueUrl=config.notify_queue_url(),
            ReceiptHandle=record["receiptHandle"],
            VisibilityTimeout=delay,
        )
    except Exception:
        log.warning("could not delay retry", messageId=record.get("messageId"), exc_info=True)

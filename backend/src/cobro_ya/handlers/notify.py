"""Lambda fed by SQS: delivers signed payment notifications to the WordPress store, retrying with backoff."""

import json
import time
import urllib.error
import urllib.request

from cobro_ya import aws, charges, config, crypto, log, signing, store

TIMEOUT_SECONDS = 8
MAX_BACKOFF_SECONDS = 900
PERMANENT_STATUSES = {400, 401, 403, 404, 405, 410, 422}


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
    """Send one notification to the store. Permanent rejections are logged and dropped."""
    merchant_id = message["merchantId"]
    charge_id = message["chargeId"]
    merchant = store.get_merchant(merchant_id)
    charge = store.get_charge(merchant_id, charge_id)
    if not merchant or not charge or not merchant.get("notifyUrl"):
        log.warning("notification dropped", merchantId=merchant_id, chargeId=charge_id, reason="missing data")
        return

    transaction_id = message.get("transactionId") or charge.get("lastTransactionId")
    public = charges.public(charge)
    payload = {
        "eventId": f"{charge_id}:{transaction_id}",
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

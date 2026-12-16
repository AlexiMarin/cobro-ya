import base64
import json
import time
from datetime import UTC, datetime

import pytest
from cobro_ya import store
from cobro_ya.handlers import api, notify, reconcile, webhook
from conftest import VALID_API_KEY, api_event, queued_messages
from standardwebhooks.webhooks import Webhook

SECRET = "whsec_" + base64.b64encode(b"k" * 32).decode()


def call(handler, event):
    result = handler(event, None)
    return result["statusCode"], json.loads(result["body"])


@pytest.fixture
def shop(aws_env, fake_pey):
    _, merchant = call(api.handler, api_event("POST /v1/merchants", {
        "peyApiKey": VALID_API_KEY,
        "siteUrl": "https://shop.example.com/",
        "notifyUrl": "https://shop.example.com/wp-json/cobro-ya/v1/notify",
    }))
    call(api.handler, api_event("PUT /v1/merchants/me", {"webhookSecret": SECRET}, token=merchant["siteToken"]))
    return {**merchant, "pey": fake_pey}


def create_charge(shop, **overrides):
    body = {"orderId": "77", "method": "qr", "amount": 100, "concept": "Pedido 77", "numRef": "77",
            "expiration": 600, **overrides}
    status, charge = call(api.handler, api_event("POST /v1/charges", body, token=shop["siteToken"]))
    assert status == 201, charge
    return charge


def pey_ref(shop, charge):
    return store.get_charge(shop["merchantId"], charge["chargeId"])["peyRef"]


def webhook_event(shop, payload, message_id="msg_1", secret=SECRET):
    body = json.dumps(payload)
    moment = datetime.now(tz=UTC)
    signature = Webhook(secret).sign(message_id, moment, body)
    return {
        "routeKey": "POST /v1/webhooks/{merchantId}",
        "headers": {"webhook-id": message_id, "webhook-timestamp": str(int(moment.timestamp())),
                    "webhook-signature": signature},
        "body": body,
        "isBase64Encoded": False,
        "pathParameters": {"merchantId": shop["merchantId"]},
    }


def settle(shop, transaction_id, amount=100, **fields):
    """Make the fake pey confirm a transaction as paid."""
    shop["pey"].transactions[transaction_id] = {"id": transaction_id, "status": "PAID", "amount": amount, **fields}


def qr_payment(shop, charge, transaction_id="01TX1", amount=100):
    settle(shop, transaction_id, amount)
    return {"type": "codi.qr.payment_received", "codiQrId": pey_ref(shop, charge), "transactionId": transaction_id,
            "amount": amount, "datePaid": int(time.time()), "concept": "Pedido 77", "numRef": "77",
            "metadata": {"externalMetadata": {"chargeId": charge["chargeId"]}}}


def get_charge(shop, charge):
    _, body = call(api.handler, api_event("GET /v1/charges/{chargeId}", token=shop["siteToken"],
                                          path={"chargeId": charge["chargeId"]}))
    return body


def test_qr_webhook_marks_charge_paid_and_queues_notification(shop, aws_env):
    charge = create_charge(shop)
    status, body = call(webhook.handler, webhook_event(shop, qr_payment(shop, charge)))
    assert status == 200 and body["handled"] is True
    current = get_charge(shop, charge)
    assert current["status"] == "paid"
    assert current["paidAmount"] == 100
    assert current["transactionId"] == "01TX1"
    assert queued_messages(aws_env["queue_url"]) == [
        {"merchantId": shop["merchantId"], "chargeId": charge["chargeId"], "transactionId": "01TX1"}]


def test_repeated_delivery_is_ignored(shop, aws_env):
    charge = create_charge(shop)
    event = webhook_event(shop, qr_payment(shop, charge))
    call(webhook.handler, event)
    status, body = call(webhook.handler, event)
    assert status == 200 and body["duplicate"] is True
    assert get_charge(shop, charge)["paidAmount"] == 100


def test_same_transaction_in_new_delivery_is_counted_once(shop, aws_env):
    charge = create_charge(shop)
    call(webhook.handler, webhook_event(shop, qr_payment(shop, charge), message_id="msg_1"))
    call(webhook.handler, webhook_event(shop, qr_payment(shop, charge), message_id="msg_2"))
    assert get_charge(shop, charge)["paidAmount"] == 100
    assert len(queued_messages(aws_env["queue_url"])) == 1


def test_second_payment_of_same_qr_is_recorded(shop, aws_env):
    charge = create_charge(shop)
    call(webhook.handler, webhook_event(shop, qr_payment(shop, charge, "01TX1"), message_id="msg_1"))
    call(webhook.handler, webhook_event(shop, qr_payment(shop, charge, "01TX2"), message_id="msg_2"))
    current = get_charge(shop, charge)
    assert current["paidAmount"] == 200
    assert current["transactionId"] == "01TX2"


def test_partial_payment(shop, aws_env):
    charge = create_charge(shop)
    call(webhook.handler, webhook_event(shop, qr_payment(shop, charge, amount=40)))
    assert get_charge(shop, charge)["status"] == "partial"


def test_invalid_signature_is_rejected(shop, aws_env):
    charge = create_charge(shop)
    other = "whsec_" + base64.b64encode(b"z" * 32).decode()
    status, _ = call(webhook.handler, webhook_event(shop, qr_payment(shop, charge), secret=other))
    assert status == 401
    assert get_charge(shop, charge)["status"] == "pending"


def test_unknown_reference_is_acknowledged(shop, aws_env):
    payload = {"type": "codi.qr.payment_received", "codiQrId": "unknown", "transactionId": "01TX9", "amount": 5}
    status, body = call(webhook.handler, webhook_event(shop, payload))
    assert status == 200 and body["handled"] is False


def test_push_webhook(shop, aws_env):
    charge = create_charge(shop, method="pn", phoneNumber="5512345678")
    reference = pey_ref(shop, charge)
    settle(shop, reference)
    payload = {"type": "codi.pn.payment_received", "transactionId": reference, "amount": 100, "datePaid": 1}
    call(webhook.handler, webhook_event(shop, payload))
    assert get_charge(shop, charge)["status"] == "paid"


def test_payment_link_webhook(shop, aws_env):
    charge = create_charge(shop, method="link", successUrl="https://shop.example.com/ok",
                           backUrl="https://shop.example.com/back")
    settle(shop, "01CARD1")
    payload = {"type": "payment_link.status_updated", "paymentLinkId": pey_ref(shop, charge), "status": "PAID",
               "clientReferenceId": charge["chargeId"], "remainingAmount": 0,
               "transactions": [{"transactionId": "01CARD1", "paymentMethod": "CARD", "amount": 100, "datePaid": 1}]}
    call(webhook.handler, webhook_event(shop, payload))
    assert get_charge(shop, charge)["status"] == "paid"


class FakeStore:
    def __init__(self, status):
        self.status = status
        self.requests = []

    def __call__(self, url, body, headers):
        self.requests.append((url, json.loads(body), headers))
        if isinstance(self.status, Exception):
            raise self.status
        return self.status


def sqs_record(message, receive_count="1"):
    return {"messageId": "m1", "receiptHandle": "r1", "body": json.dumps(message),
            "attributes": {"ApproximateReceiveCount": receive_count}}


def test_notification_is_signed_for_the_plugin(shop, aws_env, monkeypatch):
    charge = create_charge(shop)
    call(webhook.handler, webhook_event(shop, qr_payment(shop, charge)))
    message = queued_messages(aws_env["queue_url"])[0]
    store_endpoint = FakeStore(200)
    monkeypatch.setattr(notify, "_post", store_endpoint)

    result = notify.handler({"Records": [sqs_record(message)]}, None)

    assert result == {"batchItemFailures": []}
    url, payload, headers = store_endpoint.requests[0]
    assert url == "https://shop.example.com/wp-json/cobro-ya/v1/notify"
    assert payload["status"] == "paid" and payload["orderId"] == "77" and payload["transactionId"] == "01TX1"
    assert headers["X-Cobro-Ya-Signature"].startswith("v1=")


def test_notification_retried_when_store_is_down(shop, aws_env, monkeypatch):
    charge = create_charge(shop)
    call(webhook.handler, webhook_event(shop, qr_payment(shop, charge)))
    message = queued_messages(aws_env["queue_url"])[0]
    monkeypatch.setattr(notify, "_post", FakeStore(503))
    monkeypatch.setattr(notify, "_delay", lambda record: None)

    result = notify.handler({"Records": [sqs_record(message)]}, None)
    assert result == {"batchItemFailures": [{"itemIdentifier": "m1"}]}


def test_notification_not_retried_when_store_rejects_it(shop, aws_env, monkeypatch):
    charge = create_charge(shop)
    call(webhook.handler, webhook_event(shop, qr_payment(shop, charge)))
    message = queued_messages(aws_env["queue_url"])[0]
    monkeypatch.setattr(notify, "_post", FakeStore(401))

    result = notify.handler({"Records": [sqs_record(message)]}, None)
    assert result == {"batchItemFailures": []}
    assert store.get_charge(shop["merchantId"], charge["chargeId"])["notifyStatus"] == "rejected:401"


def make_due(shop, charge):
    from cobro_ya import aws

    aws.table().update_item(Key=store.charge_key(shop["merchantId"], charge["chargeId"]),
                            UpdateExpression="SET GSI1SK = :at", ExpressionAttributeValues={":at": int(time.time()) - 1})


def test_reconcile_recovers_missed_qr_payment(shop, aws_env, fake_pey):
    charge = create_charge(shop)
    fake_pey.qr_transactions[pey_ref(shop, charge)] = [
        {"id": "01LOST", "status": "PAID", "amount": 100, "datePaid": int(time.time())}]
    make_due(shop, charge)

    reconcile.handler({}, None)

    assert get_charge(shop, charge)["status"] == "paid"
    assert queued_messages(aws_env["queue_url"])[0]["transactionId"] == "01LOST"
    assert store.due_charges(int(time.time()) + 10_000) == []


def test_reconcile_expires_unpaid_charge_after_two_checks(shop, aws_env, fake_pey):
    charge = create_charge(shop)
    make_due(shop, charge)
    reconcile.handler({}, None)
    assert get_charge(shop, charge)["status"] == "pending"

    assert queued_messages(aws_env["queue_url"]) == []

    make_due(shop, charge)
    reconcile.handler({}, None)
    assert get_charge(shop, charge)["status"] == "expired"
    assert store.due_charges(int(time.time()) + 10_000) == []
    assert queued_messages(aws_env["queue_url"]) == [
        {"merchantId": shop["merchantId"], "chargeId": charge["chargeId"], "transactionId": ""}]


def test_expired_charge_is_notified_to_the_plugin(shop, aws_env, fake_pey, monkeypatch):
    charge = create_charge(shop)
    for _ in range(2):
        make_due(shop, charge)
        reconcile.handler({}, None)
    message = queued_messages(aws_env["queue_url"])[0]
    store_endpoint = FakeStore(200)
    monkeypatch.setattr(notify, "_post", store_endpoint)

    assert notify.handler({"Records": [sqs_record(message)]}, None) == {"batchItemFailures": []}
    _, payload, _ = store_endpoint.requests[0]
    assert payload["status"] == "expired" and payload["orderId"] == "77" and payload["paidAmount"] == 0
    assert payload["eventId"] == f"{charge['chargeId']}:expired" and payload["transactionId"] is None


def test_new_charge_is_not_due_before_it_expires(shop, aws_env, fake_pey):
    create_charge(shop)
    assert store.due_charges(int(time.time())) == []
    assert reconcile.handler({}, None) == {"due": 0, "checked": 0}


def test_payment_is_not_recorded_until_pey_confirms_it(shop, aws_env):
    charge = create_charge(shop)
    event = webhook_event(shop, qr_payment(shop, charge))
    shop["pey"].transactions["01TX1"]["status"] = "PENDING"

    status, body = call(webhook.handler, event)
    assert status == 503 and body["error"]["code"] == "NOT_CONFIRMED"
    assert get_charge(shop, charge)["status"] == "pending"
    assert queued_messages(aws_env["queue_url"]) == []

    settle(shop, "01TX1")
    status, _ = call(webhook.handler, event)
    assert status == 200
    assert get_charge(shop, charge)["status"] == "paid"


def test_webhook_is_retried_when_pey_does_not_answer(shop, aws_env):
    charge = create_charge(shop)
    event = webhook_event(shop, qr_payment(shop, charge))
    shop["pey"].fail_next = (401, {"message": "Unauthorized", "type": "UNAUTHORIZED"})
    status, _ = call(webhook.handler, event)
    assert status == 503
    assert get_charge(shop, charge)["status"] == "pending"


def test_amount_confirmed_by_pey_wins_over_the_webhook(shop, aws_env):
    charge = create_charge(shop)
    event = webhook_event(shop, qr_payment(shop, charge))
    settle(shop, "01TX1", amount=40)
    call(webhook.handler, event)
    current = get_charge(shop, charge)
    assert current["status"] == "partial" and current["paidAmount"] == 40


def refund_info(shop, charge):
    return call(api.handler, api_event("GET /v1/charges/{chargeId}/refund-info", token=shop["siteToken"],
                                       path={"chargeId": charge["chargeId"]}))


def test_refund_info_reads_the_payer_account_and_does_not_store_it(shop, aws_env):
    charge = create_charge(shop)
    event = webhook_event(shop, qr_payment(shop, charge))
    clabe = "012180001234567891"
    settle(shop, "01TX1", metadata={"clabe": clabe, "bankCode": 40012, "trackingKey": "TRACK1"}, paymentMethod="CODI")
    call(webhook.handler, event)

    status, body = refund_info(shop, charge)
    assert status == 200
    payment = body["payments"][0]
    assert (payment["clabe"], payment["bankCode"], payment["trackingKey"]) == (clabe, "40012", "TRACK1")
    assert clabe not in str(store.get_charge(shop["merchantId"], charge["chargeId"]))


def test_refund_info_of_unpaid_and_unknown_charges(shop, aws_env):
    status, body = refund_info(shop, create_charge(shop))
    assert status == 200 and body["payments"] == []
    status, _ = refund_info(shop, {"chargeId": "ch_unknown"})
    assert status == 404

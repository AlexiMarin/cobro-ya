import json

import boto3
from cobro_ya.handlers import api
from conftest import PNG_BASE64, VALID_API_KEY, api_event


def call(event):
    result = api.handler(event, None)
    return result["statusCode"], json.loads(result["body"])


def register(fake_pey):
    status, body = call(api_event("POST /v1/merchants", {
        "peyApiKey": VALID_API_KEY,
        "siteUrl": "https://shop.example.com/",
        "notifyUrl": "https://shop.example.com/wp-json/cobro-ya/v1/notify",
    }))
    assert status == 201, body
    return body


def test_register_returns_credentials_and_webhook_url(aws_env, fake_pey):
    body = register(fake_pey)
    assert body["merchantId"].startswith("m_")
    assert body["siteToken"].startswith("cy_")
    assert body["webhookUrl"] == f"https://api.example.com/v1/webhooks/{body['merchantId']}"
    assert body["webhookConfigured"] is False


def test_register_stores_api_key_encrypted(aws_env, fake_pey):
    body = register(fake_pey)
    item = boto3.resource("dynamodb").Table("cobro-ya-test").get_item(
        Key={"pk": f"MERCHANT#{body['merchantId']}", "sk": "PROFILE"})["Item"]
    assert VALID_API_KEY not in json.dumps(item, default=str)
    assert body["siteToken"] not in json.dumps(item, default=str)


def test_register_rejects_invalid_api_key(aws_env, fake_pey):
    status, body = call(api_event("POST /v1/merchants", {
        "peyApiKey": "sk_live_wrong", "siteUrl": "https://a.example.com", "notifyUrl": "https://a.example.com/n"}))
    assert status == 400
    assert body["error"]["code"] == "INVALID_API_KEY"


def test_register_rejects_plain_http_notify_url(aws_env, fake_pey):
    status, body = call(api_event("POST /v1/merchants", {
        "peyApiKey": VALID_API_KEY, "siteUrl": "https://a.example.com", "notifyUrl": "http://a.example.com/n"}))
    assert status == 400
    assert "notifyUrl" in body["error"]["message"]


def test_requests_without_token_are_rejected(aws_env, fake_pey):
    status, body = call(api_event("GET /v1/merchants/me"))
    assert status == 401
    status, body = call(api_event("GET /v1/merchants/me", token="cy_unknown"))
    assert status == 401


def test_webhook_secret_marks_store_ready(aws_env, fake_pey):
    merchant = register(fake_pey)
    status, body = call(api_event("PUT /v1/merchants/me", {"webhookSecret": "whsec_abc"}, token=merchant["siteToken"]))
    assert status == 200
    assert body["webhookConfigured"] is True
    status, body = call(api_event("GET /v1/merchants/me", token=merchant["siteToken"]))
    assert body["webhookConfigured"] is True


def test_new_api_key_requires_new_webhook(aws_env, fake_pey):
    merchant = register(fake_pey)
    call(api_event("PUT /v1/merchants/me", {"webhookSecret": "whsec_abc"}, token=merchant["siteToken"]))
    status, body = call(api_event("PUT /v1/merchants/me", {"peyApiKey": VALID_API_KEY}, token=merchant["siteToken"]))
    assert status == 200
    assert body["webhookConfigured"] is False


def charge_request(**overrides):
    return {"orderId": "123", "method": "qr", "amount": 150.5, "currency": "MXN", "concept": "Pedido 123 Tienda",
            "numRef": "123", "expiration": 600, **overrides}


def test_create_qr_charge(aws_env, fake_pey):
    merchant = register(fake_pey)
    status, body = call(api_event("POST /v1/charges", charge_request(), token=merchant["siteToken"],
                                  headers={"Idempotency-Key": "wc_order_abc:1"}))
    assert status == 201, body
    assert body["chargeId"].startswith("ch_")
    assert body["status"] == "pending"
    assert body["amount"] == 150.5
    assert body["qrImage"] == PNG_BASE64
    method, path, payload = fake_pey.calls[-1]
    assert (method, path) == ("POST", "/codi/qr")
    assert payload["generateImage"] is True
    assert payload["metadata"]["chargeId"] == body["chargeId"]


def test_same_idempotency_key_returns_same_charge(aws_env, fake_pey):
    merchant = register(fake_pey)
    event = api_event("POST /v1/charges", charge_request(), token=merchant["siteToken"],
                      headers={"Idempotency-Key": "wc_order_abc:1"})
    _, first = call(event)
    calls = len(fake_pey.calls)
    _, second = call(event)
    assert second["chargeId"] == first["chargeId"]
    assert second["qrImage"] == PNG_BASE64
    assert len(fake_pey.calls) == calls


def test_failed_pey_call_frees_idempotency_key(aws_env, fake_pey):
    merchant = register(fake_pey)
    event = api_event("POST /v1/charges", charge_request(), token=merchant["siteToken"],
                      headers={"Idempotency-Key": "wc_order_abc:1"})
    fake_pey.fail_next = (400, {"message": "Invalid amount", "type": "INVALID_AMOUNT"})
    status, body = call(event)
    assert status == 400
    assert body["error"]["message"] == "Invalid amount"
    status, body = call(event)
    assert status == 201


def test_push_charge_requires_phone(aws_env, fake_pey):
    merchant = register(fake_pey)
    status, body = call(api_event("POST /v1/charges", charge_request(method="pn"), token=merchant["siteToken"]))
    assert status == 400
    status, body = call(api_event("POST /v1/charges", charge_request(method="pn", phoneNumber="+52 55 1234 5678"),
                                  token=merchant["siteToken"]))
    assert status == 201
    assert fake_pey.calls[-1][2]["phoneNumber"] == "5512345678"


def test_link_charge_returns_payment_url(aws_env, fake_pey):
    merchant = register(fake_pey)
    status, body = call(api_event("POST /v1/charges", charge_request(
        method="link", successUrl="https://shop.example.com/ok", backUrl="https://shop.example.com/back"),
        token=merchant["siteToken"]))
    assert status == 201
    assert body["paymentUrl"].startswith("https://app.pey.mx/payment-link/")


def test_charge_validation(aws_env, fake_pey):
    merchant = register(fake_pey)
    for overrides in ({"method": "card"}, {"amount": 0}, {"numRef": "12345678"}, {"currency": "USD"}):
        status, _ = call(api_event("POST /v1/charges", charge_request(**overrides), token=merchant["siteToken"]))
        assert status == 400, overrides


def test_get_charge_is_scoped_to_its_store(aws_env, fake_pey):
    first = register(fake_pey)
    second = register(fake_pey)
    _, charge = call(api_event("POST /v1/charges", charge_request(), token=first["siteToken"]))
    status, body = call(api_event("GET /v1/charges/{chargeId}", token=first["siteToken"],
                                  path={"chargeId": charge["chargeId"]}))
    assert status == 200
    assert "qrImage" not in body
    status, _ = call(api_event("GET /v1/charges/{chargeId}", token=second["siteToken"],
                               path={"chargeId": charge["chargeId"]}))
    assert status == 404


def test_pey_rate_limit_becomes_503(aws_env, fake_pey, monkeypatch):
    merchant = register(fake_pey)
    from cobro_ya import pey

    monkeypatch.setattr(pey, "RETRY_DELAYS", ())
    fake_pey.fail_next = (429, {"message": "Too many requests", "type": "CALL_LIMIT_REACHED"})
    status, body = call(api_event("POST /v1/charges", charge_request(), token=merchant["siteToken"]))
    assert status == 503

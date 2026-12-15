import base64
import hashlib
import hmac
import json
import re
import time
from urllib.parse import parse_qs, urlsplit

import pytest
from cobro_ya import shopify, store
from cobro_ya.handlers import notify, reconcile, webhook
from cobro_ya.handlers import shopify as shopify_handler
from conftest import PNG_BASE64, VALID_API_KEY, queued_messages
from test_payments import SECRET as PEY_WEBHOOK_SECRET
from test_payments import webhook_event

APP_KEY = "test-client-id"
APP_SECRET = "test-client-secret"
SHOP = "tienda.myshopify.com"
ORDER_ID = "gid://shopify/Order/5001"
CONFIRMATION = "XPAV284CT"


class FakeShopify:
    """In-memory stand-in for the Shopify OAuth and Admin GraphQL endpoints, plugged into cobro_ya.shopify.sender."""

    def __init__(self):
        self.calls = []
        self.counter = 0
        self.scope = "write_orders"
        self.orders = {ORDER_ID: self.order()}
        self.refresh_status = 200

    @staticmethod
    def order(**overrides):
        return {
            "id": ORDER_ID, "name": "#1001", "confirmationNumber": CONFIRMATION, "cancelledAt": None,
            "displayFinancialStatus": "PENDING", "paymentGatewayNames": ["Pagar con CoDi®"],
            "totalOutstandingSet": {"shopMoney": {"amount": "349.50", "currencyCode": "MXN"}}, **overrides,
        }

    def tokens(self):
        self.counter += 1
        return {"access_token": f"shpat_{self.counter}", "scope": self.scope, "expires_in": 3600,
                "refresh_token": f"shprt_{self.counter}", "refresh_token_expires_in": 7776000}

    def __call__(self, method, url, headers, body, timeout):
        path = urlsplit(url).path
        if path == "/admin/oauth/access_token":
            form = {key: values[0] for key, values in parse_qs(body.decode()).items()}
            self.calls.append(("token", form))
            if form.get("grant_type") == "refresh_token" and self.refresh_status != 200:
                return self.refresh_status, b'{"error": "invalid_request"}'
            return 200, json.dumps(self.tokens()).encode()

        payload = json.loads(body)
        query = payload["query"]
        variables = payload["variables"]
        self.calls.append(("graphql", headers["X-Shopify-Access-Token"], query.split("(")[0].split()[-1], variables))
        if "CobroYaOrder" in query:
            return 200, json.dumps({"data": {"order": self.orders.get(variables["id"])}}).encode()
        if "CobroYaMarkPaid" in query:
            order = self.orders[variables["input"]["id"]]
            order["displayFinancialStatus"] = "PAID"
            return 200, json.dumps({"data": {"orderMarkAsPaid": {"order": order, "userErrors": []}}}).encode()
        if "CobroYaCancel" in query:
            self.orders[variables["orderId"]]["cancelledAt"] = "2026-12-02T00:00:00Z"
            return 200, json.dumps({"data": {"orderCancel": {"job": {"id": "j", "done": False},
                                                             "orderCancelUserErrors": []}}}).encode()
        if "CobroYaTag" in query:
            return 200, json.dumps({"data": {"tagsAdd": {"userErrors": []}}}).encode()
        return 400, b"{}"

    def mutations(self, name):
        return [call for call in self.calls if call[0] == "graphql" and call[2] == name]


@pytest.fixture
def fake_shopify(monkeypatch, aws_env, fake_pey):
    monkeypatch.setenv("SHOPIFY_API_KEY", APP_KEY)
    monkeypatch.setenv("SHOPIFY_API_SECRET", APP_SECRET)
    shopify.clear_cache()
    fake = FakeShopify()
    monkeypatch.setattr(shopify, "sender", fake)
    return fake


def signed_query(**params):
    message = "&".join(f"{key}={value}" for key, value in sorted(params.items()))
    return {**params, "hmac": hmac.new(APP_SECRET.encode(), message.encode(), hashlib.sha256).hexdigest()}


def event(route_key, query=None, body="", headers=None, cookies=None):
    return {
        "routeKey": route_key,
        "headers": {key.lower(): value for key, value in (headers or {}).items()},
        "queryStringParameters": query or {},
        "cookies": [f"{name}={value}" for name, value in (cookies or {}).items()],
        "body": body,
        "isBase64Encoded": False,
        "requestContext": {"domainName": "api.example.com"},
    }


def call(route_key, **kwargs):
    return shopify_handler.handler(event(route_key, **kwargs), None)


def cookie_value(response, name):
    for cookie in response.get("cookies", []):
        if cookie.startswith(f"{name}="):
            return cookie.split(";", 1)[0].split("=", 1)[1]
    return None


def b64url(data):
    return base64.urlsafe_b64encode(data).rstrip(b"=").decode()


def session_token(shop=SHOP, aud=APP_KEY, secret=APP_SECRET, expires_in=60, dest=None):
    # Checkout UI extensions send the bare shop domain in "dest".
    now = int(time.time())
    header = b64url(json.dumps({"alg": "HS256", "typ": "JWT"}).encode())
    claims = b64url(json.dumps({"dest": shop if dest is None else dest, "aud": aud,
                                "exp": now + expires_in, "nbf": now - 1, "iat": now}).encode())
    signature = b64url(hmac.new(secret.encode(), f"{header}.{claims}".encode(), hashlib.sha256).digest())
    return f"{header}.{claims}.{signature}"


def install_app(fake_shopify):
    started = call("GET /shopify/install", query=signed_query(shop=SHOP, timestamp=str(int(time.time()))))
    state = cookie_value(started, shopify_handler.STATE_COOKIE)
    done = call("GET /shopify/callback", query=signed_query(shop=SHOP, code="abc", state=state,
                                                            timestamp=str(int(time.time()))),
                cookies={shopify_handler.STATE_COOKIE: state})
    return cookie_value(done, shopify_handler.SESSION_COOKIE)


def save_setup(session, **fields):
    csrf = shopify.sign(f"csrf:{SHOP}", 600)
    form = "&".join(f"{key}={value}" for key, value in {"csrf": csrf, **fields}.items())
    return call("POST /shopify/setup", body=form, cookies={shopify_handler.SESSION_COOKIE: session})


@pytest.fixture
def configured_shop(fake_shopify):
    session = install_app(fake_shopify)
    assert save_setup(session, peyApiKey=VALID_API_KEY)["statusCode"] == 303
    assert save_setup(session, webhookSecret=PEY_WEBHOOK_SECRET, paymentWindowMinutes="15")["statusCode"] == 303
    return store.get_shop(SHOP)


def request_qr(token=None, order_id=ORDER_ID, confirmation=CONFIRMATION):
    response = call("GET /shopify/charge", query={"orderId": order_id, "confirmation": confirmation},
                    headers={"Authorization": f"Bearer {token or session_token()}"})
    return response["statusCode"], json.loads(response["body"]), response["headers"]


# --- Install, OAuth and setup ---


def test_install_redirects_to_shopify_authorization_with_state_cookie(fake_shopify):
    response = call("GET /shopify/install", query=signed_query(shop=SHOP, timestamp="1"))
    assert response["statusCode"] == 302
    location = urlsplit(response["headers"]["Location"])
    params = {key: values[0] for key, values in parse_qs(location.query).items()}
    assert location.netloc == SHOP and location.path == "/admin/oauth/authorize"
    assert params["client_id"] == APP_KEY
    assert params["scope"] == "read_orders,write_orders"
    assert params["redirect_uri"] == "https://api.example.com/shopify/callback"
    assert params["state"] == cookie_value(response, shopify_handler.STATE_COOKIE)


def test_install_with_bad_hmac_is_rejected(fake_shopify):
    query = signed_query(shop=SHOP, timestamp="1")
    query["timestamp"] = "2"
    assert call("GET /shopify/install", query=query)["statusCode"] == 401


def test_callback_stores_encrypted_expiring_tokens(fake_shopify):
    session = install_app(fake_shopify)
    assert shopify.unsign(session) == SHOP
    record = store.get_shop(SHOP)
    assert record["accessToken"] != "shpat_1" and record["refreshToken"] != "shprt_1"
    assert record["accessTokenExpiresAt"] > time.time() + 3000
    token_request = fake_shopify.calls[0][1]
    assert token_request["expiring"] == "1" and token_request["client_secret"] == APP_SECRET


def test_callback_with_other_state_is_rejected(fake_shopify):
    started = call("GET /shopify/install", query=signed_query(shop=SHOP, timestamp="1"))
    state = cookie_value(started, shopify_handler.STATE_COOKIE)
    response = call("GET /shopify/callback", query=signed_query(shop=SHOP, code="abc", state=state, timestamp="1"),
                    cookies={shopify_handler.STATE_COOKIE: "something-else"})
    assert response["statusCode"] == 403
    assert store.get_shop(SHOP) is None


def test_callback_without_required_scopes_is_rejected(fake_shopify):
    fake_shopify.scope = "read_products"
    install_app(fake_shopify)
    assert store.get_shop(SHOP) is None


def test_installed_shop_goes_straight_to_setup(fake_shopify):
    install_app(fake_shopify)
    response = call("GET /shopify/install", query=signed_query(shop=SHOP, timestamp="1"))
    assert response["headers"]["Location"] == "https://api.example.com/shopify/setup"
    assert cookie_value(response, shopify_handler.SESSION_COOKIE)


def test_setup_registers_merchant_and_saves_window(configured_shop):
    merchant = store.get_merchant(configured_shop["merchantId"])
    assert merchant["channel"] == "shopify"
    assert merchant["webhookConfigured"] is True
    assert configured_shop["paymentWindowMinutes"] == 15


def test_setup_page_shows_webhook_url(configured_shop):
    session = shopify.sign(SHOP, 600)
    page = call("GET /shopify/setup", cookies={shopify_handler.SESSION_COOKIE: session})
    assert page["statusCode"] == 200
    assert f"https://api.example.com/v1/webhooks/{configured_shop['merchantId']}" in page["body"]


def test_setup_rejects_bad_csrf_window_and_missing_session(fake_shopify):
    session = install_app(fake_shopify)
    forged = call("POST /shopify/setup", body="csrf=x&paymentWindowMinutes=20",
                  cookies={shopify_handler.SESSION_COOKIE: session})
    assert forged["statusCode"] == 403
    assert save_setup(session, paymentWindowMinutes="5")["statusCode"] == 400
    assert call("GET /shopify/setup")["statusCode"] == 401


# --- CoDi QR for an order ---


def test_qr_amount_comes_from_the_shopify_order(configured_shop, fake_pey):
    status, body, headers = request_qr()
    assert status == 200, body
    assert body["status"] == "pending" and body["amount"] == 349.5 and "qrImage" not in body
    assert headers["Access-Control-Allow-Origin"] == "*"
    token = body["qrImageUrl"].removeprefix("https://api.example.com/shopify/qr/")
    image = shopify_handler.handler({**event("GET /shopify/qr/{token}"), "pathParameters": {"token": token}}, None)
    assert image["statusCode"] == 200 and image["isBase64Encoded"] is True
    assert image["headers"]["Content-Type"] == "image/png" and image["body"] == PNG_BASE64
    forged = shopify_handler.handler({**event("GET /shopify/qr/{token}"),
                                      "pathParameters": {"token": token[:-1] + ("1" if token[-1] == "0" else "0")}}, None)
    assert forged["statusCode"] == 404
    qr_request = next(payload for method, path, payload in fake_pey.calls if path == "/codi/qr")
    assert qr_request["amount"] == 349.5
    assert qr_request["expiration"] == 15 * 60
    assert qr_request["numRef"] == "1001"
    charge = store.get_charge(configured_shop["merchantId"], body["chargeId"])
    assert charge["channel"] == "shopify" and charge["shopifyOrderId"] == ORDER_ID


def test_repeated_requests_return_the_same_qr_without_asking_shopify(configured_shop, fake_shopify):
    _, first, _ = request_qr()
    order_reads = len(fake_shopify.mutations("CobroYaOrder"))
    _, second, _ = request_qr(order_id="gid://shopify/OrderIdentity/5001")
    assert second["chargeId"] == first["chargeId"] and second["qrImageUrl"]
    assert len(fake_shopify.mutations("CobroYaOrder")) == order_reads


def test_wrong_confirmation_number_gets_nothing(configured_shop):
    status, _, _ = request_qr(confirmation="WRONG123")
    assert status == 404
    request_qr()
    status, _, _ = request_qr(confirmation="WRONG123")
    assert status == 404


def test_invalid_session_tokens_are_rejected(configured_shop):
    assert request_qr(token=session_token(secret="other"))[0] == 401
    assert request_qr(token=session_token(aud="other-app"))[0] == 401
    assert request_qr(token=session_token(expires_in=-60))[0] == 401
    assert request_qr(token="not-a-jwt")[0] == 401
    assert request_qr(token=session_token(dest="evil.example.com"))[0] == 401


def test_session_token_dest_may_be_a_url(configured_shop):
    assert request_qr(token=session_token(dest=f"https://{SHOP}"))[0] == 200


def test_order_not_created_yet_asks_to_retry(configured_shop, fake_shopify):
    fake_shopify.orders.clear()
    status, body, _ = request_qr()
    assert status == 202 and body["status"] == "preparing"


def test_orders_paid_another_way_get_no_qr(configured_shop, fake_shopify):
    fake_shopify.orders[ORDER_ID] = FakeShopify.order(paymentGatewayNames=["shopify_payments"])
    assert request_qr()[1]["status"] == "not_codi"


def test_store_not_configured(fake_shopify):
    install_app(fake_shopify)
    assert request_qr()[0] == 409


# --- Payment, expiry and cancellation ---


def pay(configured_shop, charge_id, transaction_id="01TX1", amount=349.5):
    charge = store.get_charge(configured_shop["merchantId"], charge_id)
    payload = {"type": "codi.qr.payment_received", "codiQrId": charge["peyRef"], "transactionId": transaction_id,
               "amount": amount, "datePaid": int(time.time()), "metadata": {"chargeId": charge_id}}
    merchant = {"merchantId": configured_shop["merchantId"]}
    status = webhook.handler(webhook_event(merchant, payload, message_id=transaction_id), None)["statusCode"]
    assert status == 200


def deliver_queue(aws_env):
    for message in queued_messages(aws_env["queue_url"]):
        notify.deliver(message)


def test_payment_marks_the_order_paid(configured_shop, fake_shopify, aws_env):
    _, qr, _ = request_qr()
    pay(configured_shop, qr["chargeId"])
    deliver_queue(aws_env)
    assert len(fake_shopify.mutations("CobroYaMarkPaid")) == 1
    assert fake_shopify.orders[ORDER_ID]["displayFinancialStatus"] == "PAID"
    assert request_qr()[1]["status"] == "paid"


def test_partial_payment_does_not_mark_the_order_paid(configured_shop, fake_shopify, aws_env):
    _, qr, _ = request_qr()
    pay(configured_shop, qr["chargeId"], amount=100)
    deliver_queue(aws_env)
    assert fake_shopify.mutations("CobroYaMarkPaid") == []


def expire_and_reconcile(configured_shop, charge_id, aws_env):
    merchant_id = configured_shop["merchantId"]
    charge = store.get_charge(merchant_id, charge_id)
    reconcile.check(merchant_id, charge_id, charge["expiresAt"] + 120)
    deliver_queue(aws_env)


def test_unpaid_order_is_cancelled_with_restock_after_one_check(configured_shop, fake_shopify, aws_env):
    _, qr, _ = request_qr()
    expire_and_reconcile(configured_shop, qr["chargeId"], aws_env)
    cancels = fake_shopify.mutations("CobroYaCancel")
    assert len(cancels) == 1
    variables = cancels[0][3]
    assert variables["restock"] is True and variables["notifyCustomer"] is True and variables["reason"] == "DECLINED"
    assert request_qr()[1]["status"] == "cancelled"


def test_payment_found_by_reconcile_is_not_cancelled(configured_shop, fake_shopify, fake_pey, aws_env):
    _, qr, _ = request_qr()
    charge = store.get_charge(configured_shop["merchantId"], qr["chargeId"])
    fake_pey.qr_transactions[charge["peyRef"]] = [
        {"id": "01LATE", "status": "PAID", "amount": 349.5, "datePaid": int(time.time())}]
    expire_and_reconcile(configured_shop, qr["chargeId"], aws_env)
    assert fake_shopify.mutations("CobroYaCancel") == []
    assert len(fake_shopify.mutations("CobroYaMarkPaid")) == 1


def test_payment_after_cancellation_tags_the_order(configured_shop, fake_shopify, aws_env):
    _, qr, _ = request_qr()
    expire_and_reconcile(configured_shop, qr["chargeId"], aws_env)
    pay(configured_shop, qr["chargeId"], transaction_id="01AFTER")
    deliver_queue(aws_env)
    assert fake_shopify.mutations("CobroYaMarkPaid") == []
    assert fake_shopify.mutations("CobroYaTag")[0][3]["tags"] == [shopify.LATE_PAYMENT_TAG]


# --- pey payment page for buyers on their phone ---


def open_pay_page(qr):
    token = qr["payUrl"].removeprefix("https://api.example.com/shopify/pay/")
    return shopify_handler.handler({**event("GET /shopify/pay/{token}"), "pathParameters": {"token": token}}, None)


def link_charge(configured_shop):
    record = store.get_idempotency(configured_shop["merchantId"], f"shopify:{ORDER_ID}:link")
    return store.get_charge(configured_shop["merchantId"], record["chargeId"])


def pay_link(configured_shop, transaction_id="01LINKTX", amount=349.5):
    charge = link_charge(configured_shop)
    payload = {"type": "payment_link.status_updated", "paymentLinkId": charge["peyRef"], "status": "PAID",
               "clientReferenceId": charge["chargeId"],
               "transactions": [{"transactionId": transaction_id, "amount": amount, "datePaid": int(time.time())}]}
    merchant = {"merchantId": configured_shop["merchantId"]}
    status = webhook.handler(webhook_event(merchant, payload, message_id=transaction_id), None)["statusCode"]
    assert status == 200


def test_pay_page_opens_the_pey_payment_page_once(configured_shop, fake_pey):
    _, qr, _ = request_qr()
    first = open_pay_page(qr)
    assert first["statusCode"] == 303 and first["headers"]["Location"].startswith("https://app.pey.mx/payment-link/")
    assert open_pay_page(qr)["headers"]["Location"] == first["headers"]["Location"]
    creates = [payload for method, path, payload in fake_pey.calls if path == "/payment-link/create"]
    assert len(creates) == 1
    assert creates[0]["amount"] == 349.5
    assert creates[0]["successUrl"] == creates[0]["backUrl"] == qr["payUrl"] + "?done=1"
    qr_charge = store.get_charge(configured_shop["merchantId"], qr["chargeId"])
    link = link_charge(configured_shop)
    assert link["channel"] == "shopify" and link["shopifyOrderId"] == ORDER_ID
    assert link["expiresAt"] >= qr_charge["expiresAt"]

    forged = qr["payUrl"][:-1] + ("1" if qr["payUrl"][-1] == "0" else "0")
    assert open_pay_page({"payUrl": forged})["statusCode"] == 404


def test_paying_the_payment_page_marks_the_order_paid(configured_shop, fake_shopify, aws_env):
    _, qr, _ = request_qr()
    open_pay_page(qr)
    pay_link(configured_shop)
    deliver_queue(aws_env)
    assert len(fake_shopify.mutations("CobroYaMarkPaid")) == 1
    assert fake_shopify.mutations("CobroYaTag") == []
    status, body, _ = request_qr()
    assert body["status"] == "paid" and "payUrl" not in body
    done = open_pay_page(qr)
    assert done["statusCode"] == 200 and "Pago recibido" in done["body"]


def test_paid_order_does_not_open_a_payment_page(configured_shop, fake_shopify, fake_pey):
    _, qr, _ = request_qr()
    fake_shopify.orders[ORDER_ID]["displayFinancialStatus"] = "PAID"
    response = open_pay_page(qr)
    assert response["statusCode"] == 200 and "Pago recibido" in response["body"]
    assert not any(path == "/payment-link/create" for _, path, _ in fake_pey.calls)


def test_order_query_only_asks_for_fields_the_app_can_read():
    # Fields such as statusPageUrl need approval for protected customer data: asking for one fails the whole query.
    fields = set(re.findall(r"\b[a-zA-Z]+\b", shopify.ORDER_QUERY.split("order(id: $id)")[1]))
    assert fields <= {"id", "name", "confirmationNumber", "cancelledAt", "displayFinancialStatus", "paymentGatewayNames",
                      "totalOutstandingSet", "shopMoney", "amount", "currencyCode"}


def test_order_is_cancelled_only_when_both_charges_expired(configured_shop, fake_shopify, aws_env):
    _, qr, _ = request_qr()
    open_pay_page(qr)
    link = link_charge(configured_shop)
    store.update_charge(configured_shop["merchantId"], link["chargeId"], {"expiresAt": link["expiresAt"] + 300})
    expire_and_reconcile(configured_shop, qr["chargeId"], aws_env)
    assert fake_shopify.mutations("CobroYaCancel") == []
    assert request_qr()[1]["status"] == "expired"
    expire_and_reconcile(configured_shop, link["chargeId"], aws_env)
    assert len(fake_shopify.mutations("CobroYaCancel")) == 1


def test_late_payment_on_the_payment_page_tags_the_order(configured_shop, fake_shopify, aws_env):
    _, qr, _ = request_qr()
    open_pay_page(qr)
    expire_and_reconcile(configured_shop, qr["chargeId"], aws_env)
    expire_and_reconcile(configured_shop, link_charge(configured_shop)["chargeId"], aws_env)
    assert len(fake_shopify.mutations("CobroYaCancel")) == 1
    pay_link(configured_shop, transaction_id="01LATELINK")
    deliver_queue(aws_env)
    assert fake_shopify.mutations("CobroYaMarkPaid") == []
    assert fake_shopify.mutations("CobroYaTag")[0][3]["tags"] == [shopify.LATE_PAYMENT_TAG]


def test_order_paid_twice_is_tagged_for_a_refund(configured_shop, fake_shopify, aws_env):
    _, qr, _ = request_qr()
    open_pay_page(qr)
    pay(configured_shop, qr["chargeId"])
    deliver_queue(aws_env)
    assert fake_shopify.mutations("CobroYaTag") == []
    pay_link(configured_shop)
    deliver_queue(aws_env)
    assert fake_shopify.orders[ORDER_ID]["displayFinancialStatus"] == "PAID"
    assert [call[3]["tags"] for call in fake_shopify.mutations("CobroYaTag")] == [[shopify.DOUBLE_PAYMENT_TAG]]


# --- Tokens and webhooks ---


def test_expired_access_token_is_refreshed(configured_shop, fake_shopify):
    store.update_shop(SHOP, {"accessTokenExpiresAt": int(time.time()) - 1})
    request_qr()
    refresh = [call for call in fake_shopify.calls if call[0] == "token" and call[1].get("grant_type")]
    assert len(refresh) == 1 and refresh[0][1]["refresh_token"] == "shprt_1"
    assert fake_shopify.mutations("CobroYaOrder")[-1][1] == "shpat_2"


def test_rejected_refresh_token_flags_the_shop(configured_shop, fake_shopify):
    store.update_shop(SHOP, {"accessTokenExpiresAt": int(time.time()) - 1})
    fake_shopify.refresh_status = 401
    assert request_qr()[0] == 502
    assert store.get_shop(SHOP)["needsReauthorization"] is True


def shopify_webhook(topic, payload, secret=APP_SECRET):
    body = json.dumps(payload)
    signature = base64.b64encode(hmac.new(secret.encode(), body.encode(), hashlib.sha256).digest()).decode()
    return call("POST /shopify/webhooks", body=body, headers={
        "X-Shopify-Hmac-Sha256": signature, "X-Shopify-Topic": topic, "X-Shopify-Shop-Domain": SHOP})


def test_uninstall_forgets_tokens_and_redact_deletes_the_shop(configured_shop):
    assert shopify_webhook("app/uninstalled", {})["statusCode"] == 200
    record = store.get_shop(SHOP)
    assert "accessToken" not in record and record["merchantId"] == configured_shop["merchantId"]
    assert shopify_webhook("shop/redact", {"shop_domain": SHOP})["statusCode"] == 200
    assert store.get_shop(SHOP) is None


def test_compliance_webhooks_are_acknowledged_and_bad_signatures_rejected(configured_shop):
    assert shopify_webhook("customers/data_request", {"customer": {"id": 1}})["statusCode"] == 200
    assert shopify_webhook("customers/redact", {"customer": {"id": 1}})["statusCode"] == 200
    assert shopify_webhook("customers/redact", {}, secret="wrong")["statusCode"] == 401

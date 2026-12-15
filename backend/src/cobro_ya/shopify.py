"""Shopify: request signatures, session tokens, OAuth with expiring offline tokens and the Admin GraphQL API."""

import base64
import hashlib
import hmac
import json
import re
import time
import urllib.parse
from collections.abc import Callable

from cobro_ya import aws, config, crypto, log, pey, store

TIMEOUT_SECONDS = 8
REFRESH_MARGIN_SECONDS = 120
SESSION_TOKEN_LEEWAY_SECONDS = 10
SHOP_PATTERN = re.compile(r"^[a-z0-9][a-z0-9-]*\.myshopify\.com$")
CODI_GATEWAY_HINT = "codi"
LATE_PAYMENT_TAG = "cobro-ya-pago-tardio"
DOUBLE_PAYMENT_TAG = "cobro-ya-pago-doble"

Sender = Callable[[str, str, dict, bytes | None, float], tuple[int, bytes]]
sender: Sender = pey.send_http

_secret_cache: dict[str, str] = {}


class ShopifyError(Exception):
    """A failed call to Shopify. retryable tells whether trying again later can succeed."""

    def __init__(self, status: int, message: str, retryable: bool = False):
        """Create an error with the HTTP status (0 when Shopify could not be reached)."""
        super().__init__(message)
        self.status = status
        self.message = message
        self.retryable = retryable


class ReauthorizeRequired(ShopifyError):
    """The stored tokens of a shop no longer work; the merchant must open the app again."""


# --- App credentials --------------------------------------------------------------------------------------------


def app_secret() -> str:
    """Return the client secret of the Shopify app (env var in tests, SSM SecureString in AWS)."""
    if config.shopify_api_secret():
        return config.shopify_api_secret()
    parameter = config.shopify_secret_parameter()
    if not parameter:
        raise RuntimeError("SHOPIFY_SECRET_PARAMETER is not configured")
    if parameter not in _secret_cache:
        answer = aws.ssm().get_parameter(Name=parameter, WithDecryption=True)
        _secret_cache[parameter] = answer["Parameter"]["Value"]
    return _secret_cache[parameter]


def clear_cache() -> None:
    """Forget the cached app secret (used by tests)."""
    _secret_cache.clear()


def valid_shop(shop: str) -> bool:
    """Tell whether a value is a shop domain such as example.myshopify.com."""
    return bool(SHOP_PATTERN.fullmatch(shop or ""))


# --- Signatures ---------------------------------------------------------------------------------------------------


def _hmac_hex(message: str) -> str:
    return hmac.new(app_secret().encode(), message.encode(), hashlib.sha256).hexdigest()


def verify_query_hmac(params: dict) -> bool:
    """Verify the hmac parameter Shopify adds to install and OAuth callback URLs."""
    received = str(params.get("hmac") or "")
    message = "&".join(f"{key}={value}" for key, value in sorted(params.items()) if key != "hmac")
    return bool(received) and hmac.compare_digest(_hmac_hex(message), received)


def verify_webhook(body: bytes, received: str) -> bool:
    """Verify X-Shopify-Hmac-Sha256: base64 HMAC-SHA256 of the raw body with the client secret."""
    expected = base64.b64encode(hmac.new(app_secret().encode(), body, hashlib.sha256).digest()).decode()
    return bool(received) and hmac.compare_digest(expected, received)


def sign(value: str, ttl_seconds: int) -> str:
    """Return value.expiry.signature, used for the OAuth state, the setup session cookie and CSRF tokens."""
    expires_at = int(time.time()) + ttl_seconds
    payload = f"{value}.{expires_at}"
    return f"{payload}.{_hmac_hex(payload)}"


def unsign(signed: str) -> str | None:
    """Return the value of a string made by sign() if its signature is valid and it has not expired."""
    try:
        payload, signature = signed.rsplit(".", 1)
        value, expires_at = payload.rsplit(".", 1)
        expired = int(expires_at) < time.time()
    except ValueError:
        return None
    if expired or not hmac.compare_digest(_hmac_hex(payload), signature):
        return None
    return value


def _b64url_decode(part: str) -> bytes:
    return base64.urlsafe_b64decode(part + "=" * (-len(part) % 4))


def verify_session_token(token: str) -> str | None:
    """Verify a session token sent by the checkout UI extension (HS256 JWT). Return the shop domain, or None."""
    try:
        header_part, payload_part, signature_part = token.split(".")
        header = json.loads(_b64url_decode(header_part))
        claims = json.loads(_b64url_decode(payload_part))
        signature = _b64url_decode(signature_part)
    except (ValueError, UnicodeDecodeError):
        return None

    if header.get("alg") != "HS256":
        return None
    expected = hmac.new(app_secret().encode(), f"{header_part}.{payload_part}".encode(), hashlib.sha256).digest()
    if not hmac.compare_digest(expected, signature):
        return None

    now = time.time()
    if float(claims.get("exp", 0)) < now - SESSION_TOKEN_LEEWAY_SECONDS:
        return None
    if float(claims.get("nbf", 0)) > now + SESSION_TOKEN_LEEWAY_SECONDS:
        return None
    if claims.get("aud") != config.shopify_api_key():
        return None

    # Checkout UI extensions send the bare domain ("shop.myshopify.com"); admin tokens send a URL.
    dest = str(claims.get("dest") or "")
    shop = (urllib.parse.urlsplit(dest).hostname or "") if "://" in dest else dest.lower()
    return shop if valid_shop(shop) else None


# --- OAuth --------------------------------------------------------------------------------------------------------


def authorize_url(shop: str, redirect_uri: str, state: str) -> str:
    """Return the Shopify page where the merchant approves the app (authorization code grant)."""
    query = urllib.parse.urlencode({
        "client_id": config.shopify_api_key(),
        "scope": config.shopify_scopes(),
        "redirect_uri": redirect_uri,
        "state": state,
    })
    return f"https://{shop}/admin/oauth/authorize?{query}"


def exchange_code(shop: str, code: str) -> dict:
    """Exchange an authorization code for an expiring offline access token and its refresh token."""
    return _token_request(shop, {"code": code, "expiring": "1"})


def _token_request(shop: str, fields: dict) -> dict:
    body = urllib.parse.urlencode({
        "client_id": config.shopify_api_key(),
        "client_secret": app_secret(),
        **fields,
    }).encode()
    headers = {"Content-Type": "application/x-www-form-urlencoded", "Accept": "application/json"}
    try:
        status, answer = sender("POST", f"https://{shop}/admin/oauth/access_token", headers, body, TIMEOUT_SECONDS)
    except OSError as exc:
        raise ShopifyError(0, f"Shopify unreachable: {exc}", retryable=True) from exc
    if status == 401:
        raise ReauthorizeRequired(401, "Shopify rejected the refresh token")
    if status >= 500 or status == 429:
        raise ShopifyError(status, "Shopify token endpoint unavailable", retryable=True)
    if status != 200:
        raise ShopifyError(status, "Shopify token request failed")
    return json.loads(answer)


def token_fields(shop: str, tokens: dict) -> dict:
    """Return the encrypted tokens and expiry times to store for a shop."""
    now = int(time.time())
    return {
        "accessToken": crypto.encrypt(tokens["access_token"], shop, "shopifyAccessToken"),
        "accessTokenExpiresAt": now + int(tokens.get("expires_in") or 0),
        "refreshToken": crypto.encrypt(tokens["refresh_token"], shop, "shopifyRefreshToken"),
        "refreshTokenExpiresAt": now + int(tokens.get("refresh_token_expires_in") or 0),
        "scope": str(tokens.get("scope") or ""),
    }


def missing_scopes(granted: str) -> list[str]:
    """Return the requested scopes that were not granted (a write scope includes its read scope)."""
    have = set(granted.split(","))
    missing = []
    for scope in config.shopify_scopes().split(","):
        if scope in have or (scope.startswith("read_") and f"write_{scope[5:]}" in have):
            continue
        missing.append(scope)
    return missing


def access_token(shop_record: dict) -> str:
    """Return a valid access token for a shop, refreshing it first when it is about to expire."""
    shop = shop_record["shop"]
    if not shop_record.get("accessToken"):
        raise ReauthorizeRequired(401, "The app is not installed on this shop")
    if int(shop_record.get("accessTokenExpiresAt") or 0) - REFRESH_MARGIN_SECONDS > time.time():
        return crypto.decrypt(shop_record["accessToken"], shop, "shopifyAccessToken")

    refresh_token = crypto.decrypt(shop_record["refreshToken"], shop, "shopifyRefreshToken")
    try:
        tokens = _token_request(shop, {"grant_type": "refresh_token", "refresh_token": refresh_token})
    except ReauthorizeRequired:
        store.update_shop(shop, {"needsReauthorization": True})
        log.error("shopify refresh token rejected", shop=shop)
        raise
    store.update_shop(shop, {**token_fields(shop, tokens), "needsReauthorization": False})
    log.info("shopify token refreshed", shop=shop)
    return tokens["access_token"]


# --- Admin GraphQL ------------------------------------------------------------------------------------------------


def graphql(shop_record: dict, query: str, variables: dict) -> dict:
    """Run an Admin GraphQL request for a shop and return its data."""
    shop = shop_record["shop"]
    url = f"https://{shop}/admin/api/{config.shopify_api_version()}/graphql.json"
    headers = {
        "Content-Type": "application/json",
        "Accept": "application/json",
        "X-Shopify-Access-Token": access_token(shop_record),
    }
    body = json.dumps({"query": query, "variables": variables}).encode()
    try:
        status, answer = sender("POST", url, headers, body, TIMEOUT_SECONDS)
    except OSError as exc:
        raise ShopifyError(0, f"Shopify unreachable: {exc}", retryable=True) from exc

    if status == 401:
        raise ReauthorizeRequired(401, "Shopify rejected the access token")
    if status >= 500 or status == 429:
        raise ShopifyError(status, "Shopify Admin API unavailable", retryable=True)
    if status != 200:
        raise ShopifyError(status, "Shopify Admin API request failed")

    result = json.loads(answer)
    if result.get("errors"):
        throttled = any((error.get("extensions") or {}).get("code") == "THROTTLED" for error in result["errors"])
        raise ShopifyError(status, f"GraphQL errors: {result['errors']}", retryable=throttled)
    return result.get("data") or {}


ORDER_QUERY = """
query CobroYaOrder($id: ID!) {
  order(id: $id) {
    id
    name
    confirmationNumber
    cancelledAt
    displayFinancialStatus
    paymentGatewayNames
    statusPageUrl
    totalOutstandingSet { shopMoney { amount currencyCode } }
  }
}
"""

MARK_PAID_MUTATION = """
mutation CobroYaMarkPaid($input: OrderMarkAsPaidInput!) {
  orderMarkAsPaid(input: $input) {
    order { id displayFinancialStatus }
    userErrors { field message }
  }
}
"""

CANCEL_MUTATION = """
mutation CobroYaCancel($orderId: ID!, $reason: OrderCancelReason!, $restock: Boolean!, $notifyCustomer: Boolean,
                       $staffNote: String) {
  orderCancel(orderId: $orderId, reason: $reason, restock: $restock, notifyCustomer: $notifyCustomer,
              staffNote: $staffNote) {
    job { id done }
    orderCancelUserErrors { field message code }
  }
}
"""

TAGS_ADD_MUTATION = """
mutation CobroYaTag($id: ID!, $tags: [String!]!) {
  tagsAdd(id: $id, tags: $tags) {
    userErrors { field message }
  }
}
"""


def get_order(shop_record: dict, order_id: str) -> dict | None:
    """Return the fields of an order that decide whether it can be paid with CoDi."""
    return graphql(shop_record, ORDER_QUERY, {"id": order_id}).get("order")


def is_codi_order(order: dict) -> bool:
    """Tell whether the buyer chose the manual "Pagar con CoDi" payment method."""
    return any(CODI_GATEWAY_HINT in name.lower() for name in order.get("paymentGatewayNames") or [])


def mark_paid(shop_record: dict, order_id: str) -> None:
    """Mark an order as paid. An order that is already paid counts as success."""
    data = graphql(shop_record, MARK_PAID_MUTATION, {"input": {"id": order_id}})["orderMarkAsPaid"]
    order = data.get("order") or {}
    if data.get("userErrors") and order.get("displayFinancialStatus") != "PAID":
        raise ShopifyError(200, f"orderMarkAsPaid failed: {data['userErrors']}")


def cancel_unpaid(shop_record: dict, order_id: str, staff_note: str) -> None:
    """Cancel an order whose CoDi payment window ended, putting its items back in stock and telling the buyer."""
    data = graphql(shop_record, CANCEL_MUTATION, {
        "orderId": order_id,
        "reason": "DECLINED",
        "restock": True,
        "notifyCustomer": True,
        "staffNote": staff_note,
    })["orderCancel"]
    if data.get("orderCancelUserErrors"):
        raise ShopifyError(200, f"orderCancel failed: {data['orderCancelUserErrors']}")


def tag_late_payment(shop_record: dict, order_id: str) -> None:
    """Tag an order that was paid after it had been cancelled, so the merchant can find it."""
    tag_order(shop_record, order_id, LATE_PAYMENT_TAG)


def tag_order(shop_record: dict, order_id: str, tag: str) -> None:
    """Add a tag to an order, such as the ones that flag a payment the merchant has to refund."""
    data = graphql(shop_record, TAGS_ADD_MUTATION, {"id": order_id, "tags": [tag]})["tagsAdd"]
    if data.get("userErrors"):
        raise ShopifyError(200, f"tagsAdd failed: {data['userErrors']}")

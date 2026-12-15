"""Lambda behind the /shopify routes: app install, setup page, order QR and pey payment page, and webhooks."""

import hashlib
import html
import re
import secrets
import time
import urllib.parse

from cobro_ya import apigw, charges, config, log, merchants, shopify, store
from cobro_ya.errors import ApiError

STATE_COOKIE = "cy_shopify_state"
SESSION_COOKIE = "cy_shopify_session"
STATE_TTL_SECONDS = 600
SESSION_TTL_SECONDS = 8 * 3600
DEFAULT_WINDOW_MINUTES = 10
MIN_WINDOW_MINUTES = 10
MAX_WINDOW_MINUTES = 60
QR_URL_GRACE_SECONDS = 300
ORDER_ID_PATTERN = re.compile(r"^gid://shopify/(?:Order|OrderIdentity)/(\d{1,20})$")
CONFIRMATION_PATTERN = re.compile(r"^[A-Za-z0-9]{1,32}$")
CORS_HEADERS = {
    "Access-Control-Allow-Origin": "*",
    "Access-Control-Allow-Headers": "Authorization, Content-Type",
    "Access-Control-Allow-Methods": "GET, OPTIONS",
    "Access-Control-Max-Age": "86400",
}
PAGE_CSP = "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'"


def handler(event: dict, context) -> dict:
    """Dispatch a /shopify request to its route."""
    route = ROUTES.get(event.get("routeKey", ""))
    try:
        if route is None:
            raise ApiError(404, "NOT_FOUND", "Route not found.")
        return route(event)
    except ApiError as error:
        log.warning("shopify request rejected", routeKey=event.get("routeKey"), code=error.code)
        response = apigw.error_response(error)
        if event.get("routeKey", "").split(" ")[-1].startswith(("/shopify/charge", "/shopify/qr")):
            response["headers"].update(CORS_HEADERS)
        return response
    except Exception:
        log.error("shopify request failed", routeKey=event.get("routeKey"), exc_info=True)
        return apigw.error_response(ApiError(500, "INTERNAL_ERROR", "Unexpected error. Please retry."))


# --- Install and OAuth --------------------------------------------------------------------------------------------


def install(event: dict) -> dict:
    """GET /shopify/install: the app URL Shopify opens on install and whenever the merchant opens the app."""
    params = event.get("queryStringParameters") or {}
    shop = str(params.get("shop") or "")
    if not shopify.valid_shop(shop) or not shopify.verify_query_hmac(params):
        return _page(401, "Enlace no válido", "<p>Abre Cobro Ya desde el panel de administración de Shopify.</p>")

    shop_record = store.get_shop(shop)
    if shop_record and shop_record.get("refreshToken") and not shop_record.get("needsReauthorization"):
        return _redirect(_url(event, "/shopify/setup"), [_session_cookie(shop)])

    state = shopify.sign(f"{shop}:{secrets.token_urlsafe(16)}", STATE_TTL_SECONDS)
    target = shopify.authorize_url(shop, _url(event, "/shopify/callback"), state)
    return _redirect(target, [_cookie(STATE_COOKIE, state, STATE_TTL_SECONDS)])


def callback(event: dict) -> dict:
    """GET /shopify/callback: verify the OAuth answer, store the shop tokens and open the setup page."""
    params = event.get("queryStringParameters") or {}
    shop = str(params.get("shop") or "")
    state = str(params.get("state") or "")
    signed_shop = (shopify.unsign(state) or "").split(":", 1)[0]

    if (
        not shopify.valid_shop(shop)
        or not shopify.verify_query_hmac(params)
        or not state
        or state != _cookies(event).get(STATE_COOKIE)
        or signed_shop != shop
    ):
        log.warning("invalid shopify oauth callback", shop=shop)
        return _page(403, "No se pudo verificar la instalación",
                     "<p>Vuelve a abrir Cobro Ya desde el panel de administración de Shopify.</p>")

    tokens = shopify.exchange_code(shop, str(params.get("code") or ""))
    missing = shopify.missing_scopes(str(tokens.get("scope") or ""))
    if missing:
        return _page(403, "Faltan permisos", f"<p>Cobro Ya necesita estos permisos: {html.escape(', '.join(missing))}."
                                             " Vuelve a instalar la app y acéptalos.</p>")

    store.save_shop(shop, {**shopify.token_fields(shop, tokens), "needsReauthorization": False})
    log.info("shopify app installed", shop=shop)
    return _redirect(_url(event, "/shopify/setup"),
                     [_session_cookie(shop), _cookie(STATE_COOKIE, "", 0)])


# --- Merchant setup page ------------------------------------------------------------------------------------------


def setup_page(event: dict) -> dict:
    """GET /shopify/setup: connection status, pey credentials and the payment window."""
    shop = _session_shop(event)
    if not shop:
        return _expired_session_page()
    saved = apigw.query_parameter(event, "saved") == "1"
    return _setup_page(event, shop, notice="Cambios guardados." if saved else "")


def save_setup(event: dict) -> dict:
    """POST /shopify/setup: save the pey API key, the pey webhook secret and the payment window."""
    shop = _session_shop(event)
    if not shop:
        return _expired_session_page()
    form = _form(event)
    if shopify.unsign(form.get("csrf", "")) != f"csrf:{shop}":
        return _setup_page(event, shop, error="La sesión expiró. Vuelve a intentarlo.", status=403)

    shop_record = store.get_shop(shop) or {}
    merchant_id = shop_record.get("merchantId", "")
    try:
        api_key = form.get("peyApiKey", "").strip()
        if api_key:
            if merchant_id:
                fields, remove = merchants.api_key_fields(merchant_id, api_key)
                store.update_merchant(merchant_id, fields, remove)
            else:
                merchant_id = merchants.register(api_key, f"https://{shop}", channel="shopify")["merchantId"]
                store.update_shop(shop, {"merchantId": merchant_id})

        webhook_secret = form.get("webhookSecret", "").strip()
        if webhook_secret:
            if not merchant_id:
                raise ApiError(400, "INVALID_PARAMETER", "Primero conecta tu API key de pey.")
            store.update_merchant(merchant_id, merchants.webhook_secret_fields(merchant_id, webhook_secret))

        window = _window_minutes(form.get("paymentWindowMinutes", ""))
        if window is not None:
            store.update_shop(shop, {"paymentWindowMinutes": window})
    except ApiError as error:
        return _setup_page(event, shop, error=_spanish_error(error), status=error.status)

    log.info("shopify setup saved", shop=shop, merchantId=merchant_id)
    return _redirect(_url(event, "/shopify/setup?saved=1"), status=303)


def _window_minutes(value: str) -> int | None:
    if not value:
        return None
    try:
        minutes = int(value)
    except ValueError as exc:
        raise ApiError(400, "INVALID_PARAMETER", "El tiempo para pagar debe ser un número de minutos.") from exc
    if not MIN_WINDOW_MINUTES <= minutes <= MAX_WINDOW_MINUTES:
        raise ApiError(400, "INVALID_PARAMETER",
                       f"El tiempo para pagar debe estar entre {MIN_WINDOW_MINUTES} y {MAX_WINDOW_MINUTES} minutos.")
    return minutes


def _spanish_error(error: ApiError) -> str:
    messages = {
        "INVALID_API_KEY": "pey no aceptó esta API key. Revísala en portal.pey.mx.",
        "PEY_UNAVAILABLE": "No pudimos comunicarnos con pey. Intenta de nuevo en un momento.",
    }
    if error.code == "INVALID_PARAMETER" and "whsec_" in error.message:
        return "El secreto del webhook debe empezar con whsec_."
    return messages.get(error.code, error.message)


def _setup_page(event: dict, shop: str, notice: str = "", error: str = "", status: int = 200) -> dict:
    shop_record = store.get_shop(shop) or {}
    merchant = store.get_merchant(shop_record["merchantId"]) if shop_record.get("merchantId") else None
    window = int(shop_record.get("paymentWindowMinutes") or DEFAULT_WINDOW_MINUTES)
    connected = merchant is not None
    webhook_ready = bool(merchant and merchant.get("webhookConfigured"))
    csrf = shopify.sign(f"csrf:{shop}", SESSION_TTL_SECONDS)

    def step(done: bool, text: str) -> str:
        return f'<li class="{"done" if done else "todo"}">{"✓" if done else "○"} {text}</li>'

    webhook_block = ""
    if connected:
        webhook_url = f"{apigw.base_url(event, config.public_api_url())}/v1/webhooks/{merchant['merchantId']}"
        webhook_block = f"""
        <h2>2. Webhook de pey</h2>
        <p>En <a href="https://portal.pey.mx" target="_blank" rel="noopener">portal.pey.mx</a> → Webhooks, pega esta
        URL y copia aquí el secreto que te da pey (empieza con <code>whsec_</code>).</p>
        <p><code class="url">{html.escape(webhook_url)}</code></p>
        <label>Secreto del webhook
          <input name="webhookSecret" type="password" autocomplete="off"
                 placeholder="{'Configurado ✓ (escribe uno nuevo para cambiarlo)' if webhook_ready else 'whsec_…'}">
        </label>"""

    body = f"""
    {f'<p class="notice">{html.escape(notice)}</p>' if notice else ''}
    {f'<p class="error">{html.escape(error)}</p>' if error else ''}
    <ul class="steps">
      {step(connected, "API key de pey conectada")}
      {step(webhook_ready, "Webhook de pey configurado")}
      {step(False, "Método de pago manual <b>Pagar con CoDi®</b> creado en Shopify (ver abajo)")}
      {step(False, "Bloque de Cobro Ya agregado a las páginas de Gracias y Estado del pedido")}
    </ul>
    <form method="post" action="/shopify/setup">
      <input type="hidden" name="csrf" value="{html.escape(csrf)}">
      <h2>1. API key de pey</h2>
      <label>API key
        <input name="peyApiKey" type="password" autocomplete="off"
               placeholder="{'Conectada ✓ (escribe una nueva para cambiarla)' if connected else 'sk_live_…'}">
      </label>
      {webhook_block}
      <h2>{'3' if connected else '2'}. Tiempo para pagar</h2>
      <p>Si el cliente no paga en este tiempo, el pedido se cancela y el inventario se libera.</p>
      <label>Minutos ({MIN_WINDOW_MINUTES} a {MAX_WINDOW_MINUTES})
        <input name="paymentWindowMinutes" type="number" min="{MIN_WINDOW_MINUTES}" max="{MAX_WINDOW_MINUTES}"
               value="{window}">
      </label>
      <button type="submit">Guardar</button>
    </form>
    <h2>En tu panel de Shopify</h2>
    <ol>
      <li>Configuración → Pagos → <b>Métodos de pago manuales</b> → Crear método de pago personalizado.
          Nombre: <b>Pagar con CoDi®</b> (debe incluir «CoDi»). Instrucciones: «Al confirmar tu pedido verás un
          código QR para pagar desde la app de tu banco».</li>
      <li>Configuración → <b>Checkout</b> → <b>Editar</b>. En el selector de páginas de arriba elige <b>Gracias</b>
          (Thank you), agrega el bloque de la app <b>Cobro Ya</b> y guarda. Repite en <b>Estado del pedido</b>
          (Order status).</li>
    </ol>
    <p class="shop">Tienda: {html.escape(shop)}</p>"""
    return _page(status, "Cobro Ya: cobra con CoDi®", body)


# --- CoDi QR for an order (checkout UI extension) -----------------------------------------------------------------


def charge_preflight(event: dict) -> dict:
    """OPTIONS /shopify/charge: CORS preflight from the checkout UI extension."""
    return {"statusCode": 204, "headers": dict(CORS_HEADERS), "body": ""}


def order_charge(event: dict) -> dict:
    """GET /shopify/charge?orderId=&confirmation=: return the CoDi QR of an order, creating it the first time."""
    authorization = apigw.header(event, "authorization")
    shop = shopify.verify_session_token(authorization.removeprefix("Bearer ").strip())
    if not shop:
        raise ApiError(401, "UNAUTHORIZED", "Invalid session token.")

    match = ORDER_ID_PATTERN.fullmatch(apigw.query_parameter(event, "orderId"))
    confirmation = apigw.query_parameter(event, "confirmation").upper()
    if not match or not CONFIRMATION_PATTERN.fullmatch(confirmation):
        raise ApiError(400, "INVALID_PARAMETER", "orderId and confirmation are required.")
    order_id = f"gid://shopify/Order/{match.group(1)}"
    confirmation_hash = hashlib.sha256(f"{shop}:{order_id}:{confirmation}".encode()).hexdigest()

    shop_record = store.get_shop(shop)
    merchant = store.get_merchant(shop_record["merchantId"]) if shop_record and shop_record.get("merchantId") else None
    if not merchant or not merchant.get("webhookConfigured"):
        raise ApiError(409, "NOT_CONFIGURED", "Cobro Ya is not configured in this store yet.")

    idempotency_key = f"shopify:{order_id}"
    existing = store.get_idempotency(merchant["merchantId"], idempotency_key)
    if existing and existing.get("state") == "done":
        charge = store.get_charge(merchant["merchantId"], existing["chargeId"])
        if not charge or charge.get("shopifyConfirmationHash") != confirmation_hash:
            raise ApiError(404, "NOT_FOUND", "Order not found.")
        return _charge_response(event, charge)

    try:
        order = shopify.get_order(shop_record, order_id)
    except shopify.ShopifyError as error:
        log.warning("could not read shopify order", shop=shop, orderId=order_id, error=error.message)
        raise ApiError(502, "SHOPIFY_UNAVAILABLE", "Shopify is not available right now. Retry in a moment.") from error

    if order is None:
        # On the Thank you page the order may not exist yet: the extension retries.
        return _cors(apigw.response(202, {"status": "preparing"}))
    if str(order.get("confirmationNumber") or "").upper() != confirmation:
        raise ApiError(404, "NOT_FOUND", "Order not found.")
    if not shopify.is_codi_order(order):
        return _cors(apigw.response(200, {"status": "not_codi"}))
    if order.get("cancelledAt"):
        return _cors(apigw.response(200, {"status": "cancelled"}))
    if order.get("displayFinancialStatus") == "PAID":
        return _cors(apigw.response(200, {"status": "paid"}))

    outstanding = (order.get("totalOutstandingSet") or {}).get("shopMoney") or {}
    if outstanding.get("currencyCode") != "MXN":
        raise ApiError(422, "UNSUPPORTED_CURRENCY", "CoDi only accepts payments in MXN.")

    window = int(shop_record.get("paymentWindowMinutes") or DEFAULT_WINDOW_MINUTES)
    order_number = re.sub(r"\D", "", str(order.get("name") or ""))[-7:] or "0"
    created = charges.create(
        merchant,
        {
            "method": charges.METHOD_QR,
            "amount": outstanding.get("amount"),
            "currency": "MXN",
            "concept": f"Pedido {order_number}",
            "numRef": order_number,
            "orderId": order_id,
            "expiration": window * 60,
        },
        idempotency_key,
        extra={
            "channel": "shopify",
            "shopDomain": shop,
            "shopifyOrderId": order_id,
            "shopifyConfirmationHash": confirmation_hash,
        },
    )
    log.info("shopify charge ready", shop=shop, orderId=order_id, chargeId=created["chargeId"])
    charge = store.get_charge(merchant["merchantId"], created["chargeId"])
    return _charge_response(event, charge)


def _charge_response(event: dict, charge: dict) -> dict:
    public = charges.public(charge)
    order_charges = charges.shopify_order_charges(charge["merchantId"], charge["shopifyOrderId"])
    if any(item.get("shopifyCancelled") for item in order_charges):
        public["status"] = "cancelled"
    elif any(item.get("status") == "paid" for item in order_charges):
        # Paid through the pey payment page: the QR itself stays unpaid.
        public["status"] = "paid"
    public.pop("orderId", None)
    if public["status"] == "pending":
        # Checkout UI extensions only load images from URLs (no data URIs), so the PNG is served by /shopify/qr.
        # The same signed token opens the pey payment page, for buyers who cannot scan their own screen.
        order_number = charge["shopifyOrderId"].rsplit("/", 1)[1]
        ttl = max(60, int(charge.get("expiresAt", 0)) - int(time.time()) + QR_URL_GRACE_SECONDS)
        token = shopify.sign(f"{charge['merchantId']}~{order_number}", ttl)
        public["qrImageUrl"] = _url(event, f"/shopify/qr/{token}")
        public["payUrl"] = _url(event, f"/shopify/pay/{token}")
    return _cors(apigw.response(200, public))


def qr_image(event: dict) -> dict:
    """GET /shopify/qr/{token}: the PNG of a pending order QR, behind a signed link that expires with the charge."""
    value = shopify.unsign(apigw.path_parameter(event, "token")) or ""
    merchant_id, _, order_number = value.partition("~")
    record = store.get_idempotency(merchant_id, f"shopify:gid://shopify/Order/{order_number}") if order_number else None
    if not record or not record.get("qrImage"):
        raise ApiError(404, "NOT_FOUND", "QR not found.")
    return {
        "statusCode": 200,
        "headers": {"Content-Type": "image/png", "Cache-Control": "private, max-age=3600", **CORS_HEADERS},
        "body": record["qrImage"],
        "isBase64Encoded": True,
    }


def pay_page(event: dict) -> dict:
    """GET /shopify/pay/{token}: open the pey payment page of a pending order, creating it the first time.

    The Thank you page links here (in a new tab) so a buyer on their phone can pay without scanning their own screen.
    The page has the same amount and deadline as the QR; whichever is paid first marks the order as paid. pey sends
    the buyer back here with ?done=1, and this page tells them to go back to their order, which updates by itself.
    (Shopify does not let the app read the order status page URL without access to protected customer data.)
    """
    token = apigw.path_parameter(event, "token")
    value = shopify.unsign(token) or ""
    merchant_id, _, order_number = value.partition("~")
    order_id = f"gid://shopify/Order/{order_number}"
    record = store.get_idempotency(merchant_id, f"shopify:{order_id}") if order_number else None
    qr_charge = store.get_charge(merchant_id, record["chargeId"]) if record and record.get("chargeId") else None
    merchant = store.get_merchant(merchant_id) if qr_charge else None
    shop_record = store.get_shop(qr_charge["shopDomain"]) if qr_charge else None
    if not merchant or not shop_record:
        return _page(404, "Pedido no encontrado", "<p>Este enlace de pago no es válido.</p>")

    link_key = f"shopify:{order_id}{charges.SHOPIFY_LINK_KEY_SUFFIX}"
    link_record = store.get_idempotency(merchant_id, link_key)
    link_id = (link_record or {}).get("chargeId")
    link = store.get_charge(merchant_id, link_id) if link_id else None
    order_charges = [qr_charge, link] if link else [qr_charge]
    if apigw.query_parameter(event, "done") or any(item.get("status") == "paid" for item in order_charges):
        return _pay_done_page(any(item.get("status") == "paid" for item in order_charges))
    if link and link.get("status") == "pending" and link.get("paymentUrl"):
        return _redirect(link["paymentUrl"], status=303)

    try:
        order = shopify.get_order(shop_record, order_id)
    except shopify.ShopifyError as error:
        log.warning("could not read shopify order", shop=qr_charge["shopDomain"], orderId=order_id, error=error.message)
        return _pay_error_page(503)
    return_url = _url(event, f"/shopify/pay/{token}?done=1")
    seconds_left = int(qr_charge.get("expiresAt", 0)) - int(time.time())
    if (not order or order.get("cancelledAt") or order.get("displayFinancialStatus") == "PAID"
            or qr_charge.get("status") != "pending" or seconds_left <= 0
            or any(item.get("shopifyCancelled") for item in order_charges)):
        # Nothing left to pay: the order page shows whether it was paid or cancelled.
        return _pay_done_page(order is not None and order.get("displayFinancialStatus") == "PAID")

    try:
        created = charges.create(
            merchant,
            {
                "method": charges.METHOD_LINK,
                "amount": qr_charge["amountCents"] / 100,
                "currency": "MXN",
                "concept": qr_charge.get("concept", ""),
                "numRef": qr_charge.get("numRef", "0"),
                "orderId": order_id,
                # pey payment pages do not expire; Cobro Ya closes this one with the QR (6 minutes at least).
                "expiration": seconds_left,
                "successUrl": return_url,
                "backUrl": return_url,
            },
            link_key,
            extra={key: qr_charge[key] for key in ("channel", "shopDomain", "shopifyOrderId", "shopifyConfirmationHash")
                   if key in qr_charge},
        )
    except ApiError as error:
        log.warning("could not open the pey payment page", merchantId=merchant_id, orderId=order_id, code=error.code)
        return _pay_error_page(error.status if error.status in {409, 503} else 502)
    log.info("shopify payment page ready", merchantId=merchant_id, orderId=order_id, chargeId=created["chargeId"])
    return _redirect(created["paymentUrl"], status=303)


def _pay_done_page(paid: bool) -> dict:
    if paid:
        return _page(200, "Pago recibido", "<p>Gracias. Regresa a la pestaña de tu pedido: ya aparece como pagado.</p>")
    return _page(200, "Regresa a tu pedido",
                 "<p>Regresa a la pestaña de tu pedido. Se actualiza sola en cuanto recibimos tu pago.</p>")


def _pay_error_page(status: int) -> dict:
    return _page(status, "No pudimos abrir la página de pago",
                 "<p>Intenta de nuevo en unos segundos, o regresa a tu pedido y paga con el código QR.</p>")


def _cors(response: dict) -> dict:
    response["headers"].update(CORS_HEADERS)
    return response


# --- Webhooks -----------------------------------------------------------------------------------------------------


def webhooks(event: dict) -> dict:
    """POST /shopify/webhooks: app/uninstalled and the mandatory privacy (compliance) topics."""
    body = apigw.raw_body(event)
    if not shopify.verify_webhook(body, apigw.header(event, "x-shopify-hmac-sha256")):
        raise ApiError(401, "INVALID_SIGNATURE", "Invalid signature.")

    topic = apigw.header(event, "x-shopify-topic")
    shop = apigw.header(event, "x-shopify-shop-domain")
    if not shopify.valid_shop(shop):
        raise ApiError(400, "INVALID_PARAMETER", "Invalid shop.")

    if topic == "app/uninstalled":
        store.forget_shop_tokens(shop)
    elif topic == "shop/redact":
        store.delete_shop(shop)
    # customers/data_request and customers/redact: Cobro Ya stores no customer data (only order ids and amounts).

    log.info("shopify webhook processed", shop=shop, topic=topic)
    return apigw.response(200, {"received": True})


# --- Helpers ------------------------------------------------------------------------------------------------------


def _session_shop(event: dict) -> str:
    shop = shopify.unsign(_cookies(event).get(SESSION_COOKIE, "")) or ""
    return shop if shopify.valid_shop(shop) else ""


def _expired_session_page() -> dict:
    return _page(401, "Sesión expirada", "<p>Abre Cobro Ya otra vez desde el panel de administración de Shopify.</p>")


def _session_cookie(shop: str) -> str:
    return _cookie(SESSION_COOKIE, shopify.sign(shop, SESSION_TTL_SECONDS), SESSION_TTL_SECONDS)


def _cookie(name: str, value: str, max_age: int) -> str:
    return f"{name}={value}; Max-Age={max_age}; Path=/shopify; Secure; HttpOnly; SameSite=Lax"


def _cookies(event: dict) -> dict:
    cookies = {}
    for entry in event.get("cookies") or []:
        name, _, value = entry.partition("=")
        cookies[name.strip()] = value.strip()
    return cookies


def _form(event: dict) -> dict:
    parsed = urllib.parse.parse_qs(apigw.raw_body(event).decode("utf-8", "replace"), keep_blank_values=True)
    return {key: values[0] for key, values in parsed.items()}


def _url(event: dict, path: str) -> str:
    return f"{apigw.base_url(event, config.public_api_url())}{path}"


def _redirect(location: str, cookies: list[str] | None = None, status: int = 302) -> dict:
    response = {"statusCode": status, "headers": {"Location": location, "Cache-Control": "no-store"}, "body": ""}
    if cookies:
        response["cookies"] = cookies
    return response


def _page(status: int, title: str, body: str) -> dict:
    document = f"""<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{html.escape(title)}</title>
<style>
  body {{ font-family: -apple-system, system-ui, sans-serif; max-width: 640px; margin: 2rem auto; padding: 0 1rem;
         color: #1a1a1a; line-height: 1.5; }}
  h1 {{ font-size: 1.4rem; }} h2 {{ font-size: 1.05rem; margin-top: 1.6rem; }}
  label {{ display: block; margin: .6rem 0; font-weight: 600; }}
  input {{ display: block; width: 100%; box-sizing: border-box; padding: .5rem; margin-top: .25rem; font: inherit; }}
  button {{ margin-top: 1rem; padding: .6rem 1.2rem; font: inherit; background: #1a1a1a; color: #fff; border: 0;
            border-radius: 6px; cursor: pointer; }}
  code.url {{ display: block; padding: .5rem; background: #f3f3f3; border-radius: 4px; word-break: break-all; }}
  .steps {{ list-style: none; padding: 0; }} .steps .done {{ color: #137333; }} .steps .todo {{ color: #555; }}
  .notice {{ background: #e6f4ea; padding: .6rem; border-radius: 4px; }}
  .error {{ background: #fce8e6; padding: .6rem; border-radius: 4px; }}
  .shop {{ color: #777; font-size: .85rem; margin-top: 2rem; }}
</style></head>
<body><h1>{html.escape(title)}</h1>{body}</body></html>"""
    return {
        "statusCode": status,
        "headers": {
            "Content-Type": "text/html; charset=utf-8",
            "Cache-Control": "no-store",
            "Content-Security-Policy": PAGE_CSP,
            "X-Content-Type-Options": "nosniff",
            "Referrer-Policy": "no-referrer",
        },
        "body": document,
    }


ROUTES = {
    "GET /shopify/install": install,
    "GET /shopify/callback": callback,
    "GET /shopify/setup": setup_page,
    "POST /shopify/setup": save_setup,
    "OPTIONS /shopify/charge": charge_preflight,
    "GET /shopify/charge": order_charge,
    "GET /shopify/qr/{token}": qr_image,
    "GET /shopify/pay/{token}": pay_page,
    "POST /shopify/webhooks": webhooks,
}

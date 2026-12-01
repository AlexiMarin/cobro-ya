import base64
import hashlib
import hmac
import time

from cobro_ya import signing
from standardwebhooks.webhooks import Webhook

SECRET = "whsec_" + base64.b64encode(b"0123456789abcdef0123456789abcdef").decode()


def official_headers(body: bytes, message_id="msg_1", timestamp=None):
    from datetime import UTC, datetime

    moment = datetime.fromtimestamp(timestamp or int(time.time()), tz=UTC)
    signature = Webhook(SECRET).sign(message_id, moment, body.decode())
    return {"webhook-id": message_id, "webhook-timestamp": str(int(moment.timestamp())), "webhook-signature": signature}


def test_accepts_signature_from_official_library():
    body = b'{"type":"codi.qr.payment_received","amount":150}'
    assert signing.verify_standard_webhook(SECRET, official_headers(body), body)


def test_rejects_tampered_body():
    body = b'{"amount":150}'
    assert not signing.verify_standard_webhook(SECRET, official_headers(body), b'{"amount":1500}')


def test_rejects_old_timestamp():
    body = b"{}"
    old = int(time.time()) - 3600
    assert not signing.verify_standard_webhook(SECRET, official_headers(body, timestamp=old), body)


def test_rejects_wrong_secret():
    body = b"{}"
    other = "whsec_" + base64.b64encode(b"x" * 32).decode()
    assert not signing.verify_standard_webhook(other, official_headers(body), body)


def test_accepts_any_of_several_signatures():
    body = b"{}"
    headers = official_headers(body)
    headers["webhook-signature"] = "v1,AAAA " + headers["webhook-signature"]
    assert signing.verify_standard_webhook(SECRET, headers, body)


def test_notification_signature_matches_plugin_format():
    body = b'{"chargeId":"ch_1"}'
    expected = "v1=" + hmac.new(b"secret", b"1700000000." + body, hashlib.sha256).hexdigest()
    assert signing.sign_notification("secret", 1700000000, body) == expected

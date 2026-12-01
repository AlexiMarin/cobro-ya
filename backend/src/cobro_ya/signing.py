"""Webhook signatures: Standard Webhooks for requests from pey, and HMAC-SHA256 for notifications to stores."""

import base64
import hashlib
import hmac
import time

TOLERANCE_SECONDS = 300


def verify_standard_webhook(secret: str, headers: dict, body: bytes, now: int | None = None) -> bool:
    """Verify a Standard Webhooks signature (https://www.standardwebhooks.com/) over the raw body."""
    message_id = headers.get("webhook-id", "")
    timestamp = headers.get("webhook-timestamp", "")
    signatures = headers.get("webhook-signature", "")

    if not message_id or not timestamp.isdigit() or not signatures:
        return False

    current = int(time.time()) if now is None else now
    if abs(current - int(timestamp)) > TOLERANCE_SECONDS:
        return False

    key = secret.removeprefix("whsec_")
    try:
        key_bytes = base64.b64decode(key, validate=True)
    except ValueError:
        return False

    signed_content = f"{message_id}.{timestamp}.".encode() + body
    expected = base64.b64encode(hmac.new(key_bytes, signed_content, hashlib.sha256).digest()).decode()

    for candidate in signatures.split(" "):
        version, _, signature = candidate.partition(",")
        if version == "v1" and hmac.compare_digest(signature, expected):
            return True
    return False


def sign_notification(secret: str, timestamp: int, body: bytes) -> str:
    """Sign a notification to a store: "v1=" + hex HMAC-SHA256 of "{timestamp}.{body}"."""
    digest = hmac.new(secret.encode("utf-8"), f"{timestamp}.".encode() + body, hashlib.sha256).hexdigest()
    return f"v1={digest}"

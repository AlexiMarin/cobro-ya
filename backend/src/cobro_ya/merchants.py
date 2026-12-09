"""Merchants: pey API key validation and registration, shared by every sales channel (WordPress, Shopify)."""

import time

from cobro_ya import crypto, ids, log, store
from cobro_ya.errors import ApiError
from cobro_ya.pey import PeyClient, PeyError


def validate_api_key(api_key: str) -> None:
    """Check with pey that an API key works, or raise a 400/502 error."""
    if not api_key:
        raise ApiError(400, "INVALID_API_KEY", "Enter your pey API key.")
    try:
        PeyClient(api_key).list_transactions()
    except PeyError as error:
        if error.status in {401, 403}:
            raise ApiError(400, "INVALID_API_KEY", "pey did not accept this API key.") from error
        raise ApiError(502, "PEY_UNAVAILABLE", "Could not validate the API key with pey. Retry in a moment.") from error


def register(api_key: str, site_url: str, notify_url: str = "", channel: str = "wordpress") -> dict:
    """Validate a pey API key and store a new merchant. Return its id and the one-time credentials."""
    validate_api_key(api_key)

    merchant_id = ids.new_id("m")
    site_token = ids.new_site_token()
    notify_secret = ids.new_secret()

    profile = {
        "merchantId": merchant_id,
        "channel": channel,
        "apiKey": crypto.encrypt(api_key, merchant_id, "apiKey"),
        "notifySecret": crypto.encrypt(notify_secret, merchant_id, "notifySecret"),
        "tokenHash": ids.hash_token(site_token),
        "siteUrl": site_url,
        "webhookConfigured": False,
        "createdAt": int(time.time()),
    }
    if notify_url:
        profile["notifyUrl"] = notify_url

    store.create_merchant(profile, ids.hash_token(site_token))
    log.info("merchant registered", merchantId=merchant_id, siteUrl=site_url, channel=channel)
    return {"merchantId": merchant_id, "siteToken": site_token, "notifySecret": notify_secret}


def api_key_fields(merchant_id: str, api_key: str) -> tuple[dict, tuple[str, ...]]:
    """Validate a new pey API key and return the profile changes: the old webhook secret stops being valid."""
    validate_api_key(api_key)
    return (
        {"apiKey": crypto.encrypt(api_key, merchant_id, "apiKey"), "webhookConfigured": False},
        ("webhookSecret",),
    )


def webhook_secret_fields(merchant_id: str, secret: str) -> dict:
    """Validate a pey webhook secret (whsec_...) and return the profile changes."""
    if not secret.startswith("whsec_"):
        raise ApiError(400, "INVALID_PARAMETER", "webhookSecret must start with whsec_.")
    return {"webhookSecret": crypto.encrypt(secret, merchant_id, "webhookSecret"), "webhookConfigured": True}

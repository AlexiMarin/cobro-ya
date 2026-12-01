"""Authentication of stores with their site token."""

import time

from cobro_ya import apigw, ids, store
from cobro_ya.errors import ApiError

CACHE_SECONDS = 300
_merchant_ids: dict[str, tuple[str, float]] = {}


def authenticate(event: dict) -> dict:
    """Return the merchant of the Bearer site token, or raise a 401 error."""
    authorization = apigw.header(event, "authorization")
    if not authorization.startswith("Bearer "):
        raise ApiError(401, "UNAUTHORIZED", "Missing site token.")

    token_hash = ids.hash_token(authorization.removeprefix("Bearer ").strip())
    now = time.monotonic()
    cached = _merchant_ids.get(token_hash)

    if cached and cached[1] > now:
        merchant_id = cached[0]
    else:
        merchant_id = store.merchant_id_for_token(token_hash)
        if merchant_id:
            _merchant_ids[token_hash] = (merchant_id, now + CACHE_SECONDS)

    merchant = store.get_merchant(merchant_id) if merchant_id else None
    if not merchant:
        raise ApiError(401, "UNAUTHORIZED", "Invalid site token.")
    return merchant


def clear_cache() -> None:
    """Forget cached tokens (used by tests)."""
    _merchant_ids.clear()

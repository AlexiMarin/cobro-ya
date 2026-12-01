"""Encryption of merchant secrets with a single KMS key, bound to each merchant through the encryption context."""

import base64
import hashlib
import time

from cobro_ya import aws, config

CACHE_SECONDS = 300
_plaintexts: dict[str, tuple[str, float]] = {}


def _context(merchant_id: str, field: str) -> dict:
    return {"merchantId": merchant_id, "field": field}


def encrypt(plaintext: str, merchant_id: str, field: str) -> str:
    """Encrypt a secret of a merchant and return the ciphertext as base64."""
    result = aws.kms().encrypt(
        KeyId=config.kms_key_id(),
        Plaintext=plaintext.encode("utf-8"),
        EncryptionContext=_context(merchant_id, field),
    )
    return base64.b64encode(result["CiphertextBlob"]).decode("ascii")


def decrypt(ciphertext: str, merchant_id: str, field: str) -> str:
    """Decrypt a secret of a merchant. Plaintexts are kept in memory for a few minutes to save KMS calls."""
    cache_key = hashlib.sha256(f"{merchant_id}:{field}:{ciphertext}".encode()).hexdigest()
    cached = _plaintexts.get(cache_key)
    now = time.monotonic()
    if cached and cached[1] > now:
        return cached[0]

    result = aws.kms().decrypt(
        CiphertextBlob=base64.b64decode(ciphertext),
        EncryptionContext=_context(merchant_id, field),
    )
    plaintext = result["Plaintext"].decode("utf-8")
    _plaintexts[cache_key] = (plaintext, now + CACHE_SECONDS)
    return plaintext


def clear_cache() -> None:
    """Forget every cached plaintext (used by tests)."""
    _plaintexts.clear()

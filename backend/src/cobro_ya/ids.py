"""Identifiers and credentials."""

import hashlib
import os
import secrets
import time

CROCKFORD = "0123456789ABCDEFGHJKMNPQRSTVWXYZ"


def ulid() -> str:
    """Return a ULID: 48 bits of milliseconds and 80 random bits, Crockford base32, sortable by time."""
    value = (int(time.time() * 1000) << 80) | int.from_bytes(os.urandom(10), "big")
    return "".join(CROCKFORD[(value >> shift) & 31] for shift in range(125, -1, -5))


def new_id(prefix: str) -> str:
    """Return a prefixed identifier such as m_01J... or ch_01J..."""
    return f"{prefix}_{ulid()}"


def new_site_token() -> str:
    """Return a new store credential."""
    return "cy_" + secrets.token_urlsafe(32)


def new_secret() -> str:
    """Return a new shared secret for signing notifications to the store."""
    return secrets.token_urlsafe(32)


def hash_token(token: str) -> str:
    """Return the SHA-256 of a credential; only the hash is stored."""
    return hashlib.sha256(token.encode("utf-8")).hexdigest()

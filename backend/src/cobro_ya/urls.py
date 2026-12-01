"""Validation of URLs supplied by stores, so the backend only calls public endpoints."""

import ipaddress
import socket
from urllib.parse import urlsplit

from cobro_ya import config
from cobro_ya.errors import ApiError


def validate_store_url(url: str, field: str) -> str:
    """Return the URL if it is an absolute HTTPS (or allowed HTTP) URL of a public host, else raise a 400 error."""
    parts = urlsplit(url or "")
    allowed_schemes = {"https", "http"} if config.allow_http_notify() else {"https"}

    if parts.scheme not in allowed_schemes or not parts.hostname:
        raise ApiError(400, "INVALID_PARAMETER", f"{field} must be an absolute HTTPS URL.")

    if not config.allow_private_notify() and not _is_public_host(parts.hostname):
        raise ApiError(400, "INVALID_PARAMETER", f"{field} must point to a public host.")

    return url


def _is_public_host(hostname: str) -> bool:
    try:
        addresses = {info[4][0] for info in socket.getaddrinfo(hostname, None)}
    except (socket.gaierror, UnicodeError):
        return False
    return bool(addresses) and all(ipaddress.ip_address(address).is_global for address in addresses)

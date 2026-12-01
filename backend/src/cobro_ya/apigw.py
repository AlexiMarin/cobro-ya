"""Helpers for API Gateway HTTP API (payload format 2.0) events and responses."""

import base64
import json

from cobro_ya.errors import ApiError


def header(event: dict, name: str) -> str:
    """Return a request header (case-insensitive), or an empty string."""
    headers = event.get("headers") or {}
    return str(headers.get(name.lower(), headers.get(name, "")))


def raw_body(event: dict) -> bytes:
    """Return the raw request body, decoding base64 when API Gateway encoded it."""
    body = event.get("body") or ""
    if event.get("isBase64Encoded"):
        return base64.b64decode(body)
    return body.encode("utf-8")


def json_body(event: dict) -> dict:
    """Return the JSON body as a dict, or raise a 400 error."""
    data = raw_body(event)
    if not data:
        return {}
    try:
        parsed = json.loads(data)
    except (ValueError, UnicodeDecodeError) as exc:
        raise ApiError(400, "INVALID_JSON", "The request body is not valid JSON.") from exc
    if not isinstance(parsed, dict):
        raise ApiError(400, "INVALID_JSON", "The request body must be a JSON object.")
    return parsed


def path_parameter(event: dict, name: str) -> str:
    """Return a path parameter, or an empty string."""
    return str((event.get("pathParameters") or {}).get(name, ""))


def query_parameter(event: dict, name: str) -> str:
    """Return a query string parameter, or an empty string."""
    return str((event.get("queryStringParameters") or {}).get(name, ""))


def base_url(event: dict, configured: str = "") -> str:
    """Return the public base URL the caller used to reach this API."""
    if configured:
        return configured
    domain = (event.get("requestContext") or {}).get("domainName", "")
    return f"https://{domain}" if domain else ""


def response(status: int, body: dict | None = None) -> dict:
    """Build an HTTP API response with a JSON body."""
    return {
        "statusCode": status,
        "headers": {"Content-Type": "application/json", "Cache-Control": "no-store"},
        "body": json.dumps(body if body is not None else {}, default=str),
    }


def error_response(error: ApiError) -> dict:
    """Build the response of an ApiError."""
    return response(error.status, {"error": {"code": error.code, "message": error.message}})

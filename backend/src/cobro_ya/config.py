"""Runtime configuration, read from environment variables on every access so tests can change it."""

import os


def table_name() -> str:
    """Return the DynamoDB table name."""
    return os.environ.get("TABLE_NAME", "cobro-ya")


def kms_key_id() -> str:
    """Return the KMS key used to encrypt merchant secrets."""
    return os.environ.get("KMS_KEY_ID", "")


def notify_queue_url() -> str:
    """Return the SQS queue URL of store notifications."""
    return os.environ.get("NOTIFY_QUEUE_URL", "")


def pey_api_url() -> str:
    """Return the base URL of the pey API."""
    return os.environ.get("PEY_API_URL", "https://api.pey.mx").rstrip("/")


def public_api_url() -> str:
    """Return the public base URL of this API when it is fixed (custom domain), or an empty string."""
    return os.environ.get("PUBLIC_API_URL", "").rstrip("/")


def allow_http_notify() -> bool:
    """Tell whether stores may receive notifications over plain HTTP (development only)."""
    return os.environ.get("ALLOW_HTTP_NOTIFY", "false").lower() == "true"


def allow_private_notify() -> bool:
    """Tell whether notification URLs may point to private networks (tests only)."""
    return os.environ.get("ALLOW_PRIVATE_NOTIFY", "false").lower() == "true"


def shopify_api_key() -> str:
    """Return the client ID of the Shopify app, or an empty string when Shopify is not enabled."""
    return os.environ.get("SHOPIFY_API_KEY", "")


def shopify_api_secret() -> str:
    """Return the client secret of the Shopify app when given directly (tests and local runs only)."""
    return os.environ.get("SHOPIFY_API_SECRET", "")


def shopify_secret_parameter() -> str:
    """Return the SSM SecureString parameter that holds the client secret of the Shopify app."""
    return os.environ.get("SHOPIFY_SECRET_PARAMETER", "")


def shopify_api_version() -> str:
    """Return the Shopify API version; it must match api_version in shopify.extension.toml."""
    return os.environ.get("SHOPIFY_API_VERSION", "2026-10")


def shopify_scopes() -> str:
    """Return the access scopes requested when a shop installs the app."""
    return os.environ.get("SHOPIFY_SCOPES", "read_orders,write_orders")

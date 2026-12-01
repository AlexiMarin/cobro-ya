"""Errors that map to HTTP responses."""


class ApiError(Exception):
    """An error returned to the API caller as {"error": {"code", "message"}}."""

    def __init__(self, status: int, code: str, message: str):
        """Create an error with its HTTP status, machine-readable code and human-readable message."""
        super().__init__(message)
        self.status = status
        self.code = code
        self.message = message

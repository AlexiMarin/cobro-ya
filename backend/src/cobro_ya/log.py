"""Structured JSON logging to stdout, which Lambda sends to CloudWatch Logs."""

import json
import os
import sys
import time
import traceback

LEVELS = {"DEBUG": 10, "INFO": 20, "WARNING": 30, "ERROR": 40}


def _enabled(level: str) -> bool:
    return LEVELS[level] >= LEVELS.get(os.environ.get("LOG_LEVEL", "INFO").upper(), 20)


def _write(level: str, message: str, fields: dict) -> None:
    if not _enabled(level):
        return
    if fields.pop("exc_info", False):
        fields["exception"] = traceback.format_exc()
    record = {"level": level, "message": message, "time": round(time.time(), 3), **fields}
    sys.stdout.write(json.dumps(record, default=str) + "\n")


def debug(message: str, **fields) -> None:
    """Log a debug message."""
    _write("DEBUG", message, fields)


def info(message: str, **fields) -> None:
    """Log an informational message."""
    _write("INFO", message, fields)


def warning(message: str, **fields) -> None:
    """Log a warning."""
    _write("WARNING", message, fields)


def error(message: str, **fields) -> None:
    """Log an error."""
    _write("ERROR", message, fields)

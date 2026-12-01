"""Client for the pey API (https://docs.pey.mx), authenticated with the API key of each merchant."""

import json
import time
import urllib.error
import urllib.parse
import urllib.request
from collections.abc import Callable

from cobro_ya import config, log

TIMEOUT_SECONDS = 8
RETRY_DELAYS = (0.3, 0.9)
RETRYABLE_STATUSES = {429, 500, 502, 503, 504}

Sender = Callable[[str, str, dict, bytes | None, float], tuple[int, bytes]]


class PeyError(Exception):
    """An error answered by pey, or a failure to reach it (status 0)."""

    def __init__(self, status: int, code: str, message: str):
        """Create an error with the HTTP status, pey error type and message."""
        super().__init__(message)
        self.status = status
        self.code = code
        self.message = message


def send_http(method: str, url: str, headers: dict, body: bytes | None, timeout: float) -> tuple[int, bytes]:
    """Send an HTTP request and return the status and body, also for 4xx and 5xx answers."""
    request = urllib.request.Request(url, data=body, method=method, headers=headers)
    try:
        with urllib.request.urlopen(request, timeout=timeout) as answer:
            return answer.status, answer.read()
    except urllib.error.HTTPError as answer:
        return answer.code, answer.read()


sender: Sender = send_http


class PeyClient:
    """Calls pey on behalf of one merchant."""

    def __init__(self, api_key: str):
        """Create a client for the given live API key."""
        self.api_key = api_key

    def create_qr(self, amount: float, concept: str, expiration: int, num_ref: str, metadata: dict,
                  bank_account_id: str = "") -> dict:
        """Create a CoDi QR with its PNG image. Returns id (Banxico IDC), qrString and qrImage."""
        body = {
            "amount": amount,
            "concept": concept,
            "expiration": expiration,
            "numRef": num_ref,
            "generateImage": True,
            "metadata": metadata,
        }
        if bank_account_id:
            body["bankAccountId"] = bank_account_id
        return self._request("POST", "/codi/qr", body)

    def create_push(self, amount: float, phone_number: str, concept: str, expiration: int, num_ref: str,
                    metadata: dict, bank_account_id: str = "") -> dict:
        """Send a CoDi payment request to the payer's phone. Returns transactionId and codiId."""
        body = {
            "amount": amount,
            "phoneNumber": phone_number,
            "concept": concept,
            "expiration": expiration,
            "numRef": num_ref,
            "metadata": metadata,
        }
        if bank_account_id:
            body["bankAccountId"] = bank_account_id
        return self._request("POST", "/codi/pn", body)

    def create_payment_link(self, amount: float, success_url: str, back_url: str, client_reference_id: str,
                            metadata: dict) -> dict:
        """Create a pey payment page (CoDi and cards). Returns id and url."""
        body = {
            "amount": amount,
            "successUrl": success_url,
            "backUrl": back_url,
            "clientReferenceId": client_reference_id,
            "metadata": metadata,
        }
        return self._request("POST", "/payment-link/create", body)

    def get_transaction(self, transaction_id: str) -> dict:
        """Return one transaction."""
        return self._request("GET", "/transaction/" + urllib.parse.quote(transaction_id, safe=""))

    def list_qr_transactions(self, qr_id: str) -> list[dict]:
        """Return every transaction of a CoDi QR, following pagination."""
        items: list[dict] = []
        next_token = ""
        path = "/transaction/codi/qr/" + urllib.parse.quote(qr_id, safe="")
        while True:
            page = self._request("GET", path, query={"nextToken": next_token} if next_token else None)
            items.extend(page.get("items") or [])
            next_token = page.get("nextToken") or ""
            if not next_token:
                return items

    def get_payment_link(self, payment_link_id: str) -> dict:
        """Return a payment link with its settled transactions."""
        return self._request("GET", "/payment-link/" + urllib.parse.quote(payment_link_id, safe=""))

    def list_transactions(self, next_token: str = "") -> dict:
        """Return one page of the transactions of this API key: items and nextToken."""
        return self._request("GET", "/transaction/api-key", query={"nextToken": next_token} if next_token else None)

    def _request(self, method: str, path: str, body: dict | None = None, query: dict | None = None) -> dict:
        url = config.pey_api_url() + path
        if query:
            url += "?" + urllib.parse.urlencode(query)
        headers = {"Authorization": f"Bearer {self.api_key}", "Accept": "application/json"}
        payload = None
        if body is not None:
            headers["Content-Type"] = "application/json"
            payload = json.dumps(body).encode("utf-8")

        attempts = len(RETRY_DELAYS) + 1
        for attempt in range(attempts):
            try:
                status, data = sender(method, url, headers, payload, TIMEOUT_SECONDS)
            except (urllib.error.URLError, TimeoutError, OSError) as exc:
                if method == "GET" and attempt < attempts - 1:
                    time.sleep(RETRY_DELAYS[attempt])
                    continue
                raise PeyError(0, "UNREACHABLE", "Could not reach pey.") from exc

            if 200 <= status < 300:
                return json.loads(data) if data else {}

            if self._should_retry(method, status) and attempt < attempts - 1:
                log.warning("pey retry", path=path, status=status, attempt=attempt + 1)
                time.sleep(RETRY_DELAYS[attempt])
                continue

            raise self._error(status, data)

        raise PeyError(0, "UNREACHABLE", "Could not reach pey.")

    @staticmethod
    def _should_retry(method: str, status: int) -> bool:
        if status == 429:
            return True
        return method == "GET" and status in RETRYABLE_STATUSES

    @staticmethod
    def _error(status: int, data: bytes) -> PeyError:
        try:
            error = (json.loads(data) or {}).get("error") or {}
        except (ValueError, AttributeError):
            error = {}
        code = str(error.get("type") or error.get("code") or f"HTTP_{status}")
        message = str(error.get("message") or f"pey answered with HTTP {status}.")
        return PeyError(status, code, message)

import base64
import json
import os
from urllib.parse import urlsplit

import boto3
import pytest
from moto import mock_aws

os.environ.setdefault("AWS_DEFAULT_REGION", "us-east-1")
os.environ.setdefault("AWS_ACCESS_KEY_ID", "testing")
os.environ.setdefault("AWS_SECRET_ACCESS_KEY", "testing")

from cobro_ya import auth, aws, crypto, pey

VALID_API_KEY = "sk_live_valid"
PNG_BASE64 = base64.b64encode(b"\x89PNG fake").decode()


class FakePey:
    """In-memory stand-in for the pey API, plugged into cobro_ya.pey.sender."""

    def __init__(self):
        self.calls = []
        self.qr_transactions = {}
        self.transactions = {}
        self.payment_links = {}
        self.fail_next = None
        self.counter = 0

    def __call__(self, method, url, headers, body, timeout):
        parts = urlsplit(url)
        path = parts.path
        payload = json.loads(body) if body else None
        self.calls.append((method, path, payload))

        if self.fail_next:
            status, error = self.fail_next
            self.fail_next = None
            return status, json.dumps({"error": error}).encode()

        if headers.get("Authorization") != f"Bearer {VALID_API_KEY}":
            return 401, json.dumps({"error": {"message": "Unauthorized", "type": "UNAUTHORIZED"}}).encode()

        self.counter += 1
        if method == "POST" and path == "/codi/qr":
            qr_id = f"qr{self.counter:08d}"
            return 201, json.dumps({"id": qr_id, "qrString": f'{{"IDC":"{qr_id}"}}', "qrImage": PNG_BASE64}).encode()
        if method == "POST" and path == "/codi/pn":
            return 201, json.dumps({"transactionId": f"01PN{self.counter:08d}", "codiId": "1" * 20}).encode()
        if method == "POST" and path == "/payment-link/create":
            link_id = f"01LINK{self.counter:08d}"
            return 201, json.dumps({"id": link_id, "url": f"https://app.pey.mx/payment-link/{link_id}"}).encode()
        if method == "GET" and path == "/transaction/api-key":
            return 200, json.dumps({"items": [], "nextToken": None}).encode()
        if method == "GET" and path.startswith("/transaction/codi/qr/"):
            qr_id = path.rsplit("/", 1)[1]
            return 200, json.dumps({"items": self.qr_transactions.get(qr_id, []), "nextToken": None}).encode()
        if method == "GET" and path.startswith("/transaction/"):
            transaction_id = path.rsplit("/", 1)[1]
            return 200, json.dumps(self.transactions.get(transaction_id, {"id": transaction_id, "status": "PENDING"})).encode()
        if method == "GET" and path.startswith("/payment-link/"):
            link_id = path.rsplit("/", 1)[1]
            return 200, json.dumps(self.payment_links.get(link_id, {"id": link_id, "status": "PENDING", "transactions": []})).encode()
        return 404, json.dumps({"error": {"message": "Not found", "type": "NOT_FOUND"}}).encode()


@pytest.fixture
def fake_pey(monkeypatch):
    fake = FakePey()
    monkeypatch.setattr(pey, "sender", fake)
    monkeypatch.setattr(pey, "RETRY_DELAYS", (0, 0))
    return fake


@pytest.fixture
def aws_env(monkeypatch):
    with mock_aws():
        aws.reset()
        crypto.clear_cache()
        auth.clear_cache()
        dynamodb = boto3.client("dynamodb")
        dynamodb.create_table(
            TableName="cobro-ya-test",
            BillingMode="PAY_PER_REQUEST",
            AttributeDefinitions=[
                {"AttributeName": "pk", "AttributeType": "S"},
                {"AttributeName": "sk", "AttributeType": "S"},
                {"AttributeName": "GSI1PK", "AttributeType": "S"},
                {"AttributeName": "GSI1SK", "AttributeType": "N"},
            ],
            KeySchema=[{"AttributeName": "pk", "KeyType": "HASH"}, {"AttributeName": "sk", "KeyType": "RANGE"}],
            GlobalSecondaryIndexes=[{
                "IndexName": "GSI1",
                "KeySchema": [{"AttributeName": "GSI1PK", "KeyType": "HASH"},
                              {"AttributeName": "GSI1SK", "KeyType": "RANGE"}],
                "Projection": {"ProjectionType": "KEYS_ONLY"},
            }],
        )
        key_id = boto3.client("kms").create_key()["KeyMetadata"]["KeyId"]
        queue_url = boto3.client("sqs").create_queue(QueueName="notify")["QueueUrl"]
        monkeypatch.setenv("TABLE_NAME", "cobro-ya-test")
        monkeypatch.setenv("KMS_KEY_ID", key_id)
        monkeypatch.setenv("NOTIFY_QUEUE_URL", queue_url)
        monkeypatch.setenv("ALLOW_PRIVATE_NOTIFY", "true")
        monkeypatch.setenv("LOG_LEVEL", "ERROR")
        yield {"queue_url": queue_url}
        aws.reset()


def api_event(route_key, body=None, token=None, path=None, headers=None, query=None):
    event_headers = {k.lower(): v for k, v in (headers or {}).items()}
    if token:
        event_headers["authorization"] = f"Bearer {token}"
    return {
        "routeKey": route_key,
        "headers": event_headers,
        "body": json.dumps(body) if body is not None else None,
        "isBase64Encoded": False,
        "pathParameters": path or {},
        "queryStringParameters": query or {},
        "requestContext": {"domainName": "api.example.com"},
    }


def queued_messages(queue_url):
    sqs = boto3.client("sqs")
    messages = sqs.receive_message(QueueUrl=queue_url, MaxNumberOfMessages=10).get("Messages", [])
    return [json.loads(message["Body"]) for message in messages]

"""Lazily created AWS clients, shared across invocations of the same Lambda container."""

import functools

import boto3

from cobro_ya import config


@functools.cache
def table():
    """Return the DynamoDB table resource."""
    return boto3.resource("dynamodb").Table(config.table_name())


@functools.cache
def dynamodb_client():
    """Return the low-level DynamoDB client, used for transactions."""
    return boto3.client("dynamodb")


@functools.cache
def kms():
    """Return the KMS client."""
    return boto3.client("kms")


@functools.cache
def sqs():
    """Return the SQS client."""
    return boto3.client("sqs")


@functools.cache
def ssm():
    """Return the SSM client, used to read the Shopify app secret."""
    return boto3.client("ssm")


def reset() -> None:
    """Forget every cached client (used by tests)."""
    for factory in (table, dynamodb_client, kms, sqs, ssm):
        factory.cache_clear()

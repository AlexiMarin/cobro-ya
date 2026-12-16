import json

import aws_cdk as cdk
import pytest
from aws_cdk.assertions import Match, Template

from infra.app import build

TEST_DOMAIN = "api.example.com"


def templates(stage="dev", **context):
    app = cdk.App(context={"stage": stage, **context})
    build(app)
    data = app.node.find_child(f"CobroYa-{stage}-Data")
    api = app.node.find_child(f"CobroYa-{stage}-Api")
    return Template.from_stack(data), Template.from_stack(api)


def test_table_is_on_demand_with_pitr_ttl_and_pending_index():
    data, _ = templates()
    data.has_resource_properties("AWS::DynamoDB::GlobalTable", {
        "BillingMode": "PAY_PER_REQUEST",
        "TimeToLiveSpecification": {"AttributeName": "ttl", "Enabled": True},
        "Replicas": [Match.object_like({"PointInTimeRecoverySpecification": {"PointInTimeRecoveryEnabled": True}})],
        "GlobalSecondaryIndexes": [Match.object_like({"IndexName": "GSI1", "Projection": {"ProjectionType": "KEYS_ONLY"}})],
    })


def test_single_kms_key_with_rotation():
    data, _ = templates()
    data.resource_count_is("AWS::KMS::Key", 1)
    data.has_resource_properties("AWS::KMS::Key", {"EnableKeyRotation": True})


def test_production_data_is_retained():
    data, _ = templates("prod")
    data.has_resource("AWS::DynamoDB::GlobalTable", {"DeletionPolicy": "Retain"})
    data.has_resource("AWS::KMS::Key", {"DeletionPolicy": "Retain"})


def test_functions_are_python_arm64_without_vpc():
    _, api = templates()
    functions = api.find_resources("AWS::Lambda::Function")
    assert len(functions) == 4
    for resource in functions.values():
        properties = resource["Properties"]
        assert properties["Runtime"] == "python3.12"
        assert properties["Architectures"] == ["arm64"]
        assert properties["MemorySize"] == 256
        assert "VpcConfig" not in properties


def test_http_api_routes_and_throttling():
    _, api = templates()
    api.resource_count_is("AWS::ApiGatewayV2::Api", 1)
    routes = {resource["Properties"]["RouteKey"] for resource in api.find_resources("AWS::ApiGatewayV2::Route").values()}
    assert routes == {
        "POST /v1/merchants", "GET /v1/merchants/me", "PUT /v1/merchants/me", "POST /v1/charges",
        "GET /v1/charges/{chargeId}", "GET /v1/charges/{chargeId}/refund-info",
        "GET /v1/transactions", "POST /v1/webhooks/{merchantId}",
    }
    api.has_resource_properties("AWS::ApiGatewayV2::Stage", {
        "StageName": "$default",
        "DefaultRouteSettings": {"ThrottlingRateLimit": 50, "ThrottlingBurstLimit": 100},
        "RouteSettings": {"POST /v1/merchants": {"ThrottlingRateLimit": 2, "ThrottlingBurstLimit": 5}},
    })


def test_notify_queue_has_dead_letter_queue_and_partial_batch_failures():
    _, api = templates()
    api.has_resource_properties("AWS::SQS::Queue", {"RedrivePolicy": {"maxReceiveCount": 10}})
    api.has_resource_properties("AWS::Lambda::EventSourceMapping", {"FunctionResponseTypes": ["ReportBatchItemFailures"]})


def test_reconcile_runs_every_five_minutes():
    _, api = templates()
    api.has_resource_properties("AWS::Scheduler::Schedule", {"ScheduleExpression": "rate(5 minutes)"})


def test_logs_kept_one_month():
    _, api = templates()
    for resource in api.find_resources("AWS::Logs::LogGroup").values():
        assert resource["Properties"]["RetentionInDays"] == 30


def test_http_notify_allowed_only_in_dev():
    _, dev = templates("dev")
    _, prod = templates("prod")
    dev.has_resource_properties("AWS::Lambda::Function", {
        "Environment": {"Variables": Match.object_like({"ALLOW_HTTP_NOTIFY": "true"})}})
    prod.has_resource_properties("AWS::Lambda::Function", {
        "Environment": {"Variables": Match.object_like({"ALLOW_HTTP_NOTIFY": "false"})}})


def function_environments(api):
    return [resource["Properties"]["Environment"]["Variables"]
            for resource in api.find_resources("AWS::Lambda::Function").values()]


def test_without_domain_there_is_no_zone_certificate_or_custom_domain():
    data, api = templates()
    data.resource_count_is("AWS::Route53::HostedZone", 0)
    api.resource_count_is("AWS::CertificateManager::Certificate", 0)
    api.resource_count_is("AWS::ApiGatewayV2::DomainName", 0)
    api.resource_count_is("AWS::ApiGatewayV2::ApiMapping", 0)
    assert all(variables["PUBLIC_API_URL"] == "" for variables in function_environments(api))
    assert "HostedZoneNameServers" not in data.find_outputs("*")
    api_id = next(iter(api.find_resources("AWS::ApiGatewayV2::Api")))
    assert api.find_outputs("ApiUrl")["ApiUrl"]["Value"] == {"Fn::GetAtt": [api_id, "ApiEndpoint"]}


def test_with_domain_creates_zone_certificate_custom_domain_and_alias():
    data, api = templates(apiDomain=TEST_DOMAIN)
    data.has_resource_properties("AWS::Route53::HostedZone", {"Name": f"{TEST_DOMAIN}."})
    assert "HostedZoneNameServers" in data.find_outputs("*")

    api.has_resource_properties("AWS::CertificateManager::Certificate", {
        "DomainName": TEST_DOMAIN,
        "ValidationMethod": "DNS",
        "DomainValidationOptions": [Match.object_like({"DomainName": TEST_DOMAIN, "HostedZoneId": Match.any_value()})],
    })
    api.has_resource_properties("AWS::ApiGatewayV2::DomainName", {
        "DomainName": TEST_DOMAIN,
        "DomainNameConfigurations": [Match.object_like({"EndpointType": "REGIONAL"})],
    })

    api_id = next(iter(api.find_resources("AWS::ApiGatewayV2::Api")))
    stage_id = next(iter(api.find_resources("AWS::ApiGatewayV2::Stage")))
    api.has_resource("AWS::ApiGatewayV2::ApiMapping", {
        "Properties": Match.object_like({"ApiId": {"Ref": api_id}, "Stage": "$default"}),
        "DependsOn": Match.array_with([stage_id]),
    })

    for record_type in ("A", "AAAA"):
        api.has_resource_properties("AWS::Route53::RecordSet", {
            "Name": f"{TEST_DOMAIN}.",
            "Type": record_type,
            "AliasTarget": Match.object_like({"DNSName": Match.any_value()}),
        })

    assert all(variables["PUBLIC_API_URL"] == f"https://{TEST_DOMAIN}" for variables in function_environments(api))
    assert api.find_outputs("ApiUrl")["ApiUrl"]["Value"] == f"https://{TEST_DOMAIN}"


def test_zone_step_creates_only_the_zone():
    data, api = templates(apiDomain=TEST_DOMAIN, apiDomainStep="zone")
    data.resource_count_is("AWS::Route53::HostedZone", 1)
    assert "HostedZoneNameServers" in data.find_outputs("*")
    api.resource_count_is("AWS::CertificateManager::Certificate", 0)
    api.resource_count_is("AWS::ApiGatewayV2::DomainName", 0)
    api.resource_count_is("AWS::Route53::RecordSet", 0)
    assert all(variables["PUBLIC_API_URL"] == "" for variables in function_environments(api))


def test_production_zone_is_retained():
    data, _ = templates("prod", apiDomain=TEST_DOMAIN)
    data.has_resource("AWS::Route53::HostedZone", {"DeletionPolicy": "Retain"})


def test_invalid_domain_settings_are_rejected():
    with pytest.raises(ValueError):
        templates(apiDomain=TEST_DOMAIN, apiDomainStep="all")
    with pytest.raises(ValueError):
        templates(apiDomain="https://api.example.com/")


def test_without_shopify_there_is_no_shopify_function_or_routes():
    _, api = templates()
    routes = {resource["Properties"]["RouteKey"] for resource in api.find_resources("AWS::ApiGatewayV2::Route").values()}
    assert not any("/shopify/" in route for route in routes)
    assert all("SHOPIFY_API_KEY" not in variables for variables in function_environments(api))


def test_shopify_adds_function_routes_and_secret_access():
    _, api = templates(shopifyApiKey="client-123")
    functions = api.find_resources("AWS::Lambda::Function")
    assert len(functions) == 5
    handlers = {resource["Properties"]["Handler"] for resource in functions.values()}
    assert "cobro_ya.handlers.shopify.handler" in handlers

    routes = {resource["Properties"]["RouteKey"] for resource in api.find_resources("AWS::ApiGatewayV2::Route").values()}
    assert {"GET /shopify/install", "GET /shopify/callback", "GET /shopify/setup", "POST /shopify/setup",
            "OPTIONS /shopify/charge", "GET /shopify/charge", "GET /shopify/qr/{token}",
            "GET /shopify/pay/{token}",
            "POST /shopify/webhooks"} <= routes

    api.has_resource_properties("AWS::Lambda::Function", {
        "Handler": "cobro_ya.handlers.shopify.handler",
        "Environment": {"Variables": Match.object_like({
            "SHOPIFY_API_KEY": "client-123",
            "SHOPIFY_SECRET_PARAMETER": "/cobro-ya/dev/shopify-api-secret",
            "SHOPIFY_API_VERSION": "2026-10",
        })},
    })
    policies = json.dumps(api.find_resources("AWS::IAM::Policy"))
    assert policies.count("ssm:GetParameter") == 2
    assert "parameter/cobro-ya/dev/shopify-api-secret" in policies
    assert {"ShopifyAppUrl", "ShopifyRedirectUrl", "ShopifySecretParameter"} <= set(api.find_outputs("*"))

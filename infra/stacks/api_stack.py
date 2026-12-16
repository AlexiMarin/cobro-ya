"""HTTP API, Lambda functions, notification queue, reconcile schedule and alarms (plus the optional Shopify app)."""

from pathlib import Path

import aws_cdk as cdk
from aws_cdk import aws_apigatewayv2 as apigw
from aws_cdk import aws_apigatewayv2_integrations as integrations
from aws_cdk import aws_certificatemanager as acm
from aws_cdk import aws_cloudwatch as cloudwatch
from aws_cdk import aws_cloudwatch_actions as cloudwatch_actions
from aws_cdk import aws_dynamodb as dynamodb
from aws_cdk import aws_iam as iam
from aws_cdk import aws_kms as kms
from aws_cdk import aws_lambda as lambda_
from aws_cdk import aws_lambda_event_sources as event_sources
from aws_cdk import aws_logs as logs
from aws_cdk import aws_route53 as route53
from aws_cdk import aws_route53_targets as route53_targets
from aws_cdk import aws_scheduler as scheduler
from aws_cdk import aws_scheduler_targets as scheduler_targets
from aws_cdk import aws_sns as sns
from aws_cdk import aws_sns_subscriptions as subscriptions
from aws_cdk import aws_sqs as sqs
from constructs import Construct

BACKEND_SOURCE = str(Path(__file__).resolve().parents[2] / "backend" / "src")
PLUGIN_ROUTES = (
    (apigw.HttpMethod.POST, "/v1/merchants"),
    (apigw.HttpMethod.GET, "/v1/merchants/me"),
    (apigw.HttpMethod.PUT, "/v1/merchants/me"),
    (apigw.HttpMethod.POST, "/v1/charges"),
    (apigw.HttpMethod.GET, "/v1/charges/{chargeId}"),
    (apigw.HttpMethod.GET, "/v1/charges/{chargeId}/refund-info"),
    (apigw.HttpMethod.GET, "/v1/transactions"),
)
SHOPIFY_ROUTES = (
    (apigw.HttpMethod.GET, "/shopify/install"),
    (apigw.HttpMethod.GET, "/shopify/callback"),
    (apigw.HttpMethod.GET, "/shopify/setup"),
    (apigw.HttpMethod.POST, "/shopify/setup"),
    (apigw.HttpMethod.OPTIONS, "/shopify/charge"),
    (apigw.HttpMethod.GET, "/shopify/charge"),
    (apigw.HttpMethod.GET, "/shopify/qr/{token}"),
    (apigw.HttpMethod.GET, "/shopify/pay/{token}"),
    (apigw.HttpMethod.POST, "/shopify/webhooks"),
)
SHOPIFY_API_VERSION = "2026-10"


class ApiStack(cdk.Stack):
    """Stateless resources: everything here can be destroyed and recreated without losing data."""

    def __init__(
        self,
        scope: Construct,
        construct_id: str,
        *,
        stage: str,
        table: dynamodb.ITableV2,
        key: kms.IKey,
        alarm_email: str = "",
        api_domain: str = "",
        hosted_zone: route53.IHostedZone | None = None,
        shopify_api_key: str = "",
        **kwargs,
    ):
        """Create the four functions (api, webhook, notify, reconcile) and wire them to their triggers.

        With shopify_api_key (the client ID of the Shopify app) a fifth function serves the /shopify routes. Its client
        secret is read at runtime from the SSM SecureString parameter /cobro-ya/{stage}/shopify-api-secret.
        """
        super().__init__(scope, construct_id, **kwargs)
        self.stage = stage

        dead_letters = sqs.Queue(
            self,
            "NotifyDeadLetters",
            retention_period=cdk.Duration.days(14),
            encryption=sqs.QueueEncryption.SQS_MANAGED,
            enforce_ssl=True,
        )
        notify_queue = sqs.Queue(
            self,
            "NotifyQueue",
            visibility_timeout=cdk.Duration.seconds(90),
            retention_period=cdk.Duration.days(4),
            encryption=sqs.QueueEncryption.SQS_MANAGED,
            enforce_ssl=True,
            dead_letter_queue=sqs.DeadLetterQueue(queue=dead_letters, max_receive_count=10),
        )

        environment = {
            "TABLE_NAME": table.table_name,
            "KMS_KEY_ID": key.key_arn,
            "NOTIFY_QUEUE_URL": notify_queue.queue_url,
            "PEY_API_URL": "https://api.pey.mx",
            "PUBLIC_API_URL": f"https://{api_domain}" if api_domain else "",
            "ALLOW_HTTP_NOTIFY": "true" if stage == "dev" else "false",
            "LOG_LEVEL": "INFO",
        }
        shopify_secret_parameter = f"/cobro-ya/{stage}/shopify-api-secret"
        if shopify_api_key:
            environment.update({
                "SHOPIFY_API_KEY": shopify_api_key,
                "SHOPIFY_SECRET_PARAMETER": shopify_secret_parameter,
                "SHOPIFY_API_VERSION": SHOPIFY_API_VERSION,
            })

        api_function = self._function("Api", "api", environment, timeout=15)
        webhook_function = self._function("Webhook", "webhook", environment, timeout=10)
        notify_function = self._function("Notify", "notify", environment, timeout=15)
        reconcile_function = self._function("Reconcile", "reconcile", environment, timeout=120)

        for function in (api_function, webhook_function, notify_function, reconcile_function):
            table.grant_read_write_data(function)
        key.grant_encrypt_decrypt(api_function)
        for function in (webhook_function, notify_function, reconcile_function):
            key.grant_decrypt(function)
        notify_queue.grant_send_messages(webhook_function)
        notify_queue.grant_send_messages(reconcile_function)
        functions = {"Api": api_function, "Webhook": webhook_function, "Notify": notify_function,
                     "Reconcile": reconcile_function}

        shopify_function = None
        if shopify_api_key:
            shopify_function = self._function("Shopify", "shopify", environment, timeout=15)
            functions["Shopify"] = shopify_function
            table.grant_read_write_data(shopify_function)
            # Notify refreshes the expiring Shopify tokens, so it encrypts the new ones.
            key.grant_encrypt_decrypt(shopify_function)
            key.grant_encrypt_decrypt(notify_function)
            notify_queue.grant_send_messages(shopify_function)
            secret_arn = self.format_arn(service="ssm", resource="parameter",
                                         resource_name=shopify_secret_parameter.lstrip("/"))
            for function in (shopify_function, notify_function):
                function.add_to_role_policy(iam.PolicyStatement(actions=["ssm:GetParameter"], resources=[secret_arn]))

        notify_function.add_event_source(
            event_sources.SqsEventSource(
                notify_queue,
                batch_size=10,
                report_batch_item_failures=True,
                max_concurrency=5,
            )
        )

        scheduler.Schedule(
            self,
            "ReconcileSchedule",
            schedule=scheduler.ScheduleExpression.rate(cdk.Duration.minutes(5)),
            target=scheduler_targets.LambdaInvoke(reconcile_function),
            description="Checks pending CoDi charges whose pey webhook never arrived.",
        )

        http_api = apigw.HttpApi(
            self,
            "HttpApi",
            api_name=f"cobro-ya-{stage}",
            description="Cobro Ya backend for the WordPress plugin and pey webhooks.",
            create_default_stage=False,
        )
        default_stage = http_api.add_stage(
            "DefaultStage",
            stage_name="$default",
            auto_deploy=True,
            throttle=apigw.ThrottleSettings(rate_limit=50, burst_limit=100),
        )

        api_integration = integrations.HttpLambdaIntegration("ApiIntegration", api_function)
        routes: dict[str, apigw.HttpRoute] = {}
        for method, path in PLUGIN_ROUTES:
            for route in http_api.add_routes(path=path, methods=[method], integration=api_integration):
                routes[f"{method.value} {path}"] = route
        http_api.add_routes(
            path="/v1/webhooks/{merchantId}",
            methods=[apigw.HttpMethod.POST],
            integration=integrations.HttpLambdaIntegration("WebhookIntegration", webhook_function),
        )
        if shopify_function is not None:
            shopify_integration = integrations.HttpLambdaIntegration("ShopifyIntegration", shopify_function)
            for method, path in SHOPIFY_ROUTES:
                http_api.add_routes(path=path, methods=[method], integration=shopify_integration)

        # Route settings name the route by key, so the stage must be created after that route.
        stage_resource = default_stage.node.default_child
        stage_resource.route_settings = {
            "POST /v1/merchants": {"ThrottlingRateLimit": 2, "ThrottlingBurstLimit": 5},
        }
        stage_resource.node.add_dependency(routes["POST /v1/merchants"])

        self._alarms(alarm_email, http_api, dead_letters, functions)

        api_url = http_api.api_endpoint
        if api_domain:
            if hosted_zone is None:
                raise ValueError("api_domain requires the hosted zone of the data stack")
            api_url = self._custom_domain(api_domain, hosted_zone, http_api, default_stage)

        cdk.CfnOutput(self, "ApiUrl", value=api_url, description="Backend URL for the plugin.")
        cdk.CfnOutput(self, "NotifyDeadLetterQueue", value=dead_letters.queue_url)
        if shopify_function is not None:
            cdk.CfnOutput(self, "ShopifyAppUrl", value=f"{api_url}/shopify/install",
                          description="application_url of shopify/shopify.app.toml.")
            cdk.CfnOutput(self, "ShopifyRedirectUrl", value=f"{api_url}/shopify/callback",
                          description="auth.redirect_urls of shopify/shopify.app.toml.")
            cdk.CfnOutput(self, "ShopifySecretParameter", value=shopify_secret_parameter,
                          description="Store the client secret of the Shopify app here (make shopify-secret).")

    def _custom_domain(self, api_domain: str, hosted_zone: route53.IHostedZone, http_api: apigw.HttpApi,
                       stage: apigw.IHttpStage) -> str:
        certificate = acm.Certificate(
            self,
            "ApiCertificate",
            domain_name=api_domain,
            validation=acm.CertificateValidation.from_dns(hosted_zone),
        )
        domain = apigw.DomainName(self, "ApiDomain", domain_name=api_domain, certificate=certificate)
        apigw.ApiMapping(self, "ApiDomainMapping", api=http_api, domain_name=domain, stage=stage)

        target = route53.RecordTarget.from_alias(
            route53_targets.ApiGatewayv2DomainProperties(domain.regional_domain_name, domain.regional_hosted_zone_id)
        )
        route53.ARecord(self, "ApiAliasIpv4", zone=hosted_zone, target=target)
        route53.AaaaRecord(self, "ApiAliasIpv6", zone=hosted_zone, target=target)
        return f"https://{api_domain}"

    def _function(self, construct_id: str, module: str, environment: dict, timeout: int) -> lambda_.Function:
        log_group = logs.LogGroup(
            self,
            f"{construct_id}Logs",
            retention=logs.RetentionDays.ONE_MONTH,
            removal_policy=cdk.RemovalPolicy.DESTROY,
        )
        return lambda_.Function(
            self,
            f"{construct_id}Function",
            runtime=lambda_.Runtime.PYTHON_3_12,
            architecture=self._architecture(),
            handler=f"cobro_ya.handlers.{module}.handler",
            code=lambda_.Code.from_asset(BACKEND_SOURCE, exclude=["**/__pycache__/**", "**/*.pyc"]),
            memory_size=256,
            timeout=cdk.Duration.seconds(timeout),
            environment=environment,
            log_group=log_group,
            tracing=lambda_.Tracing.ACTIVE,
            description=f"Cobro Ya {self.stage}: {module}",
        )

    def _architecture(self) -> lambda_.Architecture:
        if self.node.try_get_context("lambdaArchitecture") == "x86_64":
            return lambda_.Architecture.X86_64
        return lambda_.Architecture.ARM_64

    def _alarms(self, alarm_email: str, http_api: apigw.HttpApi, dead_letters: sqs.Queue,
                functions: dict[str, lambda_.Function]) -> None:
        alarms = [
            cloudwatch.Alarm(
                self,
                "NotificationsDeadLettered",
                alarm_description="A payment notification could not be delivered to a store after every retry.",
                metric=dead_letters.metric_approximate_number_of_messages_visible(period=cdk.Duration.minutes(5)),
                threshold=1,
                evaluation_periods=1,
                comparison_operator=cloudwatch.ComparisonOperator.GREATER_THAN_OR_EQUAL_TO_THRESHOLD,
                treat_missing_data=cloudwatch.TreatMissingData.NOT_BREACHING,
            ),
            cloudwatch.Alarm(
                self,
                "ApiServerErrors",
                alarm_description="The HTTP API answered 5xx.",
                metric=http_api.metric_server_error(period=cdk.Duration.minutes(5)),
                threshold=5,
                evaluation_periods=1,
                comparison_operator=cloudwatch.ComparisonOperator.GREATER_THAN_OR_EQUAL_TO_THRESHOLD,
                treat_missing_data=cloudwatch.TreatMissingData.NOT_BREACHING,
            ),
        ]
        for name, function in functions.items():
            alarms.append(
                cloudwatch.Alarm(
                    self,
                    f"{name}Errors",
                    alarm_description=f"The {name} function failed.",
                    metric=function.metric_errors(period=cdk.Duration.minutes(5)),
                    threshold=1,
                    evaluation_periods=1,
                    comparison_operator=cloudwatch.ComparisonOperator.GREATER_THAN_OR_EQUAL_TO_THRESHOLD,
                    treat_missing_data=cloudwatch.TreatMissingData.NOT_BREACHING,
                )
            )

        if alarm_email:
            topic = sns.Topic(self, "AlarmTopic", display_name="Cobro Ya alarms")
            topic.add_subscription(subscriptions.EmailSubscription(alarm_email))
            for alarm in alarms:
                alarm.add_alarm_action(cloudwatch_actions.SnsAction(topic))

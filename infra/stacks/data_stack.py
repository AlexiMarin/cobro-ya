"""DynamoDB table, KMS key and the optional DNS zone of the API domain."""

import aws_cdk as cdk
from aws_cdk import aws_dynamodb as dynamodb
from aws_cdk import aws_kms as kms
from aws_cdk import aws_route53 as route53
from constructs import Construct


class DataStack(cdk.Stack):
    """Stateful resources. In production they survive a stack deletion."""

    def __init__(self, scope: Construct, construct_id: str, *, stage: str, api_domain: str = "", **kwargs):
        """Create the single table, the key that encrypts merchant secrets and, with a domain, its public zone.

        The zone lives here because recreating it would change its name servers and break the delegation.
        """
        super().__init__(scope, construct_id, **kwargs)
        removal = cdk.RemovalPolicy.RETAIN if stage == "prod" else cdk.RemovalPolicy.DESTROY

        self.key = kms.Key(
            self,
            "SecretsKey",
            alias=f"alias/cobro-ya-{stage}",
            description="Encrypts the pey API keys and webhook secrets of Cobro Ya merchants.",
            enable_key_rotation=True,
            removal_policy=removal,
        )

        self.table = dynamodb.TableV2(
            self,
            "Table",
            table_name=f"cobro-ya-{stage}",
            partition_key=dynamodb.Attribute(name="pk", type=dynamodb.AttributeType.STRING),
            sort_key=dynamodb.Attribute(name="sk", type=dynamodb.AttributeType.STRING),
            billing=dynamodb.Billing.on_demand(),
            point_in_time_recovery_specification=dynamodb.PointInTimeRecoverySpecification(
                point_in_time_recovery_enabled=True
            ),
            time_to_live_attribute="ttl",
            deletion_protection=stage == "prod",
            removal_policy=removal,
            global_secondary_indexes=[
                dynamodb.GlobalSecondaryIndexPropsV2(
                    index_name="GSI1",
                    partition_key=dynamodb.Attribute(name="GSI1PK", type=dynamodb.AttributeType.STRING),
                    sort_key=dynamodb.Attribute(name="GSI1SK", type=dynamodb.AttributeType.NUMBER),
                    projection_type=dynamodb.ProjectionType.KEYS_ONLY,
                )
            ],
        )

        self.hosted_zone: route53.PublicHostedZone | None = None
        if api_domain:
            self.hosted_zone = route53.PublicHostedZone(
                self,
                "ApiHostedZone",
                zone_name=api_domain,
                comment=f"Cobro Ya {stage} API domain, delegated from the parent domain with NS records.",
            )
            self.hosted_zone.apply_removal_policy(removal)
            cdk.CfnOutput(
                self,
                "HostedZoneNameServers",
                value=cdk.Fn.join(" ", self.hosted_zone.hosted_zone_name_servers or []),
                description=f"Create these NS records for {api_domain} at the parent domain DNS provider.",
            )

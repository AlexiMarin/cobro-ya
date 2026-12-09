"""CDK app: one data stack (table, key and optional DNS zone, retained in production) and one API stack per stage."""

import os
import re

import aws_cdk as cdk

from infra.stacks.api_stack import ApiStack
from infra.stacks.data_stack import DataStack


def build(app: cdk.App) -> None:
    """Add the stacks of the stage given by the "stage" context value (dev or prod)."""
    stage = app.node.try_get_context("stage") or "dev"
    if stage not in {"dev", "prod"}:
        raise ValueError("stage must be dev or prod")

    api_domain, api_domain_step = domain_settings(app)
    region = app.node.try_get_context("region") or os.getenv("CDK_DEFAULT_REGION")
    environment = cdk.Environment(account=os.getenv("CDK_DEFAULT_ACCOUNT"), region=region)
    prefix = f"CobroYa-{stage}"

    data = DataStack(app, f"{prefix}-Data", stage=stage, api_domain=api_domain, env=environment)
    ApiStack(
        app,
        f"{prefix}-Api",
        stage=stage,
        table=data.table,
        key=data.key,
        api_domain=api_domain if api_domain_step == "full" else "",
        hosted_zone=data.hosted_zone,
        alarm_email=app.node.try_get_context("alarmEmail") or "",
        shopify_api_key=str(app.node.try_get_context("shopifyApiKey") or "").strip(),
        env=environment,
    )
    cdk.Tags.of(app).add("project", "cobro-ya")
    cdk.Tags.of(app).add("stage", stage)


def domain_settings(app: cdk.App) -> tuple[str, str]:
    """Read the optional custom domain (apiDomain) and the setup step (apiDomainStep: zone or full)."""
    api_domain = str(app.node.try_get_context("apiDomain") or "").strip().lower().rstrip(".")
    api_domain_step = str(app.node.try_get_context("apiDomainStep") or "full").strip().lower()

    if api_domain_step not in {"zone", "full"}:
        raise ValueError("apiDomainStep must be zone or full")
    if api_domain and not re.fullmatch(r"(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}", api_domain):
        raise ValueError(f"apiDomain is not a valid domain name: {api_domain}")
    return api_domain, api_domain_step


if __name__ == "__main__":
    cdk_app = cdk.App()
    build(cdk_app)
    cdk_app.synth()

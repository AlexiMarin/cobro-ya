-include config.local.mk

STAGE ?= dev
PROFILE ?=
API_DOMAIN ?=
API_DOMAIN_STEP ?= full
ALARM_EMAIL ?=
SHOPIFY_API_KEY ?=
API_URL ?=
# Region of the backend (cdk.json): the Shopify secret must live where its Lambda runs.
REGION ?= $(shell sed -n 's/.*"region": *"\([^"]*\)".*/\1/p' cdk.json)
CDK = npx --yes aws-cdk@2
CDK_ARGS = -c stage=$(STAGE) \
	$(if $(PROFILE),--profile $(PROFILE),) \
	$(if $(API_DOMAIN),-c apiDomain=$(API_DOMAIN) -c apiDomainStep=$(API_DOMAIN_STEP),) \
	$(if $(ALARM_EMAIL),-c alarmEmail=$(ALARM_EMAIL),) \
	$(if $(SHOPIFY_API_KEY),-c shopifyApiKey=$(SHOPIFY_API_KEY),)
SHOPIFY_EXTENSION = shopify/extensions/cobro-ya-qr

.PHONY: install test lint synth diff deploy plugin-zip demo help-domain shopify-secret shopify-config shopify-deploy

install:
	uv sync
	composer install

test:
	uv run pytest -q

lint:
	uv run ruff check backend infra
	vendor/bin/phpcs

synth:
	$(CDK) synth --quiet $(CDK_ARGS)

diff:
	$(CDK) diff $(CDK_ARGS)

deploy:
	$(CDK) deploy --all --require-approval never $(CDK_ARGS)

plugin-zip:
	mkdir -p dist
	rm -f dist/cobro-ya.zip
	cd plugin && zip -qr ../dist/cobro-ya.zip cobro-ya -x '*.DS_Store'

demo:
	demo/setup.sh

help-domain:
	@echo "Custom API domain (optional), first deploy:"
	@echo "  1. cp config.local.mk.example config.local.mk and set API_DOMAIN (this file is not committed)."
	@echo "  2. make deploy API_DOMAIN_STEP=zone"
	@echo "     Creates only the Route 53 zone. Copy the HostedZoneNameServers output."
	@echo "  3. At the parent domain DNS (e.g. Cloudflare) create one NS record per name server"
	@echo "     for the subdomain, DNS only (no proxy). Check: dig NS <API_DOMAIN> +short"
	@echo "  4. make deploy   (API_DOMAIN_STEP=full: certificate, custom domain and alias records)"
	@echo "  5. In the plugin, Advanced settings > Backend: change it to https://<API_DOMAIN>,"
	@echo "     then update the webhook URL in portal.pey.mx."
	@echo "Later deploys always use API_DOMAIN_STEP=full (zone would remove the custom domain)."

shopify-secret:
	@test -n "$(SHOPIFY_API_KEY)" || (echo "Set SHOPIFY_API_KEY (client ID of the Shopify app) in config.local.mk"; exit 1)
	@read -s -p "Client secret of the Shopify app: " secret && echo && \
	aws ssm put-parameter --type SecureString --overwrite --region $(REGION) $(if $(PROFILE),--profile $(PROFILE),) \
		--name /cobro-ya/$(STAGE)/shopify-api-secret --value "$$secret" > /dev/null && \
	echo "Saved in SSM ($(REGION)): /cobro-ya/$(STAGE)/shopify-api-secret"

shopify-config:
	@test -n "$(SHOPIFY_API_KEY)" -a -n "$(API_URL)" || \
		(echo "Set SHOPIFY_API_KEY and API_URL (ApiUrl output of make deploy) in config.local.mk"; exit 1)
	sed -e 's|{{SHOPIFY_API_KEY}}|$(SHOPIFY_API_KEY)|g' -e 's|{{API_URL}}|$(API_URL)|g' \
		shopify/shopify.app.toml.template > shopify/shopify.app.toml
	sed -e 's|{{API_URL}}|$(API_URL)|g' $(SHOPIFY_EXTENSION)/src/config.js.template > $(SHOPIFY_EXTENSION)/src/config.js

shopify-deploy: shopify-config
	cd shopify && npm install && npx shopify app deploy

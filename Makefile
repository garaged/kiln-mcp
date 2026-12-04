.DEFAULT_GOAL := help

COMPOSE_PROJECT ?= kiln-mcp-test
COMPOSE_FILE ?= testing/compose.yaml
COMPOSE = docker compose --project-name $(COMPOSE_PROJECT) --file $(COMPOSE_FILE)
COMPOSE_BROWSER = $(COMPOSE) --file testing/compose.browser.yaml
RELEASE_CONTAINER_IMAGE ?= kiln-mcp-release:local
RELEASE_CONTAINER_DOCKERFILE ?= testing/Dockerfile.release
RELEASE_COMPOSER_IMAGE ?= composer:2.8

.PHONY: help install test lint analyse specs architecture check ci manual-m0 release release-check release-container-build release-container release-container-check container-preflight container-build container-up container-manual-up container-test container-logs container-down

help:
	@printf '%s\n' "Targets: install test lint analyse specs architecture check ci manual-m0 release release-check release-container-build release-container release-container-check container-preflight container-build container-up container-manual-up container-test container-logs container-down"

install:
	composer install --no-interaction --prefer-dist

test:
	composer test

lint:
	composer lint

analyse:
	composer analyse

specs:
	composer spec-check

architecture:
	composer architecture-check

check: specs architecture lint analyse test release-check

ci: check

release:
	sh ./scripts/build-release.sh

release-check:
	@release_tmp=$$(mktemp -d); \
	trap 'rm -rf "$$release_tmp"' EXIT HUP INT TERM; \
	KILN_RELEASE_DIR="$$release_tmp" sh ./scripts/build-release.sh; \
	sh ./scripts/check-release-archive.sh "$$release_tmp/"*.zip

release-container-build:
	docker build --pull \
		--build-arg COMPOSER_IMAGE=$(RELEASE_COMPOSER_IMAGE) \
		--file $(RELEASE_CONTAINER_DOCKERFILE) \
		--tag $(RELEASE_CONTAINER_IMAGE) \
		.

release-container: release-container-build
	docker run --rm \
		--user "$$(id -u):$$(id -g)" \
		--volume "$(CURDIR):/workspace" \
		--workdir /workspace \
		--env COMPOSER_HOME=/tmp/composer \
		--env COMPOSER_CACHE_DIR=/tmp/composer-cache \
		$(RELEASE_CONTAINER_IMAGE) \
		sh ./scripts/build-release.sh

release-container-check: release-container-build
	@release_tmp=$$(mktemp -d "$$(pwd)/.release-check.XXXXXX"); \
	trap 'rm -rf "$$release_tmp"' EXIT HUP INT TERM; \
	release_path="/workspace/$${release_tmp##*/}"; \
	docker run --rm \
		--user "$$(id -u):$$(id -g)" \
		--volume "$(CURDIR):/workspace" \
		--workdir /workspace \
		--env COMPOSER_HOME=/tmp/composer \
		--env COMPOSER_CACHE_DIR=/tmp/composer-cache \
		--env KILN_RELEASE_DIR="$$release_path" \
		$(RELEASE_CONTAINER_IMAGE) \
		sh -ec 'sh ./scripts/build-release.sh && sh ./scripts/check-release-archive.sh "$$KILN_RELEASE_DIR/"*.zip'

manual-m0:
	@printf '%s\n' "Follow docs/manual-testing.md#milestone-0."

container-preflight:
	sh ./scripts/container-preflight.sh

container-build: container-preflight
	$(COMPOSE) build --pull

container-up: container-preflight
	@if ! $(COMPOSE_BROWSER) up --build --wait wordpress; then \
		$(COMPOSE_BROWSER) logs --no-color || true; \
		exit 1; \
	fi

container-manual-up: container-down container-up
	@printf '%s\n' "Disposable browser site: http://127.0.0.1:${KILN_MCP_TEST_PORT:-8080}"

container-test: container-preflight
	@if ! $(COMPOSE) up --build --wait wordpress; then \
		$(COMPOSE) logs --no-color || true; \
		exit 1; \
	fi
	$(COMPOSE) build test-runner
	$(COMPOSE) exec -T --user www-data wordpress sh -ec 'test -d /var/www/html/wp-content/uploads && touch /var/www/html/wp-content/uploads/.kiln-upload-probe && rm /var/www/html/wp-content/uploads/.kiln-upload-probe'
	$(COMPOSE) run --rm --no-deps test-runner
	$(COMPOSE) exec -T wordpress sh /opt/kiln/scripts/hardened-profile-setup.sh
	$(COMPOSE) restart wordpress
	$(COMPOSE) exec -T wordpress sh -ec 'attempt=0; until curl -fsS http://127.0.0.1/wp-login.php -o /dev/null; do attempt=$((attempt + 1)); [ "$attempt" -lt 20 ] || exit 1; sleep 1; done'
	$(COMPOSE) exec -T --user www-data wordpress sh -ec 'test -r /var/www/html/wp-config.php; test ! -w /var/www/html/wp-config.php; test ! -w /var/www/html; test ! -w /var/www/html/wp-content; test -w /var/www/html/wp-content/uploads; test -z "$$(find /var/www/html/wp-admin /var/www/html/wp-includes /var/www/html/wp-content/plugins /var/www/html/wp-content/themes /var/www/html/wp-content/mu-plugins -writable -print -quit)"'
	$(COMPOSE) run --rm --no-deps --entrypoint /bin/sh test-runner /opt/kiln/scripts/hardened-profile-smoke.sh

container-logs:
	$(COMPOSE) logs --no-color || true

container-down:
	$(COMPOSE) down --volumes --remove-orphans || true

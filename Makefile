# Makefile
# Использование:
#   make up ENV=dev
#   make down ENV=staging
#   make build ENV=prod
#   make up-all / make down-all
#   make ps ENV=dev
#   make logs ENV=dev SERVICE=app
#   make migrate ENV=dev
#   make migrate-status-all
#   make health ENV=prod
#   make dump ENV=prod
#   make restore ENV=dev FILE=backup.sql
#   make optimize ENV=prod
#   make queue-restart ENV=prod
#   make tinker ENV=dev
#   make shell ENV=dev SERVICE=app
#   make validate
#   make validate-ci
#   make validate-makefile
#   make git-pr STALE_BRANCH=fix/xxx
#   make git-pr-checks STALE_BRANCH=fix/xxx
#   make git-pr-merge STALE_BRANCH=fix/xxx
#   make git-sync STALE_BRANCH=fix/xxx
#   make git-sync-env ENV_BRANCH=staging
#   make wait-workflow WORKFLOW=ci.yml BRANCH=main COMMIT_SHA=<sha>
#   make git-sync-all-envs
#   make release STALE_BRANCH=fix/xxx
#   make git-clean-merged

# dev/staging: docker compose build (локальная сборка), код монтируется через bind mount
# prod: docker compose pull (образ из GHCR), код в образе, .env из Secrets

SHELL := /bin/bash

ENV ?= dev
SERVICE ?=
APP_SERVICE ?= app
DB_CONTAINER ?= mysql-dev

ifeq ($(ENV),prod)
COMPOSE_FILE := docker-compose.prod.yml
else ifeq ($(ENV),staging)
COMPOSE_FILE := docker-compose.staging.yml
else
COMPOSE_FILE := docker-compose.yml
endif

ENV_FILE := .env.compose.$(ENV)
BACKUP_DIR ?= ./backups
DUMP_FILE ?= $(BACKUP_DIR)/$(ENV)_$(shell date +%Y%m%d_%H%M%S).sql

HOST_DEV = blog-dev.sulfurfun.ru
HOST_STAGING = blog-staging.sulfurfun.ru
HOST_PROD = blog.sulfurfun.ru

# ---------- git ----------
MAIN_BRANCH ?= main
STALE_BRANCH ?=
ENV_BRANCH ?=
CI_WORKFLOW ?= ci.yml
DEPLOY_WORKFLOW ?= deploy.yml
WAIT_ATTEMPTS ?= 60
WAIT_INTERVAL ?= 5
PR_CHECK_ATTEMPTS ?= 30
PR_CHECK_INTERVAL ?= 5

# Проверка, что файл окружения существует
define check_env
	@test -f "$(ENV_FILE)" || (echo "❌ $(ENV_FILE) not found. Use ENV=dev|staging|prod"; exit 1)
endef

# Compose reads dotenv without executing it as shell code.
COMPOSE_ARGS = --env-file "$(ENV_FILE)" --env-file .env -f "$(COMPOSE_FILE)"

# Pass database credentials over stdin, outside shell arguments and logs.
define db_credentials
docker compose $(COMPOSE_ARGS) exec -T "$(APP_SERVICE)" sh -ec 'printf "%s\n" "$$DB_PASSWORD" "$$DB_USERNAME" "$$DB_DATABASE"'
endef

# Защита от случайного down на prod
define confirm_prod
	@if [ "$(ENV)" = "prod" ]; then \
		read -p "⚠️  Really run '$(1)' on PROD? [y/N] " ans; \
		[ "$$ans" = "y" ] || (echo "aborted"; exit 1); \
	fi
endef

# Защита: не даём checkout/pull, если есть незакоммиченные изменения
define check_clean
	@if [ -n "$$(git status --porcelain)" ]; then \
		echo "❌ working tree not clean. commit/stash first:"; \
		git status --short; \
		exit 1; \
	fi
endef

# Требуем явно задать STALE_BRANCH, и запрещаем main/master/develop
define require_stale_branch
	@test -n "$(STALE_BRANCH)" || (echo "❌ STALE_BRANCH is required. Usage: make <target> STALE_BRANCH=fix|feat/xxx"; exit 1)
	@case "$(STALE_BRANCH)" in \
		$(MAIN_BRANCH)|master|develop|staging|production) \
			echo "❌ cannot use protected branch as STALE_BRANCH: $(STALE_BRANCH)"; exit 1 ;; \
	esac
endef

# Разрешаем синхронизацию только в staging и production
define require_env_branch
	@test -n "$(ENV_BRANCH)" || (echo "❌ ENV_BRANCH is required (staging|production). Usage: make git-sync-env ENV_BRANCH=staging"; exit 1)
	@case "$(ENV_BRANCH)" in \
		$(MAIN_BRANCH)) echo "❌ cannot sync $(MAIN_BRANCH) into itself"; exit 1 ;; \
		staging|production) ;; \
		*) echo "❌ unsupported ENV_BRANCH: $(ENV_BRANCH). Allowed: staging|production"; exit 1 ;; \
	esac
endef

.PHONY: help up down build restart ps logs pull config up-all down-all build-all \
        migrate migrate-status migrate-status-all seed tinker shell health \
        optimize queue-restart dump restore rollout php-cs-fixer \
        validate validate-ci validate-makefile \
        git-pr git-pr-checks git-pr-merge git-sync git-sync-env git-sync-all-envs \
        wait-workflow release git-checkout-main git-pull git-clean-branch git-prune git-status \
        git-clean-merged

help:
	@echo "Usage: make <target> ENV=dev|staging|prod [ARGS=\"...\"] [SERVICE=...] [FILE=...] [STALE_BRANCH=...] [ENV_BRANCH=...]"
	@echo ""
	@echo "Lifecycle:"
	@echo "  up            docker compose up -d"
	@echo "  down          docker compose down (prod — с подтверждением)"
	@echo "  restart       down + up"
	@echo "  build         docker compose build"
	@echo "  pull          docker compose pull"
	@echo "  ps            docker compose ps"
	@echo "  logs          docker compose logs -f SERVICE (default: all)"
	@echo "  config        validate rendered compose"
	@echo ""
	@echo "Laravel / artisan:"
	@echo "  migrate           php artisan migrate --force"
	@echo "  migrate-status    php artisan migrate:status"
	@echo "  seed              php artisan db:seed --force"
	@echo "  tinker            php artisan tinker"
	@echo "  shell             sh inside SERVICE (default: app)"
	@echo "  optimize          optimize:clear + optimize"
	@echo "  queue-restart     php artisan queue:restart"
	@echo ""
	@echo "Code quality:"
	@echo "  php-cs-fixer      vendor/bin/php-cs-fixer fix ARGS"
	@echo "                    e.g. make php-cs-fixer ENV=dev ARGS=\"--dry-run --diff\""
	@echo ""
	@echo "Validation:"
	@echo "  validate          make -n + actionlint для всех GitHub Actions workflows"
	@echo "  validate-makefile make -n help/up/git-pr (syntax check)"
	@echo "  validate-ci       actionlint .github/workflows/ci.yml"
	@echo ""
	@echo "Health:"
	@echo "  health            curl https://<env-domain>/up"
	@echo ""
	@echo "DB backups:"
	@echo "  dump              mysqldump --single-transaction → ./backups/<env>_<ts>.sql"
	@echo "  restore           mysql < FILE (FILE=path.sql)"
	@echo ""
	@echo "Zero-downtime (optional):"
	@echo "  rollout           docker rollout (если установлен docker-rollout)"
	@echo ""
	@echo "Git (PR workflow):"
	@echo "  git-pr            gh pr create --base $(MAIN_BRANCH) --head STALE_BRANCH --fill"
	@echo "  git-pr-checks     дождаться появления checks и проверить их результат"
	@echo "  git-pr-merge      gh pr merge STALE_BRANCH --squash --delete-branch, then git-sync"
	@echo "  release           PR → checks → merge → дождаться CI/dev → staging → production"
	@echo "  wait-workflow     дождаться workflow для точного commit SHA"
	@echo ""
	@echo "Git (sync/cleanup):"
	@echo "  git-sync STALE_BRANCH=fix|feat/xxx"
	@echo "                    checkout $(MAIN_BRANCH) → pull → branch -d STALE_BRANCH → fetch --prune"
	@echo "  git-sync-env ENV_BRANCH=staging|production"
	@echo "                    checkout ENV_BRANCH → pull → merge origin/$(MAIN_BRANCH) → push → дождаться deploy"
	@echo "  git-sync-all-envs sync staging and production with $(MAIN_BRANCH)"
	@echo "  git-clean-merged  удалить все локальные ветки, слитые в $(MAIN_BRANCH)"
	@echo "                    (кроме $(MAIN_BRANCH)/master/develop)"
	@echo "  git-status        краткий статус + текущая ветка"
	@echo ""
	@echo "All environments:"
	@echo "  up-all / down-all / build-all / migrate-status-all"
	@echo ""
	@echo "Examples:"
	@echo "  make up ENV=dev"
	@echo "  make logs ENV=staging SERVICE=worker"
	@echo "  make php-cs-fixer ENV=dev ARGS=\"--dry-run --diff\""
	@echo "  make dump ENV=prod"
	@echo "  make restore ENV=staging FILE=./backups/dev_20261113_112539.sql"
	@echo "  make validate"
	@echo "  make git-pr STALE_BRANCH=fix/dev-redis-healthcheck"
	@echo "  make release STALE_BRANCH=fix/dev-redis-healthcheck"
	@echo "  make git-sync-env ENV_BRANCH=staging"
	@echo "  make git-sync-all-envs"
	@echo "  make git-clean-merged"

# ---------- single env ----------

up:
	$(call check_env)
	docker compose $(COMPOSE_ARGS) up -d

down:
	$(call check_env)
	$(call confirm_prod,down)
	docker compose $(COMPOSE_ARGS) down

build:
	$(call check_env)
	docker compose $(COMPOSE_ARGS) build

restart: down up

ps:
	$(call check_env)
	docker compose $(COMPOSE_ARGS) ps

logs:
	$(call check_env)
	docker compose $(COMPOSE_ARGS) logs -f $(SERVICE)

pull:
	$(call check_env)
	docker compose $(COMPOSE_ARGS) pull

config:
	$(call check_env)
	docker compose $(COMPOSE_ARGS) config -q
	@echo "✅ $(ENV) compose OK"

# ---------- migrations / artisan ----------

migrate:
	$(call check_env)
	$(call confirm_prod,migrate)
	docker compose $(COMPOSE_ARGS) exec -T "$(APP_SERVICE)" php artisan migrate --force

migrate-status:
	$(call check_env)
	docker compose $(COMPOSE_ARGS) exec -T "$(APP_SERVICE)" php artisan migrate:status

migrate-status-all:
	@for e in dev staging prod; do \
		echo "▶ migrate:status $$e"; \
		$(MAKE) migrate-status ENV=$$e || exit 1; \
		echo; \
	done

seed:
	$(call check_env)
	$(call confirm_prod,seed)
	docker compose $(COMPOSE_ARGS) exec -T "$(APP_SERVICE)" php artisan db:seed --force

tinker:
	$(call check_env)
	docker compose $(COMPOSE_ARGS) exec "$(APP_SERVICE)" php artisan tinker

shell:
	$(call check_env)
	docker compose $(COMPOSE_ARGS) exec $(if $(strip $(SERVICE)),"$(SERVICE)","$(APP_SERVICE)") sh

optimize:
	$(call check_env)
	$(call confirm_prod,optimize)
	docker compose $(COMPOSE_ARGS) exec -T "$(APP_SERVICE)" php artisan optimize:clear
	docker compose $(COMPOSE_ARGS) exec -T "$(APP_SERVICE)" php artisan optimize

queue-restart:
	$(call check_env)
	$(call confirm_prod,queue-restart)
	docker compose $(COMPOSE_ARGS) exec -T "$(APP_SERVICE)" php artisan queue:restart

# ---------- code quality ----------

php-cs-fixer:
	$(call check_env)
	docker compose $(COMPOSE_ARGS) exec -T "$(APP_SERVICE)" vendor/bin/php-cs-fixer fix $(ARGS)

# ---------- validation ----------

validate-ci:
	@command -v actionlint >/dev/null 2>&1 || (echo "❌ actionlint not installed. Install: go install github.com/rhysd/actionlint/cmd/actionlint@latest"; exit 1)
	@echo "▶ actionlint .github/workflows/*.yml"
	grep -Fx '  queue: max' .github/workflows/deploy.yml >/dev/null
	actionlint -ignore 'unexpected key "queue" for "concurrency" section' .github/workflows/*.yml
	@echo "✅ workflows OK"

validate-makefile:
	@echo "▶ make -n help"
	@make -n help >/dev/null
	@echo "▶ make -n up ENV=dev"
	@make -n up ENV=dev >/dev/null
	@echo "▶ make -n git-pr STALE_BRANCH=test/validate"
	@make -n git-pr STALE_BRANCH=test/validate >/dev/null
	@echo "▶ make -n wait-workflow WORKFLOW=ci.yml BRANCH=main COMMIT_SHA=test"
	@make -n wait-workflow WORKFLOW=ci.yml BRANCH=main COMMIT_SHA=test >/dev/null
	@echo "✅ Makefile OK"

validate: validate-makefile validate-ci
	@echo "✅ all validations passed"

# ---------- healthcheck ----------

health:
	$(call check_env)
	@case "$(ENV)" in \
		dev)     URL="https://$(HOST_DEV)/up" ;; \
		staging) URL="https://$(HOST_STAGING)/up" ;; \
		prod)    URL="https://$(HOST_PROD)/up" ;; \
		*)       echo "❌ unknown ENV=$(ENV)"; exit 1 ;; \
	esac; \
	echo "▶ curl $$URL"; \
	curl -fsS -o /dev/null -w "%{http_code}\n" "$$URL" || (echo "❌ healthcheck failed"; exit 1)

# ---------- dump / restore ----------

dump:
	$(call check_env)
	@mkdir -p "$(BACKUP_DIR)"
	@echo "▶ dump $(ENV) via $(DB_CONTAINER) → $(DUMP_FILE)"
	@set -o pipefail; $(call db_credentials) | docker exec -i "$(DB_CONTAINER)" sh -ec '\
		IFS= read -r MYSQL_PWD; IFS= read -r DB_USERNAME; IFS= read -r DB_DATABASE; export MYSQL_PWD; \
		mysqldump -h 127.0.0.1 -u "$$DB_USERNAME" \
		--single-transaction --no-tablespaces --routines --triggers --events "$$DB_DATABASE"' \
		> "$(DUMP_FILE)"
	@echo "✅ $(DUMP_FILE) ($$(du -h "$(DUMP_FILE)" | cut -f1))"

restore:
	$(call check_env)
	@test -n "$(FILE)" || (echo "❌ FILE=path.sql is required"; exit 1)
	@test -f "$(FILE)" || (echo "❌ $(FILE) not found"; exit 1)
	$(call confirm_prod,restore)
	@echo "▶ restore $(FILE) → $(ENV) via $(DB_CONTAINER)"
	@set -o pipefail; { $(call db_credentials) && cat "$(FILE)"; } | docker exec -i "$(DB_CONTAINER)" sh -ec '\
		IFS= read -r MYSQL_PWD; IFS= read -r DB_USERNAME; IFS= read -r DB_DATABASE; export MYSQL_PWD; \
		mysql -h 127.0.0.1 -u "$$DB_USERNAME" "$$DB_DATABASE"'
	@echo "✅ restored $(FILE) → $(ENV)"

# ---------- rollout (zero-downtime, если установлен docker rollout) ----------

rollout:
	$(call check_env)
	$(call confirm_prod,rollout)
	@command -v docker-rollout >/dev/null 2>&1 || (echo "❌ docker-rollout not installed"; exit 1)
	docker rollout "$(APP_SERVICE)" $(COMPOSE_ARGS)

# ---------- git: PR workflow ----------

git-pr:
	$(call require_stale_branch)
	@echo "▶ creating PR $(STALE_BRANCH) → $(MAIN_BRANCH)"
	gh pr create --base "$(MAIN_BRANCH)" --head "$(STALE_BRANCH)" --fill

git-pr-checks:
	$(call require_stale_branch)
	@set -euo pipefail; \
	echo "▶ waiting for PR checks to appear: $(STALE_BRANCH)"; \
	COUNT=0; \
	for attempt in $$(seq 1 $(PR_CHECK_ATTEMPTS)); do \
		if COUNT=$$(gh pr view "$(STALE_BRANCH)" --json statusCheckRollup --jq '(.statusCheckRollup // []) | length'); then :; else COUNT=0; fi; \
		if [ "$$COUNT" -gt 0 ]; then break; fi; \
		echo "⏳ no checks reported yet ($$attempt/$(PR_CHECK_ATTEMPTS))"; \
		sleep "$(PR_CHECK_INTERVAL)"; \
	done; \
	if [ "$$COUNT" -eq 0 ]; then \
		echo "❌ PR checks did not appear"; \
		exit 1; \
	fi; \
	gh pr checks "$(STALE_BRANCH)" --watch

git-pr-merge:
	$(call require_stale_branch)
	@echo "▶ merging PR $(STALE_BRANCH) → $(MAIN_BRANCH)"
	gh pr merge "$(STALE_BRANCH)" --squash --delete-branch
	$(MAKE) git-sync STALE_BRANCH="$(STALE_BRANCH)"

# ---------- git: sync/cleanup ----------

git-sync:
	$(call require_stale_branch)
	$(MAKE) git-checkout-main
	$(MAKE) git-pull
	$(MAKE) git-clean-branch
	$(MAKE) git-prune
	@echo "✅ git sync done ($(MAIN_BRANCH), removed $(STALE_BRANCH), pruned)"

# Ожидание конкретного GitHub Actions workflow по branch + commit SHA.
# Ошибка workflow останавливает release до продвижения следующего окружения.
wait-workflow:
	@test -n "$(WORKFLOW)" || (echo "❌ WORKFLOW is required (e.g. ci.yml)"; exit 1)
	@test -n "$(BRANCH)" || (echo "❌ BRANCH is required"; exit 1)
	@test -n "$(COMMIT_SHA)" || (echo "❌ COMMIT_SHA is required"; exit 1)
	@set -euo pipefail; \
	echo "▶ waiting for $(WORKFLOW): branch=$(BRANCH), commit=$(COMMIT_SHA)"; \
	RUN_ID=""; \
	for attempt in $$(seq 1 $(WAIT_ATTEMPTS)); do \
		RUN_ID=$$(gh run list \
			--workflow "$(WORKFLOW)" \
			--branch "$(BRANCH)" \
			--commit "$(COMMIT_SHA)" \
			--event push \
			--limit 1 \
			--json databaseId \
			--jq '.[0].databaseId // empty'); \
		if [ -n "$$RUN_ID" ]; then break; fi; \
		echo "⏳ workflow run not found yet ($$attempt/$(WAIT_ATTEMPTS))"; \
		sleep "$(WAIT_INTERVAL)"; \
	done; \
	if [ -z "$$RUN_ID" ]; then \
		echo "❌ workflow run not found: $(WORKFLOW), $(BRANCH), $(COMMIT_SHA)"; \
		exit 1; \
	fi; \
	echo "▶ watching workflow run $$RUN_ID"; \
	gh run watch "$$RUN_ID" --exit-status

git-sync-env:
	$(call require_env_branch)
	$(call check_clean)
	@set -euo pipefail; \
	if [ "$(ENV_BRANCH)" = "staging" ]; then \
		SOURCE_BRANCH="$(MAIN_BRANCH)"; \
	elif [ "$(ENV_BRANCH)" = "production" ]; then \
		SOURCE_BRANCH="staging"; \
	fi; \
	echo "▶ git checkout $(ENV_BRANCH)"; \
	git checkout "$(ENV_BRANCH)"; \
	echo "▶ git pull --ff-only"; \
	git pull --ff-only; \
	echo "▶ git fetch origin $$SOURCE_BRANCH"; \
	git fetch origin "$$SOURCE_BRANCH"; \
	echo "▶ git merge origin/$$SOURCE_BRANCH"; \
	git merge --ff-only "origin/$$SOURCE_BRANCH"; \
	echo "▶ git push"; \
	COMMIT_SHA=$$(git rev-parse HEAD); \
	[[ "$$COMMIT_SHA" == "$$(git rev-parse "origin/$$SOURCE_BRANCH")" ]]; \
	git push; \
	if [[ "$(ENV_BRANCH)" == staging ]]; then \
		$(MAKE) wait-workflow WORKFLOW="$(CI_WORKFLOW)" BRANCH=staging COMMIT_SHA="$$COMMIT_SHA"; \
	fi; \
	$(MAKE) wait-workflow WORKFLOW="$(DEPLOY_WORKFLOW)" BRANCH="$(ENV_BRANCH)" COMMIT_SHA="$$COMMIT_SHA"; \
	echo "✅ $(ENV_BRANCH) synced and deployment completed"

git-sync-all-envs:
	@echo "▶ syncing staging"
	$(MAKE) git-sync-env ENV_BRANCH=staging
	@echo "▶ syncing production"
	$(MAKE) git-sync-env ENV_BRANCH=production
	@echo "✅ staging and production synced with $(MAIN_BRANCH)"

release:
	$(call require_stale_branch)
	@set -euo pipefail; \
	if command -v flock >/dev/null; then \
		exec 9>"$$(git rev-parse --absolute-git-dir)/release.lock"; \
		flock -n 9 || { echo "Release already running in this checkout" >&2; exit 1; }; \
	elif [[ "$$(uname -s)" == Linux ]]; then \
		echo "flock is required on Linux" >&2; exit 1; \
	fi; \
	$(MAKE) release-locked STALE_BRANCH="$(STALE_BRANCH)"

.PHONY: release-locked
release-locked:
	$(MAKE) git-pr STALE_BRANCH="$(STALE_BRANCH)"
	$(MAKE) git-pr-checks STALE_BRANCH="$(STALE_BRANCH)"
	$(MAKE) git-pr-merge STALE_BRANCH="$(STALE_BRANCH)"
	@set -euo pipefail; \
	MAIN_SHA=$$(git rev-parse "origin/$(MAIN_BRANCH)"); \
	echo "▶ main commit: $$MAIN_SHA"; \
	$(MAKE) wait-workflow WORKFLOW="$(CI_WORKFLOW)" BRANCH="$(MAIN_BRANCH)" COMMIT_SHA="$$MAIN_SHA"; \
	$(MAKE) wait-workflow WORKFLOW="$(DEPLOY_WORKFLOW)" BRANCH="$(MAIN_BRANCH)" COMMIT_SHA="$$MAIN_SHA"
	$(MAKE) git-sync-all-envs
	@echo "✅ release completed: $(STALE_BRANCH) merged; CI, dev, staging and production deployments passed"

git-checkout-main:
	$(call check_clean)
	@echo "▶ git checkout $(MAIN_BRANCH)"
	git checkout "$(MAIN_BRANCH)"

git-pull:
	$(call check_clean)
	@echo "▶ git pull --ff-only"
	git pull --ff-only

git-clean-branch:
	$(call require_stale_branch)
	@echo "▶ git branch -d $(STALE_BRANCH) (skip if missing)"
	@if git show-ref --verify --quiet "refs/heads/$(STALE_BRANCH)"; then \
		git branch -d -- "$(STALE_BRANCH)"; \
	else \
		echo "ℹ️  $(STALE_BRANCH) not found, skip"; \
	fi

git-prune:
	@echo "▶ git fetch --prune"
	git fetch --prune

git-status:
	@git status -sb
	@echo "---"
	@echo "current branch: $$(git rev-parse --abbrev-ref HEAD)"
	@echo "main branch:    $(MAIN_BRANCH)"
	@echo "stale branch:   $${STALE_BRANCH:-(not set)}"
	@echo "env branch:     $${ENV_BRANCH:-(not set)}"

git-clean-merged:
	@echo "▶ deleting local branches merged into $(MAIN_BRANCH) (except $(MAIN_BRANCH)/master/develop)"
	@git branch --merged "$(MAIN_BRANCH)" \
		| sed 's/^[* ] //' \
		| grep -vE '^($(MAIN_BRANCH)|master|develop|staging|production)$$' \
		| grep -v '^$$' \
		| xargs -r -n1 git branch -d

# ---------- all envs ----------

up-all:
	@for e in dev staging prod; do \
		echo "▶ up $$e"; \
		$(MAKE) up ENV=$$e || exit 1; \
	done

down-all:
	@for e in prod staging dev; do \
		echo "▶ down $$e"; \
		$(MAKE) down ENV=$$e || exit 1; \
	done

build-all:
	@for e in dev staging prod; do \
		echo "▶ build $$e"; \
		$(MAKE) build ENV=$$e || exit 1; \
	done

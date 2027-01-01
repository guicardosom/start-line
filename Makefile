# Containers run as your user, so files they create in ./backend belong to you.
export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)

CONSOLE := docker compose exec app php bin/console

.PHONY: up down migrate test loadtest

# The last step: PHP-FPM sees code changes on the next request, the workers only after a restart.
up: backend/.env.local
	docker compose build
	docker compose run --rm --no-deps app composer install --no-interaction
	docker compose up -d --wait
	$(MAKE) migrate
	docker compose restart worker worker-external

# Secrets for this machine only; git ignores the file. APP_SECRET is generated
# once and kept: the sign-in limiter refuses to work without one.
.PHONY: backend/.env.local
backend/.env.local:
	@grep -qsE "^APP_SECRET=(\"[^\"]|'[^']|[^\"'[:space:]])" $@ || { \
		{ [ -z "$$(tail -c1 $@ 2>/dev/null)" ] || echo >> $@; } && \
		echo "APP_SECRET=$$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')" >> $@ && \
		echo "Generated APP_SECRET in $@"; }

down:
	docker compose down

migrate:
	$(CONSOLE) doctrine:migrations:migrate --no-interaction --allow-no-migration

# Needs "make up" first. Tests use their own database, app_test.
test:
	bash docker/tests/app-secret.sh
	$(CONSOLE) doctrine:database:create --env=test --if-not-exists
	$(CONSOLE) doctrine:migrations:migrate --env=test --no-interaction --allow-no-migration
	docker compose exec app php bin/phpunit

# Needs "make up" first. Empties and uses its own database, app_loadtest, and puts
# the normal stack back afterwards. Exits with an error if a k6 threshold or the
# counter check fails.
RUNNERS ?= 5000
SPOTS ?= 500
ARRIVAL_SECONDS ?= 60
# Load test tuning. The normal stack's values: WORKERS=20 MAX_CONNECTIONS=100.
WORKERS ?= 60
MAX_CONNECTIONS ?= 150

loadtest: backend/.env.local
	RUNNERS=$(RUNNERS) SPOTS=$(SPOTS) ARRIVAL_SECONDS=$(ARRIVAL_SECONDS) WORKERS=$(WORKERS) MAX_CONNECTIONS=$(MAX_CONNECTIONS) bash loadtest/run.sh

# Containers run as your user, so files they create in ./backend belong to you.
export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)

CONSOLE := docker compose exec app php bin/console

.PHONY: up down migrate test loadtest crashtest abandontest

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

# Needs "make up" first, and the payment stand-in running (the "payments" service, which
# "make up" starts). PHPUnit uses its own database, app_test. payment-pool.sh starts PHP, nginx
# and a stand-in of its own, with the database app_pool_loadtest, and removes them afterwards.
test:
	bash docker/tests/app-secret.sh
	bash docker/tests/payment-pool.sh
	$(CONSOLE) doctrine:database:create --env=test --if-not-exists
	$(CONSOLE) doctrine:migrations:migrate --env=test --no-interaction --allow-no-migration
	docker compose exec app php bin/phpunit

# Needs "make up" first. Empties and uses its own database, app_loadtest, and puts
# the normal stack back afterwards. Exits with an error if a k6 threshold, the
# counter check or the payments check fails, or if PostgreSQL refused a
# connection attempt.
RUNNERS ?= 5000
SPOTS ?= 500
ARRIVAL_SECONDS ?= 60
# PAY=1 makes the runners who get a spot pay for it, within THINK_SECONDS.
PAY ?= 0
TOKEN ?= tok_ok
THINK_SECONDS ?= 30
# Load test tuning. The normal stack's values: WORKERS=20 MAX_CONNECTIONS=100. WORKERS doesn't
# change the 30 payment workers.
WORKERS ?= 60
MAX_CONNECTIONS ?= 200

loadtest: backend/.env.local
	RUNNERS=$(RUNNERS) SPOTS=$(SPOTS) ARRIVAL_SECONDS=$(ARRIVAL_SECONDS) WORKERS=$(WORKERS) MAX_CONNECTIONS=$(MAX_CONNECTIONS) PAY=$(PAY) TOKEN=$(TOKEN) THINK_SECONDS=$(THINK_SECONDS) bash loadtest/run.sh

# Needs "make up" first. Kills the app and both workers during a rush, and checks that every
# payment is still settled (AT-5). The script has its own defaults; a value given on the
# command line, such as "make crashtest RUNNERS=1000", reaches it through the environment.
crashtest: backend/.env.local
	bash loadtest/crash-test.sh

# Needs "make up" first. Every spot is held and some holders never pay: checks that other
# runners can take those spots in time (AT-3).
abandontest: backend/.env.local
	bash loadtest/abandon-test.sh

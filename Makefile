# Containers run as your user, so files they create in ./backend belong to you.
export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)

CONSOLE := docker compose exec app php bin/console

.PHONY: up down migrate test

up:
	docker compose build
	docker compose run --rm --no-deps app composer install --no-interaction
	docker compose up -d --wait
	$(MAKE) migrate

down:
	docker compose down

migrate:
	$(CONSOLE) doctrine:migrations:migrate --no-interaction --allow-no-migration

# Needs "make up" first. Tests use their own database, app_test.
test:
	$(CONSOLE) doctrine:database:create --env=test --if-not-exists
	$(CONSOLE) doctrine:migrations:migrate --env=test --no-interaction --allow-no-migration
	docker compose exec app php bin/phpunit

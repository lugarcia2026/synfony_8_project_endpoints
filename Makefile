.PHONY: help shell test phpstan audit
.DEFAULT_GOAL := help

PHP := docker compose exec php

help: ## Muestra los comandos disponibles
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  make %-10s %s\n", $$1, $$2}'

shell: ## Abre una shell interactiva en el contenedor php
	$(PHP) sh

test: ## Ejecuta las pruebas con PHPUnit
	$(PHP) php bin/phpunit

phpstan: ## Ejecuta el análisis estático con PHPStan
	$(PHP) vendor/bin/phpstan analyze

audit: ## Revisa vulnerabilidades de dependencias con Composer
	$(PHP) composer audit

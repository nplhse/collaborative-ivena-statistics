# Checks of the plugin, run in a checkout of the application (ADR 057).
# APP is the folder of the application; inside the application repository it is ../..
APP ?= ../..
PHP ?= php

.DEFAULT_GOAL := help
.PHONY: help test phpstan cs cs-fix check

help: ## Show the targets
	@grep -E '^[a-z-]+:.*## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*## "}; {printf "  %-10s %s\n", $$1, $$2}'

test: ## Run the plugin tests in the kernel of the application (PATH_ARG limits them)
	@APP=$(abspath $(APP)) $(PHP) -d memory_limit=-1 $(APP)/vendor/bin/phpunit -c phpunit.dist.xml $(PATH_ARG)

phpstan: ## Analyse the plugin with PHPStan
	@APP=$(abspath $(APP)) $(PHP) -d memory_limit=-1 $(APP)/vendor/bin/phpstan analyse -c phpstan.dist.neon --no-progress

cs: ## Check the code style with PHP-CS-Fixer
	@APP=$(abspath $(APP)) $(PHP) $(APP)/vendor/bin/php-cs-fixer fix --dry-run --diff

cs-fix: ## Fix the code style with PHP-CS-Fixer
	@APP=$(abspath $(APP)) $(PHP) $(APP)/vendor/bin/php-cs-fixer fix

check: phpstan cs ## Run PHPStan and PHP-CS-Fixer

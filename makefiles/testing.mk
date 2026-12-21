# =============================================================================
# Testing Makefile
# =============================================================================

# Testing Configuration
PHPUNIT_CONFIG := phpunit.xml
JEST_CONFIG := jest.config.js

# =============================================================================
# Test Commands
# =============================================================================
.PHONY: test test-all test-php test-js test-php-unit test-php-integration test-php-coverage test-diff-coverage test-js-unit test-js-watch test-js-coverage test-e2e test-e2e-network test-e2e-restore test-coverage lint-php check-source-reading-tests check-hardcoded-urls check-yarn

check-yarn:
	@if ! command -v yarn >/dev/null 2>&1; then \
		echo "❌ Error: 'yarn' command not found."; \
		if command -v corepack >/dev/null 2>&1; then \
			echo "💡 Solution: Run 'corepack enable yarn' (or 'corepack enable') to activate it."; \
		else \
			echo "💡 Solution: Please install Yarn or enable corepack."; \
		fi; \
		exit 1; \
	fi

test: test-all ## Run all tests (PHP + JavaScript)

test-all: ## Run all tests (PHP + JavaScript)
	@echo "Running all tests (PHP + JavaScript)..."
	@echo "========================================"
	@$(MAKE) test-php
	@echo ""
	@$(MAKE) test-js
	@echo ""
	@echo "✅ All tests completed!"

test-php: ## Run PHP tests (PHPUnit, usage: make test-php [SUITE=unit|integration] [FILTER=pattern])
	@echo "Running PHP tests..."
	@if [ -f $(PHPUNIT_CONFIG) ]; then \
		echo "Using PHPUnit configuration: $(PHPUNIT_CONFIG)"; \
		$(DOCKER_COMPOSE) exec -u 0:0 $(CNTR_NAME_PHP) mkdir -p $(CNTR_APP_DIR)/build $(CNTR_APP_DIR)/.phpunit.cache && \
		$(DOCKER_COMPOSE) exec -u 0:0 $(CNTR_NAME_PHP) chmod -R 777 $(CNTR_APP_DIR)/build $(CNTR_APP_DIR)/.phpunit.cache; \
		$(DOCKER_COMPOSE) exec -u $(CNTR_APP_USER) -e XDEBUG_MODE=off -w $(CNTR_APP_DIR) $(CNTR_NAME_PHP) ./vendor/bin/phpunit --no-coverage $(if $(SUITE),--testsuite $(SUITE)) $(if $(FILTER),--filter $(FILTER)); \
	else \
		echo "❌ No $(PHPUNIT_CONFIG) found, skipping PHP tests"; \
	fi

check-source-reading-tests: ## Refuse new tests that read the application source instead of running it
	@$(DOCKER_COMPOSE) exec -u $(CNTR_APP_USER) -w $(CNTR_APP_DIR) $(CNTR_NAME_PHP) php .github/scripts/check-source-reading-tests.php

check-hardcoded-urls: ## Refuse internal URLs hardcoded from the web root (journal prefix of the *-epi-manager branches)
	@$(DOCKER_COMPOSE) exec -u $(CNTR_APP_USER) -w $(CNTR_APP_DIR) $(CNTR_NAME_PHP) php .github/scripts/check-hardcoded-internal-urls.php

test-php-unit: ## Run PHP unit tests only
	@$(MAKE) test-php SUITE=unit

test-php-integration: ## Run PHP integration tests only
	@$(MAKE) test-php SUITE=integration

test-js: check-yarn ## Run JavaScript tests (Jest)  
	@echo "Running JavaScript tests..."
	@if [ -f package.json ]; then \
		yarn test; \
	else \
		echo "❌ No package.json found, skipping JavaScript tests"; \
	fi

test-js-unit: test-js ## Alias for test-js (for clarity)

test-js-watch: ## Run JavaScript tests in watch mode
	@echo "Running JavaScript tests in watch mode..."
	@yarn test:watch

test-js-coverage: ## Run JavaScript tests with coverage report
	@echo "Running JavaScript tests with coverage..."
	@yarn test:coverage

test-e2e: check-yarn ## Run Playwright E2E tests (usage: make test-e2e [APP_MODE=manager] [BASE_URL=https://...] [E2E_COI=1])
	@echo "Running Playwright E2E tests$(if $(filter 1,$(E2E_COI)), with the conflict of interest declaration enabled)..."
	@$(if $(APP_MODE),APP_MODE=$(call shell_quote,$(APP_MODE))) $(if $(BASE_URL),BASE_URL=$(call shell_quote,$(BASE_URL))) $(if $(filter 1,$(E2E_COI)),E2E_COI=1) yarn test:e2e

test-e2e-network: check-yarn ## Compare the recorded arXiv and HAL answers of the E2E suite with the real ones (no application needed)
	@echo "Comparing the recorded arXiv and HAL answers with the real ones..."
	@yarn test:e2e:network

test-e2e-restore: ## Restore journal settings backed up before E2E tests
	@$(DOCKER_COMPOSE) exec -u $(CNTR_APP_USER) -w $(CNTR_APP_DIR) $(CNTR_NAME_PHP) php scripts/console.php app:e2e-seed --restore-settings

test-php-coverage: ## Run PHP tests with Xdebug coverage (usage: make test-php-coverage [SUITE=unit|integration] [FILTER=pattern] [TEST=path] [HTML=1])
	@echo "Running PHP tests with coverage..."
	@if [ -f $(PHPUNIT_CONFIG) ]; then \
		$(DOCKER_COMPOSE) exec -u 0:0 $(CNTR_NAME_PHP) mkdir -p $(CNTR_APP_DIR)/build $(CNTR_APP_DIR)/.phpunit.cache && \
		$(DOCKER_COMPOSE) exec -u 0:0 $(CNTR_NAME_PHP) chmod -R 777 $(CNTR_APP_DIR)/build $(CNTR_APP_DIR)/.phpunit.cache; \
		$(DOCKER_COMPOSE) exec -u $(CNTR_APP_USER) -e XDEBUG_MODE=coverage -w $(CNTR_APP_DIR) $(CNTR_NAME_PHP) ./vendor/bin/phpunit $(if $(SUITE),--testsuite $(SUITE)) $(if $(FILTER),--filter $(FILTER)) $(if $(HTML),--coverage-html build/coverage-html) $(TEST); \
	else \
		echo "❌ No $(PHPUNIT_CONFIG) found, skipping PHP coverage"; \
	fi

test-diff-coverage: ## Check new-code PHP line coverage against build/coverage.xml (usage: make test-diff-coverage [BASE=origin/main] [THRESHOLD=85])
	@git diff --unified=0 --diff-filter=AM $(if $(filter HEAD,$(BASE)),HEAD,$(or $(BASE),origin/main)...HEAD) -- application library scripts src | \
		$(DOCKER_COMPOSE) exec -T -u $(CNTR_APP_USER) -w $(CNTR_APP_DIR) $(CNTR_NAME_PHP) php .github/scripts/check-diff-coverage.php --stdin $(if $(THRESHOLD),--threshold=$(THRESHOLD))

test-coverage: ## Run all tests with coverage (where available)
	@echo "Running tests with coverage..."
	@echo "================================"
	@echo "PHP Tests:"
	@$(MAKE) test-php-coverage || true
	@echo ""
	@echo "JavaScript Tests:"
	@if [ -f package.json ]; then \
		yarn test:coverage || true; \
	else \
		echo "❌ No package.json found, skipping JavaScript coverage"; \
	fi

# =============================================================================
# Test Environment Setup
# =============================================================================
.PHONY: test-setup test-setup-php test-setup-js

test-setup: test-setup-php test-setup-js ## Setup test environment for both PHP and JS

test-setup-php: ## Setup PHP test environment
	@echo "Setting up PHP test environment..."
	@if [ ! -f $(PHPUNIT_CONFIG) ]; then \
		echo "⚠️ Warning: $(PHPUNIT_CONFIG) not found"; \
		echo "Please ensure PHPUnit is properly configured"; \
	else \
		echo "✅ PHPUnit configuration found"; \
	fi
	@$(DOCKER_COMPOSE) exec -u $(CNTR_APP_USER) -w $(CNTR_APP_DIR) $(CNTR_NAME_PHP) composer install --dev

test-setup-js: ## Setup JavaScript test environment
	@echo "Setting up JavaScript test environment..."
	@yarn install
	@echo "✅ JavaScript test environment ready"

# =============================================================================
# Test Utilities
# =============================================================================
.PHONY: test-clean test-status

test-clean: ## Clean test artifacts and caches
	@echo "Cleaning test artifacts..."
	@rm -rf coverage/
	@rm -rf tests/coverage/
	@rm -rf build/
	@rm -rf .phpunit.result.cache
	@echo "✅ Test artifacts cleaned"

test-status: ## Show testing setup status
	@echo "Testing Environment Status"
	@echo "=========================="
	@echo "PHP Tests:"
	@if [ -f $(PHPUNIT_CONFIG) ]; then \
		echo "  ✅ PHPUnit config: $(PHPUNIT_CONFIG)"; \
	else \
		echo "  ❌ PHPUnit config: $(PHPUNIT_CONFIG) not found"; \
	fi
	@if $(DOCKER_COMPOSE) exec -u $(CNTR_APP_USER) -w $(CNTR_APP_DIR) $(CNTR_NAME_PHP) test -f ./vendor/bin/phpunit 2>/dev/null; then \
		echo "  ✅ PHPUnit binary available"; \
	else \
		echo "  ❌ PHPUnit binary not found"; \
	fi
	@echo ""
	@echo "JavaScript Tests:"
	@if [ -f package.json ]; then \
		echo "  ✅ package.json found"; \
	else \
		echo "  ❌ package.json not found"; \
	fi
	@if command -v yarn >/dev/null 2>&1; then \
		echo "  ✅ Yarn available"; \
	else \
		echo "  ❌ Yarn not found (run 'corepack enable yarn' if Node.js is installed)"; \
	fi
	@if [ -d node_modules/jest ]; then \
		echo "  ✅ Jest installed"; \
	else \
		echo "  ❌ Jest not installed"; \
	fi

# =============================================================================
# Linting & Refactoring Commands
# =============================================================================
.PHONY: phpstan rector phpmetrics

phpstan: ## Run PHPStan static analysis (usage: make phpstan [TARGET=path/to/file] [LEVEL=X])
	@echo "Ensuring PHPStan cache directory exists and is writable..."
	@$(DOCKER_COMPOSE) exec -u 0:0 $(CNTR_NAME_PHP) mkdir -p /tmp/phpstan
	@$(DOCKER_COMPOSE) exec -u 0:0 $(CNTR_NAME_PHP) chmod -R 777 /tmp/phpstan
	@echo "Running PHPStan static analysis..."
	@$(DOCKER_COMPOSE) exec -u $(CNTR_USER_ID) -w $(CNTR_APP_DIR) $(CNTR_NAME_PHP) \
		./vendor/bin/phpstan analyse --memory-limit=1G $(if $(LEVEL),--level $(LEVEL)) $(TARGET)

rector: ## Run Rector refactoring tool (usage: make rector [TARGET=path/to/file] [DRY_RUN=1])
	@echo "Ensuring Rector cache directories exist and are writable..."
	@$(DOCKER_COMPOSE) exec -u 0:0 $(CNTR_NAME_PHP) mkdir -p $(CNTR_APP_DIR)/cache/rector /tmp/cache
	@$(DOCKER_COMPOSE) exec -u 0:0 $(CNTR_NAME_PHP) chmod -R 777 $(CNTR_APP_DIR)/cache/rector /tmp/cache
	@echo "Running Rector..."
	@$(DOCKER_COMPOSE) exec -u $(CNTR_USER_ID) -w $(CNTR_APP_DIR) $(CNTR_NAME_PHP) \
		./vendor/bin/rector process $(TARGET) $(if $(DRY_RUN),--dry-run)

phpmetrics: ## Run PhpMetrics to generate static analysis report
	@echo "Running PhpMetrics..."
	@$(DOCKER_COMPOSE) exec -u 0:0 $(CNTR_NAME_PHP) mkdir -p $(CNTR_APP_DIR)/phpmetrics && \
	 $(DOCKER_COMPOSE) exec -u 0:0 $(CNTR_NAME_PHP) chmod 777 $(CNTR_APP_DIR)/phpmetrics
	@if [ ! -f build/junit.xml ]; then \
		echo "⚠️ Warning: build/junit.xml not found. Assertions count won't be in the report."; \
		echo "Run 'make test-php' first to generate the unit test logs."; \
	fi
	@$(DOCKER_COMPOSE) exec -u 0:0 -w $(CNTR_APP_DIR) $(CNTR_NAME_PHP) \
		./vendor/bin/phpmetrics --config=phpmetrics.json --report-html=phpmetrics/report .
	@echo "✅ PhpMetrics report generated in phpmetrics/report/index.html"

# =============================================================================
# SonarQube Analysis
# =============================================================================
sonar: test-coverage ## Run SonarQube analysis on demand (uses host scanner or falls back to Docker)
	@echo "Checking for SonarQube analysis client..."
	@TOKEN=$$(grep -E '^SONAR_TOKEN=' .env.local 2>/dev/null | cut -d= -f2- || grep -E '^SONAR_TOKEN=' .env 2>/dev/null | cut -d= -f2-); \
	FINAL_TOKEN="$${TOKEN:-$$SONAR_TOKEN}"; \
	FINAL_TOKEN="$${FINAL_TOKEN:-$(TOKEN)}"; \
	if command -v sonar-scanner >/dev/null 2>&1; then \
		echo "Found local sonar-scanner. Running analysis..."; \
		if [ -n "$$FINAL_TOKEN" ]; then \
			sonar-scanner -Dsonar.token=$$FINAL_TOKEN; \
		else \
			sonar-scanner; \
		fi; \
	elif command -v sonar-cli >/dev/null 2>&1; then \
		echo "Found local sonar-cli. Running analysis..."; \
		if [ -n "$$FINAL_TOKEN" ]; then \
			sonar-cli -Dsonar.token=$$FINAL_TOKEN; \
		else \
			sonar-cli; \
		fi; \
	else \
		echo "Local sonar-scanner / sonar-cli not found in PATH."; \
		echo "Running SonarQube analysis using Docker container..."; \
		if [ -n "$$FINAL_TOKEN" ]; then \
			$(DOCKER_COMPOSE) run --rm -e SONAR_TOKEN=$$FINAL_TOKEN sonar-scanner; \
		else \
			$(DOCKER_COMPOSE) run --rm sonar-scanner; \
		fi; \
	fi
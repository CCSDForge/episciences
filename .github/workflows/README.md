# GitHub Actions Workflows

This directory contains automated CI/CD workflows for the Episciences project.

## Workflows

### 🔄 `ci.yml` - Continuous Integration
**Triggers:**
- **Pull requests and pushes to:** `main`, `preprod`, `preprod-epi-manager`, `main-epi-manager`, `staging`
- **Paths ignored:** `docs/**`, `**.md`, `.gitignore` (documentation-only changes skip CI to save runner minutes)

**Jobs:**
1. **Code Quality & Build** (Fast-fail, ~45s):
   - Dependency vulnerability checks (`composer audit --abandoned=ignore`)
   - Static analysis with **PHPStan** (runs in advisory mode with `--error-format=github`, non-blocking for legacy code)
   - Frontend asset compilation with **Webpack Encore** (`yarn build`)
2. **JavaScript Tests**:
   - Runs Jest tests under **Node.js 20.x LTS**
   - Collects coverage and uploads to Codecov (`flag:javascript`)
3. **PHP Tests (PHPUnit)**:
   - Tests run on **PHP 8.3**
   - Standalone **MySQL 8.4** service container with automated schema/seed provisioning
   - Code coverage generated via Xdebug on **PHP 8.3** and uploaded to Codecov (`flag:php`)
   - Test suites separation (`unit` and `integration`) with `.phpunit.cache` caching
4. **Integration Status**:
   - Aggregates results from quality, JS, and PHP jobs
   - Updates a single marked comment (`<!-- ci-test-results -->`) on the pull request

---

### 🔍 `codeql-analysis.yml` - Security Analysis
**Triggers:** 
- **Pull requests and pushes to:** `main`, `preprod`, `preprod-epi-manager`, `main-epi-manager`, `staging`
- **Scheduled:** Weekly (Sundays at 22:00 UTC)

**Languages Analyzed:**
- **JavaScript/TypeScript** - Security vulnerabilities in frontend code
- **Actions** - Security analysis of GitHub Actions workflows

---

### 📊 `phpmetrics.yml` - Weekly Code Metrics
**Triggers:** Weekly (Sundays at midnight) & manual dispatch (`workflow_dispatch`).
- Computes maintainability metrics and deploys an interactive report to GitHub Pages.

---

### 🎲 `bombadil.yml` - Property-Based UI Testing (Asynchronous)
**Triggers:**
- Pull requests targeting `preprod-epi-manager` or `main-epi-manager` (automatically runs in `manager` mode, `2m` per role, `PARALLELISM=2`, warning-only; ignores docs, drafts, and dependency bots)
- Weekly (Mondays at 03:00 UTC, `5m` per role, `PARALLELISM=2`) & manual dispatch (`workflow_dispatch`)
- Non-blocking exploratory UI fuzzing complementing the scripted Playwright suite (`e2e.yml`).
- Reuses the same isolated stack (PHP 8.3, MySQL 8.4, Mailpit, Solr, simulated arXiv/HAL repositories, and blocked external hosts).
- Supports `app_mode` (`journal` / `manager`), `roles` (`anonymous,author,reviewer,editor,guestEditor,copyEditor,secretary,admin`), `duration` per role, and optional `fail_on_violation` (defaults to `false`).
- Publishes a Markdown summary in the GitHub Job Summary (`tests/bombadil/summarize.mjs`) and uploads binary `.bin` traces as workflow artifacts (14 days retention) for local inspection with `make test-bombadil-inspect`.

---

## Code Coverage Reports

### Viewing Coverage Online (Codecov)
On every pull request, coverage reports are published to Codecov:
- **Dashboard:** [https://app.codecov.io/gh/CCSDForge/episciences](https://app.codecov.io/gh/CCSDForge/episciences)
- **Flags:**
  - `flag:php` : Backend coverage from PHPUnit
  - `flag:javascript` : Frontend coverage from Jest
- Pull request comments report coverage diffs and highlight modified lines in GitHub's *Files changed* tab.

### Viewing Coverage Locally

```bash
# --- JavaScript Coverage (Jest) ---
# Generate HTML report
make test-js-coverage

# Open visual HTML dashboard in your browser
xdg-open coverage/index.html

# --- PHP Coverage (PHPUnit) ---
# Generate Clover XML & terminal summary
make test-coverage

# Generate navigable visual HTML report
docker compose exec -u www-data -e XDEBUG_MODE=coverage php-fpm ./vendor/bin/phpunit --coverage-html build/coverage-html

# Open in your browser
xdg-open build/coverage-html/index.html
```

---

## Testing Commands in Makefile

| Command | Action |
| :--- | :--- |
| `make test` | Run all tests (PHP + JavaScript) |
| `make test-php` | Run all PHPUnit tests in the Docker container |
| `make test-php-unit` | Run PHP unit tests only (`--testsuite unit`) |
| `make test-php-integration` | Run PHP integration tests only (`--testsuite integration`) |
| `make test-php SUITE=unit FILTER=MyMethod` | Target a specific testsuite or filter pattern |
| `make test-js` | Run JavaScript tests (Jest) |
| `make test-js-watch` | Run JavaScript tests in watch mode |
| `make test-js-coverage` | Run JavaScript tests with coverage report |
| `make test-coverage` | Run all tests with coverage |
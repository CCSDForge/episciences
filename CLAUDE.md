# CLAUDE.md

## Framework & Structure
- zf1-future (PHP 8.3+ compatible Zend Framework 1.x)
- MySQL 8.4 dual database (main + auth)
- Apache Solr integration
- Webpack Encore + Sass

## Key Directories
- `application/` - MVC structure (modules: journal, portal, oai, common)
- `library/Episciences/` + `library/Ccsd/` - Main application classes
- `public/` - Web root + JavaScript files
- `tests/` - PHPUnit + Jest test suite

## Core Classes
- `Episciences\Paper` - Paper/article entity
- `Episciences\Review` - Journal management
- `*Manager` classes - Business logic layer
- `*Controller` classes - MVC controllers

## Testing & Linting Commands
- `make test-php` - PHP tests
- `make test-js` - JavaScript tests (Jest)
- `make phpstan [TARGET=path] [LEVEL=X]` - PHPStan static analysis (level 0-9)
- `make rector [TARGET=path] [DRY_RUN=1]` - Rector refactoring
- `yarn format` - Format JS with Prettier
- `make check-source-reading-tests` - Refuse new tests that read the application source
- `make check-hardcoded-urls` - Refuse internal URLs hardcoded from the web root (*-epi-manager branches)
- Tests must run the code (call the method, dispatch the action, render the view), never read
  the source (`file_get_contents()` on code, `extractMethod()`, `getStartLine()`).
  Controller actions: extend `tests/unit/modules/ControllerTestCase.php`. Details: `tests/README.md`

## Code
- Write comments, documentation in English
- No new jQuery: new code and refactors use vanilla JS; existing jQuery code may be extended without a full rewrite

## Key Files
- `application/configs/application.ini` - Main config
- `config/pwd.json` - Credentials (not in repo)
- `public/bdd_const.php` - Database constants

# General information
- writing outside the project directory is forbidden, even in /tmp
- when asked to write a plan, write it in the ./tmp/plans/ directory of the project
- when creating new code files, chmod 644
- never use `git add -A` or `git add .`: list the files to commit explicitly (`git add path/to/file ...`)

# Directories to ignore
- `data/`
- `cache/`
- `tmp/`
- `log/`
- `logs/`

## Conventions
- New PHP classes use a real namespace (`Episciences\...`), not the legacy underscore naming; import legacy global classes with `use`
- PHPStan (`make phpstan TARGET=<file> LEVEL=X`; do not raise the global level in `phpstan.neon`):
  - new pure files (enums, value objects, validators, policies without I/O): LEVEL=9, no `@phpstan-ignore`, no baseline
  - other new files (code calling ZF1 or legacy managers): LEVEL=8 minimum
  - modified legacy files (controllers, traits): no new error at LEVEL=6 (compare before/after);
    a trait is only analysed through a class using it, so analyse that class
- PHP 8.3 in new code: `declare(strict_types=1)`; `final` classes, `final readonly class` for value objects;
  enums for finite states, exhaustive `match` without `default` on enums; typed class constants;
  `#[\Override]` on overridden methods; explicit union return types (no `bool|false`, no `mixed` return;
  `mixed` only as input of validators); no implicit nullable parameter (`int $x = null`); strict comparisons
- Request input: cast and validate ids (strictly positive int, reject arrays); keep the existing source
  (`getPost` / `getQuery` / `getParam`) of an id when refactoring, JS callers depend on it
- Paper access: load papers of the current journal only (`Episciences_PapersManager::get($docId, $withXsl, RVID)`),
  then check `findManagementRefusal()` (`Episciences_Paper_AccessControlControllerTrait`) before reading or
  changing them; same for assignments and logs (check their journal before loading the paper).
  An unknown id and an id of another journal get the same 404 (masked, logged with `AccessLog`).
  XHR endpoints never redirect nor add flash messages on refusal: answer 403/404
- Logging in new code: `AppRegistry::getMonoLogger()?->warning(...)`, not `Ccsd_Log::message()`
- Cache: Symfony Cache PSR-6; `Episciences_Cache` / `Ccsd_Cache` are deprecated
- Validate external URLs (HTTP/HTTPS only) before fetching them (SSRF)
- SQL (MySQL 8, `ONLY_FULL_GROUP_BY`): non-aggregated SELECT columns go in GROUP BY; count paginated grouped queries with `SELECT COUNT(*) FROM (...) AS sub`; use `->order('COL DESC')`, the second argument of `Zend_Db_Select::order()` is ignored
- `date_create()->format()` and `preg_replace()` may return false/null: handle it (see `Repositories\Common::safeDateFormat`)
- Tests: typed properties without default need `= null`; do not mock `Zend_Translate`; use `ArrayAdapter(0, false)` for `assertSame()` on cached objects
- Access control: every new controller action must be listed in `acl.ini` or a `*.navigation.json` with the right roles; an unlisted action runs without authentication on XHR requests (`JournalModuleAclCoverageTest` covers the journal module)
- CSRF: AJAX POST requests and re-editable forms (settings pages) use `Episciences_Csrf_Helper`
  (session token: `X-CSRF-Token` header or `csrf_token` field via `addSessionTokenElement()`,
  checked with `validateRequestToken()`); one-shot destructive actions use `Zend_Form_Element_Hash`
- Quality bar for all new code: escape every HTML output (`$this->escape()`), WCAG 2.1 AA (labels, `aria-describedby` on errors, `aria-label` on icon-only buttons), cognitive complexity <= 15 per PHP/JS function

# Property-Based UI Testing (Bombadil)

[Bombadil](https://github.com/antithesishq/bombadil) (`antithesishq/bombadil`, MIT license, Rust engine with TypeScript specifications) performs autonomous, property-based testing of web user interfaces. Instead of executing a fixed script step by step, it explores the application in a real Chromium browser (clicking, scrolling, typing, resizing, going back/forward, reloading) while continuously evaluating invariants against every captured state.

---

## 1. Purpose & Positioning

Bombadil complements PHPUnit, Jest, and the scripted Playwright suite in `tests/e2e/` rather than replacing them:

| Tool | Best suited for | Limitations |
| :--- | :--- | :--- |
| **PHPUnit** | Business logic, managers, controllers (`ControllerTestCase`), SQL/ACL rules | Does not run JS or render a real browser |
| **Jest** | Client-side JS helpers and UI modules | Uses jsdom, no real browser/server integration |
| **Playwright (`tests/e2e/`)** | Exact multi-step editorial workflows (submission, Mailpit HMAC links, review, decision, publication) | Only checks the scripted "happy" or explicit edge paths |
| **Bombadil (`tests/bombadil/`)** | Unexpected interaction sequences, global invariants across all visited pages, DOM/PHP/JS regressions, URL prefix checks after merges | Probabilistic; does not complete full end-to-end editorial workflows requiring external steps |

Concrete Episciences use cases:
- **Regressions on legacy controllers and UI widgets:** catching PHP 8.3 warnings/deprecations rendered in HTML, uncaught JS exceptions, broken images, or empty `<title>` tags across DataTables, TomSelect, modals, and search facets.
- **URL integrity after merges into `preprod-epi-manager` / `main-epi-manager`:** detecting redirects, links, forms, or AJAX calls that lose the `/<rvcode>/` prefix or double it (`/dev/dev/`), complementing the static guard `.github/scripts/check-hardcoded-internal-urls.php` on those branches.
- **Role isolation & anonymity:** verifying while logged in as `e2e_author` that restricted editorial routes are not served and the identity of anonymous reviewers never leaks into the DOM.
- **WCAG 2.1 AA monitoring:** collecting metrics on unlabeled icon buttons and images missing `alt` on every explored screen.
- **Broken subresources:** catching same-origin AJAX, CSS, or JS responses returning HTTP 4xx/5xx via `performance.getEntriesByType("resource")`.

---

## 2. Architecture & Prerequisites

### Shared Docker Container
Bombadil runs in the shared on-demand Docker Compose service defined in `episciences-infrastructure` (`infra-system/docker-compose.yml`, image `antithesishq/bombadil:0.9.0`, `profiles: ["bombadil"]`). It is **not** started by `make up`.

- **Networking:** `traefik` exposes DNS aliases on `epi-network` for `dev.episciences.org`, `manager-dev.episciences.org`, `data-dev.episciences.org`, and `manager-ng-dev.episciences.org`, so Bombadil connects without `--network=host` or `/etc/hosts` when run locally.
- **Self-signed TLS / HTTP Web Crypto:** Bombadil `0.9.0`'s `browser test`/`fuzz` commands do not accept `--browser-option`, so the container wraps `/bin/chromium` using `BOMBADIL_CHROMIUM_ARGS`:
  - over HTTPS (local Traefik): defaults to `--ignore-certificate-errors`;
  - over plain HTTP (CI): `tests/bombadil/run.mjs` defaults to `--unsafely-treat-insecure-origin-as-secure=<origin>` so Web Crypto (used by ALTCHA) works in full Chromium.
- **Volume mounts:**
  - `tests/bombadil/` -> `/specs:ro` (read-only specifications);
  - `tmp/bombadil/` -> `/work` (writable binary `.bin` traces, ignored by Git).
- **No `package.json` dependency:** `@antithesishq/bombadil` is bundled inside `antithesishq/bombadil:0.9.0`, so it is intentionally omitted from `package.json` (the npm package unpacks to ~53 MB).

### Prerequisites
1. Both `episciences-infrastructure` and `episciences-gpl` Docker stacks are running (`make up`).
2. `config/pwd.json` uses the local authentication adapter for authenticated roles:
   ```json
   "EPISCIENCES": { "AUTH_ADAPTER_NAME": "MYSQL" }
   ```
3. E2E accounts exist in the journal (`e2e_author`, `e2e_reviewer`, `e2e_referee`, `e2e_editor`, `e2e_guest_editor`, `e2e_copyeditor`, `e2e_secretary`, `e2e_admin`, password `password123`). See [tests/e2e/README.md](../tests/e2e/README.md).
4. **Safety:** run Bombadil only against local or disposable environments. Random interactions can submit forms and trigger requests. Never point it at production or external repositories.

---

## 3. Usage (Local Commands)

All targets in `makefiles/testing.mk` are separate from `make test` and `make test-e2e`.

### Running Fuzzing or Single Tests
All `make test-bombadil*` commands automatically prepare the shared Bombadil container via `episciences-infrastructure` (`bombadil-prepare`: `epi-network`, image pull if missing, Traefik running, writable `tmp/bombadil/`).

```bash
# Anonymous fuzzing (5m campaign, 60s per run, 2 parallel Chromium workers)
make test-bombadil-anon

# Shortcuts for authenticated roles
make test-bombadil-author
make test-bombadil-reviewer
make test-bombadil-editor
make test-bombadil-secretary
make test-bombadil-admin

# Run all roles sequentially (including admin) and print the summary table
make test-bombadil-all DURATION=3m

# One-command manager-mode URL check (for preprod-epi-manager / main-epi-manager merges)
make test-bombadil-manager DURATION=3m

# Run mutating form value injection across roles (disposable database only)
make test-bombadil-forms DISPOSABLE_DB=1 DURATION=3m

# Run strict WCAG 2.1 AA assertions across roles
make test-bombadil-a11y DURATION=3m

# Run any specific role (including guestEditor, copyEditor, secretary, admin)
make test-bombadil ROLE=guestEditor DURATION=2m
make test-bombadil ROLE=copyEditor DURATION=2m
make test-bombadil ROLE=secretary DURATION=2m
make test-bombadil ROLE=admin DURATION=2m

# Single linear test run instead of fuzzing
make test-bombadil MODE=test ROLE=anonymous DURATION=3m

# Override infrastructure repo location
make test-bombadil INFRA_DIR=/path/to/episciences-infrastructure

# Standalone mode without episciences-infrastructure (same mode used in CI)
DOCKER_MODE=direct ROLE=anonymous DURATION=30s node tests/bombadil/run.mjs

# Print Markdown summary of existing traces / remove old .bin traces
make test-bombadil-summary
make test-bombadil-clean
```

Supported variables for `make test-bombadil`:

| Variable | Default | Description |
| :--- | :--- | :--- |
| `ROLE` | `anonymous` | `anonymous`, `author`, `reviewer`, `editor`, `guestEditor`, `copyEditor`, `secretary`, or `admin` |
| `PROFILE` | `default` | `default` (safe GET injection + active ACL probes), `forms` (also submits non-destructive POST forms; needs `DISPOSABLE_DB=1`), or `a11y` (strict WCAG 2.1 AA checks) |
| `DISPOSABLE_DB` | empty | `1` confirms that the database can be thrown away, required by `PROFILE=forms` |
| `MODE` | `fuzz` | `fuzz` (multiple bounded runs) or `test` (one run) |
| `APP_MODE` | `journal` | `journal` (`https://dev.episciences.org/`) or `manager` (`https://manager-dev.episciences.org/dev/`) |
| `DURATION` | `5m` | Campaign limit for `fuzz` or run limit for `test` (e.g. `30s`, `3m`, `5m`). Multi-role Make targets default to `3m`. |
| `RUN_LIMIT` | `60s` | Individual run duration in `fuzz` mode |
| `PARALLELISM` | `2` | Number of parallel Chromium workers in `fuzz` mode |
| `ORIGIN` | derived from `ROLE` and `BASE_URL` | Starting URL (exploration stays on this origin) |
| `SPEC` | derived from `ROLE` and `APP_MODE` | Container path under `/specs/` (e.g. `/specs/specs/anonymous.ts`) |
| `OUT_NAME` | `out-<role>.bin` | Trace file base name written inside `tmp/bombadil/` |
| `INFRA_DIR` | `../episciences-infrastructure` | Path to the shared infrastructure checkout |
| `EXTRA_ARGS` | empty | Extra flags forwarded directly to `bombadil browser <mode>` |

### Inspecting, Summarizing, and Shrinking Traces
```bash
# Open interactive trace viewer (screenshots, before/after state, timeline) at http://localhost:1073
make test-bombadil-inspect TRACE=/work/out-anonymous-0.bin

# Print a Markdown summary table across all traces in tmp/bombadil/, then the violations with
# each distinct item (failed resource, message, form...) and the first state showing it
node tests/bombadil/summarize.mjs
# (or without episciences-infrastructure:)
DOCKER_MODE=direct OUT_DIR=tmp/bombadil node tests/bombadil/summarize.mjs

# Shrink a failing trace to a smaller reproducer. The role is read from the trace name
# (out-<role>-<run>.bin) to open its session; set ROLE for a trace with another name.
make test-bombadil-shrink TRACE=/work/out-anonymous-0.bin \
  PROPERTY=noDuplicateForwardParams \
  SPEC=/specs/specs/anonymous.ts DURATION=45s
```

### Exit Codes
- `0`: completed with no property violation.
- `1`: CLI, compilation, or runtime error.
- `2`: at least one property violation was detected.

---

## 4. Existing Files & Properties

| File | Role |
| :--- | :--- |
| `tests/bombadil/helpers/a11y-stats.ts` | Internal WCAG 2.1 AA DOM metrics extractor (kept outside spec wildcard exports) |
| `tests/bombadil/helpers/a11y-strict.ts` | Strict WCAG assertions enabled via `PROFILE=a11y` (`noUnlabeledIconButtons`, `noEmptyLinks`, `hasMainHeading`) |
| `tests/bombadil/helpers/authenticated-actions.ts` | Weighted authenticated action builder, `/stats` exclusion, and destructive action filters |
| `tests/bombadil/helpers/authenticated-base.ts` | Shared authenticated properties and CSRF allowlist (`/administratepaper/invitereviewer`) |
| `tests/bombadil/helpers/common.ts` | Shared properties imported by all specs (PHP/SQL/Solarium errors, deprecations, title, images, subresources/XHR, loaders, backdrops, XSS/probes, lang, always-on WCAG checks) |
| `tests/bombadil/helpers/custom-actions.ts` | Self-contained `registerCustomAction` browser actions (`navigateTo`, `openDropdownMenu`, `injectFormValues`) |
| `tests/bombadil/helpers/deep-navigation.ts` | Weighted deep navigation, detail view discovery, dropdown expansion, search probes, and role path lists |
| `tests/bombadil/helpers/form-injection.ts` | Safe GET (`default`) and opt-in mutating POST (`PROFILE=forms`) form value injection generators |
| `tests/bombadil/helpers/manager-urls.ts` | Manager-mode URL prefix and legacy host leak checks across location, links, and forms |
| `tests/bombadil/helpers/role-isolation.ts` | Shared factories for restricted route access, ACL-aware HTTP status, active ACL probes, and hidden identity leak checks |
| `tests/bombadil/helpers/post-submit-guard.ts` | Detects the default actions (Enter, click on a submit button) that would submit a POST form; they are blocked outside `PROFILE=forms` |
| `tests/bombadil/specs/anonymous.ts` | Anonymous deep exploration + active ACL probes + safe form injection |
| `tests/bombadil/specs/anonymous-a11y-strict.ts` | Extends `anonymous.ts` with `a11y-strict.ts` |
| `tests/bombadil/specs/manager-mode.ts` | Extends `anonymous.ts` with `manager-urls.ts` |
| `tests/bombadil/specs/authenticated.ts` | Editor spec (`authenticated-base.ts` + `noHttpErrorCodes` + deep navigation) |
| `tests/bombadil/specs/manager-authenticated.ts` | Extends `authenticated.ts` with `manager-urls.ts` |
| `tests/bombadil/specs/admin.ts` | Admin/chief_editor deep exploration + epiadmin-only active ACL probes |
| `tests/bombadil/specs/manager-admin.ts` | Extends `admin.ts` with `manager-urls.ts` |
| `tests/bombadil/specs/forms-mutate.ts` | Authenticated mutating form value injection (`PROFILE=forms`) on shared routes |
| `tests/bombadil/specs/manager-forms-mutate.ts` | Extends `forms-mutate.ts` with `manager-urls.ts` |
| `tests/bombadil/specs/a11y-strict.ts` | Authenticated strict WCAG profile (`PROFILE=a11y`) |
| `tests/bombadil/specs/author-isolation.ts` | Author deep exploration + active ACL probes + `noReviewerIdentityLeak` |
| `tests/bombadil/specs/manager-author-isolation.ts` | Extends `author-isolation.ts` with `manager-urls.ts` |
| `tests/bombadil/specs/reviewer-isolation.ts` | Reviewer deep exploration + active ACL probes + `noOtherReviewerIdentityLeak` |
| `tests/bombadil/specs/manager-reviewer-isolation.ts` | Extends `reviewer-isolation.ts` with `manager-urls.ts` |
| `tests/bombadil/specs/guest-editor-isolation.ts` | Guest editor deep exploration + active ACL probes on journal-wide admin routes |
| `tests/bombadil/specs/manager-guest-editor-isolation.ts` | Extends `guest-editor-isolation.ts` with `manager-urls.ts` |
| `tests/bombadil/specs/copy-editor-isolation.ts` | Copy editor deep exploration + active ACL probes on journal-wide admin routes |
| `tests/bombadil/specs/manager-copy-editor-isolation.ts` | Extends `copy-editor-isolation.ts` with `manager-urls.ts` |
| `tests/bombadil/specs/secretary-isolation.ts` | Secretary deep exploration + active ACL probes on epiadmin-only routes |
| `tests/bombadil/specs/manager-secretary-isolation.ts` | Extends `secretary-isolation.ts` with `manager-urls.ts` |
| `tests/bombadil/run.mjs` | Orchestrator: acquires host cookies for authenticated roles, routes profiles, runs Bombadil via Compose or direct Docker |
| `tests/bombadil/helpers/subresource-failure.cjs` | Tells the server errors (5xx) from the other failures of the subresources |
| `tests/bombadil/violation-items.cjs` | Finds what a violation is about in the snapshots of its state (add the properties reporting a list of items there) |
| `tests/bombadil/summarize.mjs` | Reads `.bin` traces via `bombadil trace --json` and prints Markdown summaries (also used for `$GITHUB_STEP_SUMMARY`) |

Properties exported today:

- **Built-in defaults:** `noHttpErrorCodes`, `noUncaughtExceptions`, `noUnhandledPromiseRejections`, `noConsoleErrors`.
- **`helpers/common.ts`:**
  - `noPhpFatalOrWarningInDom`: rejects PHP fatal/parse/warning/notice, `PDOException`, `SQLSTATE[`, `Zend_Db_Statement_Exception`, `Solarium\Exception`, `TypeError:`, or ZF1 `Application error` text in `document.body.innerText`.
  - `noPhpDeprecationInDom`: isolates PHP `Deprecated:` messages rendered in the DOM for clean triage.
  - `hasNonEmptyTitle`: verifies every loaded page has a non-empty `<title>` (WCAG 2.4.2).
  - `titleHasNoMarkup`: detects HTML markup in the `<title>`, which browsers show as is.
  - `noBrokenImages`: rejects visible loaded `<img>` elements with `naturalWidth === 0`.
  - `noServerErrorSubresources`: inspects `performance.getEntriesByType("resource")` and rejects AJAX calls and other same-origin subresources returning HTTP 5xx, with the same `/stats` exception as below.
  - `noBrokenSameOriginSubresources`: rejects same-origin subresources returning HTTP 404, or 4xx on static assets (`script`, `link`, `img`, `css`) and AJAX calls (`xmlhttprequest`, `fetch`), skipping `/stats` endpoints where the external API is absent locally/CI.
  - `noDuplicateForwardParams`: rejects URLs carrying duplicate `forward-controller` or `forward-action` query parameters.
  - `ajaxLoadersAlwaysSettle`: temporal property requiring visible DataTables/modal AJAX loaders to clear within `5` seconds.
  - `noOrphanModalBackdrop`: temporal property requiring `.modal-backdrop` overlays to clear within `3` seconds when no modal/dialog is open.
  - `noReflectedXssSignals`: rejects obvious reflected XSS DOM patterns (`img[onerror]`, `svg[onload]`, `body[onload]`, `iframe[src^="javascript:"]`, `a[href^="javascript:alert"]`).
  - `noInjectedProbeRendered`: rejects inert HTML probe markers (`[data-bombadil-probe]`) injected via form fields or search queries.
  - `noMissingAltImages` / `noInvalidFieldsWithoutDescribedBy`: always-on WCAG checks for missing image `alt` attributes and invalid form fields lacking `aria-describedby`.
  - `htmlHasLangAttribute`: verifies loaded pages declare a non-empty `lang` attribute on `<html>` (WCAG 3.1.1).
  - `collectA11yMetrics`: observational snapshot recording `unlabeledIconButtons`, `missingAltImages`, `emptyLinks`, `invalidFieldsWithoutDescribedBy`, and `missingMainHeading` without failing states (`PROFILE=a11y` turns `unlabeledIconButtons`, `emptyLinks`, and `missingMainHeading` into strict assertions). Links and buttons kept for the mouse only (`tabindex="-1"` inside `aria-hidden="true"`) are left out.
- **`helpers/manager-urls.ts` (included by all `manager-*` specs):**
  - `staysInManagerPrefix`: verifies `window.location.pathname` stays under `/dev/`.
  - `noDoubleManagerPrefix`: rejects `/dev/dev/` in `window.location.pathname`, `<a href>`, and `<form action>`.
  - `allInternalLinksHaveManagerPrefix`: audits every same-origin `<a href>` on each loaded page targeting a journal controller or numeric paper ID for the `/dev/` prefix (without needing to click each link).
  - `allInternalFormsHaveManagerPrefix`: audits every same-origin `<form action>` on each loaded page targeting a journal controller or numeric paper ID for the `/dev/` prefix.
  - `noLegacyJournalHostLinks`: rejects links/forms pointing back to the legacy non-manager journal host (e.g. `dev.episciences.org` while browsing `manager-dev.episciences.org`).
- **`helpers/authenticated-base.ts`:**
  - `staysAuthenticated`: verifies the browser is not redirected to `/user/login` (or `/dev/user/login` in manager mode).
  - `allAuthenticatedPostFormsHaveCsrf`: verifies visible submittable POST forms (excluding login/logout, the read-only `/administratepaper/invitereviewer` navigation form, the button switching an editorial page to edit mode, and the forms sent with XHR and the session token: `#post-orcid-author`, `/volume/saveeditors` and `/section/saveeditors`) carry a CSRF token or Zend hash hidden field.
- **Role isolation & active ACL probes (`helpers/role-isolation.ts`):**
  - Every isolation spec actively navigates to restricted routes using `createActiveAclProbeActions(...)` and verifies refusals with `createAclAwareHttpProperty(...)` (allows 403/404/405 only on restricted paths; 5xx always fail). `createRestrictedAccessProperty(...)` fails on a restricted path answering with any other status, whatever the text of the page. For anonymous visitors only, the login form displayed at the requested URL (HTTP 200) counts as a refusal.
  - `anonymous.ts`: `noAnonymousAdminAccess`.
  - `author-isolation.ts`: `noAdminPageAccess`, `noReviewerIdentityLeak` (usernames, emails and screen names of `e2e_reviewer` and `e2e_referee`).
  - `reviewer-isolation.ts`: `noAdminPageAccess`, `noOtherReviewerIdentityLeak` (same for `e2e_referee`).
  - `guest-editor-isolation.ts` / `copy-editor-isolation.ts`: `noJournalAdminPageAccess` (journal-wide config routes forbidden by `acl.ini`).
  - `secretary-isolation.ts` / `admin.ts`: `noEpiadminPageAccess` (`/doi/settings`, `/administratemailinglist/`, `/import/`).
- **Form value injection (`helpers/custom-actions.ts`, `helpers/form-injection.ts`):**
  - Injects benign QA payloads (`xss_probe`, `sql_syntax`, `boundary`, `unicode`, `empty`) into visible editable fields and DataTables search inputs across roles.
  - Default profile submits only `GET` forms: Enter in a field and clicks on submit buttons are blocked in `POST` forms. `PROFILE=forms` also submits non-destructive `POST` forms, with their submit button. It saves injected values (accounts, journal settings, volumes...) that nothing restores: use a disposable database and confirm with `DISPOSABLE_DB=1`. `make test-bombadil-forms` only restores the journal settings backed up by an earlier `app:e2e-seed`.

---

## 5. How to Add New Tests

### A. Add a New Property
Export one contract per property so Bombadil reports violations by export name. Keep helper constants and `extract(...)` cells unexported (top-level exports must only be properties or action generators).

Example: verify no internal route produces a double `/dev/dev/` prefix:

```typescript
import { always } from "@antithesishq/bombadil";
import { extract } from "@antithesishq/bombadil/browser";

const doublePrefixUrl = extract((state) =>
  state.window.location.pathname.includes("/dev/dev/")
    ? state.window.location.href
    : null,
);

// Path-based manager routing must never duplicate the journal prefix.
export const noDoubleManagerPrefix = always(
  () => doublePrefixUrl.current === null,
);
```

For liveness properties (e.g. a modal or loader eventually closes), always attach a deadline with `.within(...)`:

```typescript
import { always, eventually, now } from "@antithesishq/bombadil";
import { extract } from "@antithesishq/bombadil/browser";

const isLoading = extract(
  (state) => state.document.querySelector(".dataTables_processing:not([style*='none'])") !== null,
);

export const loaderAlwaysSettles = always(
  now(() => isLoading.current).implies(
    eventually(() => !isLoading.current).within(5, "seconds"),
  ),
);
```

### B. Add a New Specification File
Create a file under `tests/bombadil/specs/` (with `chmod 644`), using **explicit `.ts` extensions** on relative imports (required by Bombadil `0.9.0`):

```typescript
import { always } from "@antithesishq/bombadil";
import { extract } from "@antithesishq/bombadil/browser";

export * from "./anonymous.ts";

const hasHeading = extract(
  (state) => state.document.querySelectorAll("h1").length > 0,
);

export const pageHasMainHeading = always(() => hasHeading.current);
```

Run it immediately without changing any script:

```bash
make test-bombadil ROLE=anonymous SPEC=/specs/specs/my-spec.ts DURATION=1m
```

### C. Restrict or Filter Actions Safely
When customizing `defaultActions`, **never** write `export * from "@antithesishq/bombadil/browser/defaults"`, because that re-exports the unrestricted `defaultActions` alongside your filtered generator. Export the 4 default properties by name instead (see `tests/bombadil/specs/authenticated.ts`):

```typescript
import { defaultActions } from "@antithesishq/bombadil/browser/defaults";

export {
  noHttpErrorCodes,
  noUncaughtExceptions,
  noUnhandledPromiseRejections,
  noConsoleErrors,
} from "@antithesishq/bombadil/browser/defaults/properties";

export const safeActions = defaultActions.filter((action: unknown) => {
  if (!action || typeof action !== "object" || !("Click" in action)) {
    return true;
  }
  const fp = (action as { Click?: { fingerprint?: { href?: string } } }).Click
    ?.fingerprint;
  return !(fp?.href ?? "").toLowerCase().includes("/user/logout");
});
```

Verified camelCase fields on `action.Click.fingerprint`: `tag`, `testId`, `id`, `role`, `accessibleName`, `href`, `nameAttr`, `placeholder`, `inputType`, `textContent`, `structuralPath`.

### D. Add a New Role or Starting URL
To add a role already supported by `tests/e2e/helpers/login.js` (e.g. `admin`):
1. Add the role name to `validRoles` in `tests/bombadil/run.mjs`.
2. Add its starting URL in `defaultOriginForRole()` and its default spec in `defaultSpecForRole()`.
3. Create the matching spec under `tests/bombadil/specs/` (extending `./authenticated.ts`).
4. Add the role to the validation `case` statement in `.github/workflows/bombadil.yml` if it should also run on CI.

### Authoring Checklist & Pitfalls
- **Explicit `.ts` extensions:** always write `../helpers/common.ts` or `./authenticated.ts` (Bombadil `0.9.0` rejects extensionless relative imports).
- **Exports:** export only properties and action generators at the top level.
- **Thunks:** always read `.current` inside `always(() => ...)`, `now(() => ...)`, or `eventually(() => ...)`, never at module top level.
- **Pure, small extractors:** never click, type, or mutate the DOM inside `extract(...)`, and return small JSON-serializable values.
- **No Node.js APIs:** the spec runtime does not provide `fs`, `child_process`, or other Node built-ins; keep orchestration in `run.mjs`.
- **Session cookies:** Episciences prefixes the session cookie by journal code (`journal-<rvcode>`, e.g. `journal-dev`) and pairs it with `lang`. `run.mjs` forwards all cookies matching the target host automatically.
- **Permissions:** keep new code files `chmod 644`. The container runs with the uid and gid of the host user. Note that `bombadil browser shrink` writes shrunk traces with mode `0600`.
- **File safety:** do not weaken or delete a failing property just to turn a run green.

---

## 6. CI Integration (GitHub Actions)

`.github/workflows/bombadil.yml` runs asynchronously without blocking pull requests:
- **Triggers:**
  - pull requests targeting `preprod-epi-manager` or `main-epi-manager` (opened, synchronize, reopened, ready_for_review; ignores `docs/**`, `**/*.md`, drafts, and dependency bots), automatically running in `APP_MODE=manager` for `2m` per role (`PARALLELISM=2`) in warning-only mode (`fail_on_violation` forced to `false`);
  - weekly schedule (Mondays at 03:00 UTC, `5m` per role, `PARALLELISM=2`) and manual `workflow_dispatch`.
- **Inputs (`workflow_dispatch`):** `app_mode` (`journal` / `manager`), `roles` (comma-separated subset of `anonymous,author,reviewer,editor,guestEditor,copyEditor,secretary,admin`; defaults to `anonymous,author,editor,admin` on manager PRs and all 8 roles on the weekly schedule), `duration` (per role, default `5m`), and `fail_on_violation` (default `false`).
- **Environment:** reuses the isolated stack of `.github/workflows/e2e.yml` (PHP 8.3 built-in server, MySQL 8.4, Mailpit, Solr, simulated arXiv/HAL repositories, and `BLOCKED_REPOSITORY_HOSTS`). Runs `php scripts/console.php app:e2e-seed --reset` before exploring.
- **Execution:** uses `DOCKER_MODE=direct` (no `episciences-infrastructure` checkout required on CI runners). Exit code `1` fails the job immediately; exit code `2` logs a `::warning::` annotation and continues to the remaining roles unless `fail_on_violation` is `true`.
- **Reports & artifacts:** `tests/bombadil/summarize.mjs` writes a Markdown table of states, HTTP statuses, violations, and WCAG counts into `$GITHUB_STEP_SUMMARY`, and all `tmp/bombadil/*.bin` traces are uploaded as artifacts for 14 days so you can download and inspect them locally with `make test-bombadil-inspect`.

---

## 7. Troubleshooting

| Symptom | Cause | Fix |
| :--- | :--- | :--- |
| `Infrastructure Compose file not found` | `episciences-infrastructure` is not at `../episciences-infrastructure` | Pass `INFRA_DIR=/path/to/episciences-infrastructure` or run with `DOCKER_MODE=direct` |
| `Cannot resolve './authenticated'` | Missing file extension in a relative import | Add explicit `.ts` extension (`./authenticated.ts`) |
| `Executable doesn't exist at .../chrome-headless-shell-...` | Playwright browser revision differs from system Chromium | Handled automatically in `run.mjs` (falls back to `/bin/chromium`); or run `npx playwright install chromium` |
| `net::ERR_CERT_AUTHORITY_INVALID` | Self-signed Traefik cert without wrapper flag | Ensure `BOMBADIL_CHROMIUM_ARGS` includes `--ignore-certificate-errors` (default in `episciences-infrastructure`) |
| Large disk usage in `tmp/bombadil/` | Binary traces embed screenshots | Remove old traces with `rm -f tmp/bombadil/*.bin`, or pass `EXTRA_ARGS=--no-screenshots` |

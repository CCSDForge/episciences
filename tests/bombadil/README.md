# Property-based UI testing (Bombadil)

Autonomous property-based browser testing complementing the scripted Playwright E2E suite in `tests/e2e/`.

For the full developer guide (positioning, architecture, writing new properties/specs, troubleshooting), see [docs/bombadil-ui-testing.md](../../docs/bombadil-ui-testing.md).

Bombadil runs inside the shared on-demand Docker service defined in `episciences-infrastructure` (`antithesishq/bombadil:0.9.0`, `profiles: ["bombadil"]`). Because `@antithesishq/bombadil` is bundled inside that container image, it is intentionally **not** added to `package.json`.

## Prerequisites

1. `episciences-infrastructure` and the `episciences-gpl` Docker stack are running (`make up`).
2. `config/pwd.json` uses the local authentication adapter (`"EPISCIENCES": { "AUTH_ADAPTER_NAME": "MYSQL" }`) for authenticated roles.
3. E2E accounts exist in the journal (`e2e_author`, `e2e_reviewer`, `e2e_referee`, `e2e_editor`, `e2e_guest_editor`, `e2e_copyeditor`, `e2e_secretary`, `e2e_admin`, password `password123`). See `tests/e2e/README.md`.

## Commands

All `make test-bombadil*` commands automatically prepare the shared Bombadil container via `episciences-infrastructure` (`bombadil-prepare`).

```bash
# Shortcuts
make test-bombadil-anon
make test-bombadil-author
make test-bombadil-reviewer
make test-bombadil-editor
make test-bombadil-secretary
make test-bombadil-admin
make test-bombadil-all DURATION=3m
make test-bombadil-manager DURATION=3m
make test-bombadil-forms DISPOSABLE_DB=1 DURATION=3m   # disposable database only
make test-bombadil-a11y DURATION=3m
make test-bombadil-summary
make test-bombadil-clean

# Any role (defaults: DURATION=5m, RUN_LIMIT=60s, PARALLELISM=2)
make test-bombadil ROLE=guestEditor DURATION=5m
make test-bombadil ROLE=copyEditor DURATION=5m
make test-bombadil ROLE=secretary DURATION=5m
make test-bombadil ROLE=admin DURATION=5m

# Profiles: default (safe GET injection + active ACL probes), forms (POST submission, disposable database only), a11y (strict WCAG)
make test-bombadil ROLE=author PROFILE=forms DISPOSABLE_DB=1 DURATION=1m
make test-bombadil ROLE=admin PROFILE=a11y DURATION=1m

# Single test run instead of fuzzing
make test-bombadil MODE=test ROLE=anonymous DURATION=3m

# Override infrastructure repo location if needed
make test-bombadil INFRA_DIR=/path/to/episciences-infrastructure

# Inspect a trace in your browser at http://localhost:1073 (TRACE accepts filename or /work/filename)
make test-bombadil-inspect TRACE=out-anonymous-0.bin

# Shrink a failing trace (the session of the role in the trace name is opened; set ROLE for other names)
make test-bombadil-shrink TRACE=out-anonymous-0.bin \
  PROPERTY=noDuplicateForwardParams \
  SPEC=/specs/specs/anonymous.ts DURATION=45s
```

Traces are written to `tmp/bombadil/` (ignored by Git). Specifications in `tests/bombadil/` are mounted read-only at `/specs` inside the container.

## Exit codes

- `0`: completed with no property violation.
- `1`: CLI, compilation, or runtime error.
- `2`: at least one property violation was detected.

## Layout

```
tests/bombadil/
├── helpers/
│   ├── a11y-stats.ts                  Internal WCAG 2.1 AA DOM metrics extractor (not re-exported as a spec property)
│   ├── a11y-strict.ts                 Strict WCAG assertions enabled with PROFILE=a11y
│   ├── authenticated-actions.ts       Weighted authenticated action builder and destructive/stats filters
│   ├── authenticated-base.ts          Shared authenticated properties and CSRF allowlist
│   ├── common.ts                      Shared properties (PHP/ZF1/SQL/Solarium errors, deprecations, title, images, subresources/XHR, loaders, backdrops, XSS/probes, lang, always-on WCAG checks)
│   ├── custom-actions.ts              Self-contained browser actions (navigateTo, openDropdownMenu, injectFormValues)
│   ├── deep-navigation.ts             Weighted deep route, detail view, dropdown, and search probe generators + role path lists
│   ├── form-injection.ts              Safe GET and opt-in mutating POST form value injection generators
│   ├── manager-urls.ts                Manager-mode URL checks (prefix, no double prefix, internal links/forms, no legacy host leaks)
│   ├── post-submit-guard.ts           Detects the default actions that would submit a POST form (blocked outside PROFILE=forms)
│   ├── role-isolation.ts              Shared factories for restricted route access, ACL-aware HTTP status, active ACL probes, and hidden identity leak checks
│   └── subresource-failure.cjs        Tells the server errors (5xx) from the other failures of the subresources
├── specs/
│   ├── anonymous.ts                   Anonymous deep exploration + active ACL probes + safe form injection
│   ├── anonymous-a11y-strict.ts       Extends anonymous.ts with strict WCAG checks
│   ├── manager-mode.ts                Extends anonymous.ts with manager-urls.ts
│   ├── authenticated.ts               Editor spec (authenticated-base.ts + noHttpErrorCodes + deep navigation)
│   ├── manager-authenticated.ts       Extends authenticated.ts with manager-urls.ts
│   ├── a11y-strict.ts                 Authenticated strict WCAG profile (PROFILE=a11y)
│   ├── forms-mutate.ts                Authenticated mutating form injection profile (PROFILE=forms)
│   ├── manager-forms-mutate.ts        Extends forms-mutate.ts with manager-urls.ts
│   ├── admin.ts                       Admin/chief_editor deep exploration + epiadmin-only active ACL probes
│   ├── manager-admin.ts               Extends admin.ts with manager-urls.ts
│   ├── author-isolation.ts            Author deep exploration + active ACL probes + reviewer anonymity
│   ├── manager-author-isolation.ts    Extends author-isolation.ts with manager-urls.ts
│   ├── reviewer-isolation.ts          Reviewer deep exploration + active ACL probes + other reviewer anonymity
│   ├── manager-reviewer-isolation.ts  Extends reviewer-isolation.ts with manager-urls.ts
│   ├── guest-editor-isolation.ts      Guest editor deep exploration + active ACL probes on journal-wide admin routes
│   ├── manager-guest-editor-isolation.ts
│   ├── copy-editor-isolation.ts       Copy editor deep exploration + active ACL probes on journal-wide admin routes
│   ├── manager-copy-editor-isolation.ts
│   ├── secretary-isolation.ts         Secretary deep exploration + active ACL probes on epiadmin-only routes
│   └── manager-secretary-isolation.ts
├── run.mjs                            Orchestrator (cookie acquisition, profile routing, Docker invocation)
├── violation-items.cjs                What a violation is about: the distinct items listed in the summaries
├── summarize.mjs                      Reads binary traces and outputs Markdown summaries
└── README.md
```

## Notes

- Relative imports in Bombadil `0.9.0` specifications require explicit `.ts` extensions (`./anonymous.ts`, `../helpers/common.ts`).
- Do not use `export * from "@antithesishq/bombadil/browser/defaults"` in specifications that restrict `defaultActions`: export the default properties by name instead (see `specs/authenticated.ts`).
- Authenticated session cookies are prefixed by journal code (`journal-<rvcode>`, e.g. `journal-dev`) and passed alongside `lang`. Temporary Playwright session files are deleted immediately after cookie extraction, and cookie values are never printed.
- The container runs with the uid and gid of the host user, so the traces belong to you. Note that `bombadil browser shrink` creates shrunk traces with mode `0600`.
- `PROFILE=forms` saves injected values (accounts, journal settings, volumes...) that nothing restores: use a disposable database and confirm with `DISPOSABLE_DB=1`. `make test-bombadil-forms` only restores the journal settings backed up by an earlier `app:e2e-seed`.

## CI (GitHub Actions)

`.github/workflows/bombadil.yml` runs asynchronously on pull requests targeting `preprod-epi-manager` or `main-epi-manager` (`APP_MODE=manager`, `1m` per role, warning-only), weekly on Mondays at 03:00 UTC, and on manual `workflow_dispatch`, without blocking pull requests.

- Because `episciences-infrastructure` is not checked out on CI runners, the workflow sets `DOCKER_MODE=direct` so `tests/bombadil/run.mjs` runs `antithesishq/bombadil:0.9.0` directly with `--network=host` and `--shm-size=2g`.
- Over plain HTTP on CI, `run.mjs` automatically sets `BOMBADIL_CHROMIUM_ARGS=--unsafely-treat-insecure-origin-as-secure=<origin>` so Web Crypto (used by ALTCHA) keeps working in full Chromium.
- After the fuzz runs, `tests/bombadil/summarize.mjs` writes a Markdown table of states, HTTP statuses, violations, and WCAG observation counts to `$GITHUB_STEP_SUMMARY`, and all `.bin` traces are uploaded as artifacts for local inspection via `make test-bombadil-inspect`.
- You can test the standalone CI execution mode locally:
  ```bash
  DOCKER_MODE=direct ROLE=anonymous DURATION=30s node tests/bombadil/run.mjs
  DOCKER_MODE=direct OUT_DIR=tmp/bombadil node tests/bombadil/summarize.mjs
  ```

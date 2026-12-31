# Console Commands

All Episciences CLI commands are registered in `scripts/console.php` and run via:

```bash
php scripts/console.php <command> [options]
```

Use `--help` on any command to display its full usage:

```bash
php scripts/console.php <command> --help
```

---

## Quick Reference

| Command | Description |
|---------|-------------|
| [`app:generate-users`](#appgenerate-users) | Generate random test users |
| [`app:init-dev-users`](#appinit-dev-users) | Seed the dev journal with 30 predefined users |
| [`app:create-bot-user`](#appcreate-bot-user) | Create the `episciences-bot` service account |
| [`user:purge-expired-tokens`](#userpurge-expired-tokens) | Delete the expired account link tokens (designed for cron) |
| [`user:import-legacy-tokens`](#userimport-legacy-tokens) | One-off import of the still valid account links from the CAS token table |
| [`user:anonymize-su-logs`](#useranonymize-su-logs) | Anonymize IP addresses in `user_su_log` records older than retention threshold |
| [`users:normalize-affiliations`](#usersnormalize-affiliations) | Normalize legacy string-based `USER.affiliations` into `{label, rorId}` objects |
| [`journal:create`](#journalcreate) | Create a new journal by cloning settings, menu, pages and appearance from a template journal |
| [`journal:seed-demo`](#journalseed-demo) | Seed a journal with a small set of real demo submissions (volumes, sections, papers) for sandbox testing |
| [`enrichment:extract-biblio-refs`](#enrichmentextract-biblio-refs) | Pre-extract bibliographic references via the Biblioref API (designed for cron) |
| [`enrichment:citations`](#enrichmentcitations) | Enrich citation metadata from OpenCitations, OpenAlex, and Crossref |
| [`enrichment:creators`](#enrichmentcreators) | Enrich author ORCID data from OpenAIRE Research Graph and HAL |
| [`enrichment:licences`](#enrichmentlicences) | Enrich licence data from repository APIs |
| [`enrichment:links`](#enrichmentlinks) | Enrich dataset links from Scholexplorer (OpenAIRE) |
| [`enrichment:funding`](#enrichmentfunding) | Enrich funding data from OpenAIRE Research Graph and HAL |
| [`enrichment:classifications-jel`](#enrichmentclassifications-jel) | Enrich JEL classification codes from OpenAIRE Research Graph |
| [`enrichment:classifications-msc`](#enrichmentclassifications-msc) | Enrich MSC 2020 classification codes from zbMath Open API |
| [`enrichment:zb-reviews`](#enrichmentzb-reviews) | Discover and store zbMATH Open reviews |
| [`enrichment:clear-cache`](#enrichmentclear-cache) | Purge OpenAIRE and Scholexplorer PSR-6 cache pools |
| [`sitemap:generate`](#sitemapgenerate) | Generate a sitemap for a journal |
| [`website:regenerate-headers`](#websiteregenerate-headers) | Regenerate the journal header files from `WEBSITE_HEADER` |
| [`volume:merge-pdf`](#volumemerge-pdf) | Merge all volume PDFs for a journal |
| [`doaj:export-volumes`](#doajexport-volumes) | Create DOAJ XML exports for journal volumes |
| [`doaj:check-journals`](#doajcheck-journals) | Check journal indexing presence in DOAJ by ISSN |
| [`doi:manage`](#doimanage) | Manage DOI lifecycle (papers and proceedings volumes): assign, submit to Crossref, check status, update |
| [`zbjats:zip`](#zbjatszip) | Package PDF + zbJATS XML into a ZIP archive per volume |
| [`papers:update-document`](#papersupdate-document) | Update the `DOCUMENT` JSON column in `PAPERS` from `Paper::toJson()` |
| [`papers:clean-hal-descriptions`](#papersclean-hal-descriptions) | Strip HAL non-abstract `dc:description` markers from `PAPERS.RECORD` |
| [`papers:delete`](#papersdelete) | Delete paper versions of a journal, with their files and every related row |
| [`papers:backfill-licenses`](#papersbackfill-licenses) | Store the licence of the paper versions saved without one (one-off) |
| [`import:sections`](#importsections) | Import journal sections from a CSV file |
| [`import:volumes`](#importvolumes) | Import journal volumes from a CSV file |
| [`import:papers`](#importpapers) | Import or update papers from a CSV file |
| [`export:papers`](#exportpapers) | Export papers to a CSV file, in the same format `import:papers` reads |
| [`import:ref-pps`](#importref-pps) | Import PPS data from a CSV file into Solr |
| [`download:ref-pps`](#downloadref-pps) | Download the PPS CSV file from IRIT |
| [`stats:import-logs`](#statsimport-logs) | Parse Apache access logs and insert article visits into `STAT_TEMP` |
| [`stats:download-kpi`](#statsdownload-kpi) | Aggregate download KPIs for all published articles and write a JSON file |
| [`stats:update-robots-list`](#statsupdate-robots-list) | Download the COUNTER Robots list for bot detection |
| [`stats:process`](#statsprocess) | Process raw visit records from `STAT_TEMP` into `PAPER_STAT` |
| [`geoip:update`](#geoipupdate) | Download or update the GeoLite2-City.mmdb database |
| [`solr:index`](#solrindex) | Enqueue (or synchronously run) Solr re-indexing for one or more papers |
| [`solr:delete`](#solrdelete) | Enqueue (or synchronously run) a Solr deletion, by DOCID or by raw query |
| [`episciences:worker`](#episciencesworker) | Continuously consume one Messenger queue (`solr_index`, `next_revalidation` or `crossref_deposit`) |
| [`episciences:queue`](#episciencesqueue) | Inspect and manage one Messenger queue |
| [`next:revalidate-cache`](#nextrevalidate-cache) | Immediately trigger (or enqueue) Next.js cache revalidation for a journal and one or more tags |
| [`episciences:manuscript:probe`](#episciencesmanuscriptprobe) | Resolve and download the manuscript of a paper version, as it will be submitted to Turnitin (diagnostic) |
| [`tca:health`](#tcahealth) | Check the Turnitin (TCA) credentials and the features covered by the license |
| [`tca:webhook:register`](#tcawebhookregister) | Register the platform Turnitin webhook (idempotent) |
| [`tca:submit`](#tcasubmit) | Start a Turnitin similarity check of a paper version (billable) |
| [`tca:status`](#tcastatus) | Show the Turnitin checks of a paper version or a Turnitin submission |
| [`tca:retry`](#tcaretry) | Resume failed or stalled Turnitin checks at the step they stopped at |
| [`tca:check-pending`](#tcacheck-pending) | Poll Turnitin for the checks whose webhook did not arrive (cron) |
| [`tca:maintenance`](#tcamaintenance) | Turn the Turnitin maintenance mode (kill switch) on or off |
| [`tca:gdpr:purge`](#tcagdprpurge) | Erase the Turnitin checks of a paper version or of a user (GDPR) |
| [`tca:retention:purge`](#tcaretentionpurge) | Erase the Turnitin checks and webhook events past their retention period (cron) |
| [`notify:process-inbox`](#notifyprocess-inbox) | Process inbound COAR Notify notifications from repository inboxes (e.g. HAL) |
| [`translations:update`](#translationsupdate) | Update translation strings in a PHP array file from a YAML config |

---

## Development

### `app:generate-users`

Generates random test users using Faker. Intended for development environments only.

```bash
php scripts/console.php app:generate-users [options]
```

| Option | Default | Description |
|--------|---------|-------------|
| `--count` / `-c` | `5` | Number of users to generate |
| `--role` / `-r` | `member` | Role to assign: `member`, `editor`, `admin`, `chiefeditor` |
| `--password` / `-p` | `password123` | Fixed password for all generated users |
| `--rvcode` | `dev` | Journal code used to assign roles |

---

### `app:init-dev-users`

Seeds the dev journal (RVID 1) with 30 users: 1 chief editor, 2 administrators, 5 editors, and 22 members. Runs automatically during `make dev-setup`.

```bash
php scripts/console.php app:init-dev-users
```

---

### `app:create-bot-user`

Creates the `episciences-bot` service account with a predefined UID and credentials. Runs automatically during `make dev-setup`.

```bash
php scripts/console.php app:create-bot-user
```

---

## Users

Account activation, password reset and account setup links are stored in the `user_token` table (SHA-256 of the
link token only). Their lifetimes are set in `config/pwd.json`, `USER_TOKEN` section, in seconds:

| Key | Default | Link |
|-----|---------|------|
| `PASSWORD_RESET_TTL` | `3600` (1 hour) | Lost password |
| `ACCOUNT_ACTIVATION_TTL` | `604800` (7 days) | Activation of a self-registered account |
| `ACCOUNT_SETUP_TTL` | `1209600` (14 days) | First password of a reviewer account created by an editor |
| `EMAIL_CHANGE_TTL` | `86400` (1 day) | Confirmation of a new e-mail address, sent to that address, and cancellation link sent to the current address |

### `user:purge-expired-tokens`

Deletes the expired account link tokens. Expired tokens are already refused: the purge only keeps the table small.
Intended to run daily from cron.

```bash
php scripts/console.php user:purge-expired-tokens
```

---

### `user:import-legacy-tokens`

One-off, to run once right after creating the `user_token` table
(`src/mysql/2026-10-23-create-user-token-table.sql`): imports the links sent before, from the CAS table
`T_UTILISATEURS_TOKENS`, so that they keep working until they expire under the lifetimes above. Only the tokens of
Episciences accounts are imported; the CAS table is only read (it is shared with other applications).
A former password link cannot be told apart from an account setup link, so it gets the account setup lifetime.

```bash
php scripts/console.php user:import-legacy-tokens [--dry-run]
```

| Option | Description |
|--------|-------------|
| `--dry-run` | Count the tokens to import without writing anything |

---

### `user:anonymize-su-logs`

Anonymizes IP addresses in `user_su_log` records older than the retention threshold (default 365 days / 1 year).
Supports IPv4 (`/16` mask, e.g. `1.1.1.1` → `1.1.0.0`) and IPv6 (`/48` mask).

```bash
php scripts/console.php user:anonymize-su-logs [options]
```

| Option | Shortcut | Default | Description |
|--------|----------|---------|-------------|
| `--days` | `-d` | `365` | Retention threshold in days (positive integer) |

---

### `users:normalize-affiliations`

Normalizes legacy string-based `USER.affiliations` entries stored as raw `"Label #rorId"` strings back into canonical `{"label": ..., "rorId": ...}` JSON objects.

```bash
php scripts/console.php users:normalize-affiliations [options]
```

| Option | Default | Description |
|--------|---------|-------------|
| `--uid` | | Process only this user ID |
| `--buffer` | `500` | Number of users to process per page |
| `--dry-run` | | Report what would change without writing to the database |

---

## Journal Provisioning

### `journal:create`

Creates a new journal: inserts its `REVIEW` row (nothing else in the codebase does this —
`Episciences_Review::save()` only writes `REVIEW_SETTING`), clones settings/menu/pages/appearance
from an existing "template" journal, creates the `data/<rvcode>/` directory tree, and grants an
existing user the administrator role. Business logic lives in
`Episciences\Journal\Provisioning\{JournalSpec,ReviewRowWriter,SettingsCloner,DataDirectoryProvisioner,WebsiteCloner,ClonableWebsiteStyle,ClonableWebsiteHeader,PagesCloner,AdminRoleAssigner,Report,JournalCreator}`.

See [`docs/journal-provisioning.md`](journal-provisioning.md) for the full procedure, what is
cloned versus deliberately excluded, and the manual steps left after this command runs
(Apache vhost, DNS, Matomo, editorial identity).

```bash
php scripts/console.php journal:create [options]
```

Run with no options for an interactive wizard; every question also has a CLI option so the
command can be scripted with `--no-interaction`.

| Option | Default | Description |
|--------|---------|-------------|
| `--code` | — | New journal code (rvcode); required under `--no-interaction` |
| `--name` | — | New journal name; required under `--no-interaction` |
| `--subtitle` | `''` | New journal subtitle |
| `--template-rvcode` | — | Existing journal code to clone settings/menu/pages/appearance from; required under `--no-interaction` |
| `--admin-uid` | — | UID of the existing user to make administrator of the new journal; required under `--no-interaction` |
| `--piwikid` | `0` | Matomo (Piwik) site id — no Matomo API call is ever made |
| `--status` | `0` (disabled) | Initial status: `0` (disabled) or `1` (enabled) |
| `--new-front` | `no` | Serve through the new (Next.js) front-end: `yes` or `no` |
| `--reset-doi` | off | Reset cloned DOI settings to manual mode with an empty prefix |
| `--complete` | off | Finish provisioning an existing journal instead of refusing because its code already exists |
| `--dry-run` | off | Show the plan without writing anything |

Example:

```bash
php scripts/console.php journal:create \
  --code=sandbox1 --name='Sandbox Journal' --template-rvcode=dmtcs \
  --admin-uid=1 --reset-doi --no-interaction
```

---

### `journal:seed-demo`

Seeds a journal with a small set of real, fixed submissions (HAL, arXiv, Zenodo, BAOBAB) across
3 volumes and 3 sections, in submitted/accepted/published status only — for manually testing a
journal end-to-end without touching production data. A thin wrapper around the same import
machinery `import:papers` uses: volumes/sections are created on the fly from the CSV's titles,
and a second run updates the same papers instead of duplicating them. Business logic lives in
`Episciences\Journal\Demo\{DemoCsvRewriter,DemoSeeder}`.

```bash
php scripts/console.php journal:seed-demo [options]
```

| Option | Default | Description |
|--------|---------|-------------|
| `--rvcode` | — | Journal RVID or RVCODE to seed; required |
| `--uid` | — | UID to own all demo papers; required |
| `--csv-file` | `scripts/importSamples/demo-papers.csv` | Path to the demo CSV file (same format as `import:papers`) |
| `--force` | off | Allow seeding a journal whose status is enabled (production) |
| `--dry-run` | off | Simulate the seeding without writing to the database |

Refuses to run on an enabled (production) journal unless `--force` is given, to avoid injecting
demo content into a live journal by mistake.

Example:

```bash
php scripts/console.php journal:seed-demo --rvcode=sandbox1 --uid=1
```

---

## Enrichment

All enrichment commands accept `--dry-run` (preview changes without writing to the database) and most accept `--rvcode` to restrict processing to a single journal.

### `enrichment:extract-biblio-refs`

Pre-extracts bibliographic references for papers by calling the Biblioref `GET /api/extract` endpoint. The API runs GROBID on the paper's PDF and caches the result server-side; already-processed papers return immediately. Skips execution entirely when `EPISCIENCES_BIBLIOREF['ENABLE']` is false.

Designed to run as a cron job so that references are ready before users request them.

**Prerequisites:** configure `EPISCIENCES_BIBLIOREF` in `config/pwd.json`:

```json
"EPISCIENCES": {
  "BIBLIOREF": {
    "URL": "https://citations.episciences.org",
    "ENABLE": true,
    "SSL_VERIFY": true,
    "TOKEN": "your-bearer-token"
  }
}
```

```bash
php scripts/console.php enrichment:extract-biblio-refs [options]
```

| Option | Description |
|--------|-------------|
| `--docid <id>` | Process only this DOCID (ignores status filter) |
| `--rvcode <code>` | Restrict processing to one journal |
| `--dry-run` | Log what would be sent without calling the API |
| `--submitted` | Filter on `STATUS_SUBMITTED` papers (`0`) |
| `--ok-for-reviewing` | Filter on `STATUS_OK_FOR_REVIEWING` papers (`1`) |
| `--being-reviewed` | Filter on `STATUS_BEING_REVIEWED` papers (`2`) |
| `--accepted` | Filter on `STATUS_ACCEPTED` papers (`4`) |
| `--accepted-final-version` | Filter on `STATUS_ACCEPTED_FINAL_VERSION_SUBMITTED_WAITING_FOR_COPY_EDITORS_FORMATTING` papers (`28`) |
| `--ce-ready-to-publish` | Filter on `STATUS_CE_READY_TO_PUBLISH` papers (`23`) |
| `--approved-by-author` | Filter on `STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION` papers (`33`) |
| `--published` | Filter on `STATUS_PUBLISHED` papers (`16`). Never selected by default: one-off catch-up for imported papers or papers published before extraction existed |
| `--api-url <url>` | Override `EPISCIENCES_BIBLIOREF[URL]` at runtime (e.g. Docker-internal address) |

References only need to be extracted when a new DOCID is created (new submission or new version). By default (when no status option is specified), the command processes every status a new DOCID can be created with (`submitted`, `ok-for-reviewing`, `being-reviewed`, `accepted`, `accepted-final-version`, `ce-ready-to-publish`, `approved-by-author`). When one or more status options are provided, processing is restricted exclusively to those requested statuses. Published papers are only processed with `--published`. When `--docid` is given, no status filter is applied.

The command outputs a summary table at the end of execution showing the result and reference count for each DOCID. Papers already extracted are only listed with `-v`.

Each API call has a 360-second timeout (GROBID extraction can take several minutes). The command returns exit code 1 if any calls fail, so cron alerts fire on partial failures. Papers whose host is not allowed by the service (`Invalid URL`) or whose PDF contains no reference are reported as skipped and do not fail the run.

> **Technical documentation:** see [biblioref-extraction.md](biblioref-extraction.md) for full architecture and lifecycle details.

> **Docker note:** if the script runs inside a Docker container that cannot resolve the public hostname configured in `pwd.json`, use `--api-url` to point to the Docker-internal service address:
> ```bash
> php scripts/console.php enrichment:extract-biblio-refs \
>   --api-url=http://citations-php-fpm \
>   --being-reviewed
> ```

Recommended cron schedule: daily (e.g. every night at 00:30).

---

### `enrichment:citations`

Enriches citation metadata for all published papers by querying OpenCitations, OpenAlex, and Crossref.

```bash
php scripts/console.php enrichment:citations [options]
```

| Option | Description |
|--------|-------------|
| `--dry-run` | Preview changes without writing to the database |
| `--rvcode <code>` | Restrict processing to one journal |

---

### `enrichment:creators`

Enriches author ORCID identifiers from the OpenAIRE Research Graph and HAL TEI metadata.
Before the enrichment, the stored authors of each paper are synchronized with its repository
(the repository list and names win, the ORCID and affiliations already stored are kept, see
[Stored authors](./metadata-enrichment.md#stored-authors-and-versions)). With `--dry-run -v`, the
changes are listed without being written, with the ORCID conflicts and the stored ORCID or affiliations
that would not be kept. Only published papers with a DOI are processed, also with `--paperid`. The
command fails (exit code 1) when `PAPERS.DOCUMENT` could not be rebuilt for some papers whose authors were
updated: run `papers:update-document` for the docids it lists.

```bash
php scripts/console.php enrichment:creators [options]
```

| Option | Description |
|--------|-------------|
| `--doi <doi>` | Process a single paper by DOI |
| `--paperid <id>` | Process a single paper by paper ID |
| `--dry-run` | Preview changes without writing to the database |
| `--no-cache` | Bypass cache and fetch fresh data |
| `--rvcode <code>` | Restrict processing to one journal (ignored when `--doi` or `--paperid` is set) |

---

### `enrichment:licences`

Enriches licence data of the published papers by querying the source repository APIs
(HAL, arXiv, Zenodo, ARCHE, BAOBAB). The licence of the other repositories comes from the
metadata of the record, at submission or when the metadata of the paper are updated.
A licence chosen by the journal is never replaced.

```bash
php scripts/console.php enrichment:licences [options]
```

| Option | Description |
|--------|-------------|
| `--dry-run` | Preview changes without writing to the database |
| `--rvcode <code>` | Restrict processing to one journal |

A license saved by the journal is never replaced, nor the "No license" choice of the journal (raw license `NONE`). The HAL copyright notice ("Copyright - All rights reserved") is stored as returned by HAL, but read as no license.

---

### `enrichment:links`

Enriches dataset and software link metadata from Scholexplorer (OpenAIRE).

```bash
php scripts/console.php enrichment:links [options]
```

| Option | Description |
|--------|-------------|
| `--dry-run` | Preview changes without writing to the database |
| `--rvcode <code>` | Restrict processing to one journal |

---

### `enrichment:funding`

Enriches funding information from the OpenAIRE Research Graph and HAL metadata.

```bash
php scripts/console.php enrichment:funding [options]
```

| Option | Description |
|--------|-------------|
| `--doi <doi>` | Process a single paper by DOI |
| `--paperid <id>` | Process a single paper by paper ID |
| `--dry-run` | Preview changes without writing to the database |
| `--no-cache` | Bypass cache and fetch fresh data |
| `--rvcode <code>` | Restrict processing to one journal (ignored when `--doi` or `--paperid` is set) |

---

### `enrichment:classifications-jel`

Enriches JEL (Journal of Economic Literature) classification codes for economics papers from the OpenAIRE Research Graph.

```bash
php scripts/console.php enrichment:classifications-jel [options]
```

| Option | Description |
|--------|-------------|
| `--dry-run` | Preview changes without writing to the database |
| `--rvcode <code>` | Restrict processing to one journal |

---

### `enrichment:classifications-msc`

Enriches MSC 2020 (Mathematics Subject Classification) codes from the zbMath Open API.

```bash
php scripts/console.php enrichment:classifications-msc [options]
```

| Option | Description |
|--------|-------------|
| `--dry-run` | Preview changes without writing to the database |
| `--rvcode <code>` | Restrict processing to one journal |

---

### `enrichment:zb-reviews`

Discovers and stores zbMATH Open peer reviews for published papers.

```bash
php scripts/console.php enrichment:zb-reviews [options]
```

| Option | Description |
|--------|-------------|
| `--dry-run` | Preview changes without writing to the database |
| `--rvcode <code>` | Restrict processing to one journal |

---

### `enrichment:clear-cache`

Purges the OpenAIRE Research Graph and Scholexplorer PSR-6 cache pools without querying the API. Necessary after an API format migration (e.g. v1 → v3) because cache keys (`md5($doi)`) carry no version marker.

```bash
php scripts/console.php enrichment:clear-cache [options]
```

| Option | Description |
|--------|-------------|
| `--scholexplorer` | Also purge the Scholexplorer cache pools (`scholexplorerLinkData`, `scholexplorerAuthToken`) |
| `--all` | Purge every cache pool (OpenAIRE + Scholexplorer) |

---

## Sitemap

### `sitemap:generate`

Generates a sitemap XML file for one journal or for all active journals (STATUS = 1).
Exactly one of `--rvcode` or `--all` must be provided.

```bash
# One journal
php scripts/console.php sitemap:generate --rvcode=<code> [--pretty]

# All active journals
php scripts/console.php sitemap:generate --all [--pretty]
```

| Option | Description |
|--------|-------------|
| `--rvcode=<code>` | RV code of the journal to process — mutually exclusive with `--all` |
| `--all` | Process all active journals (STATUS = 1) — mutually exclusive with `--rvcode` |
| `--pretty` | Pretty-print the XML output |

---

## Website

### `website:regenerate-headers`

Rewrites `data/<code>/layout/header.<lang>.html` from the `WEBSITE_HEADER` table, for every interface
language of the journal. The layout serves these files as is and the web application only rewrites them when
a journal saves its header: run this command after a change to the header rendering (e.g. output escaping)
so that existing journals benefit from it.
Exactly one of `--rvcode` or `--all` must be provided.

```bash
# One journal
php scripts/console.php website:regenerate-headers --rvcode=<code> [--dry-run]

# Every journal of the REVIEW table, whatever its status
php scripts/console.php website:regenerate-headers --all [--dry-run]
```

| Option | Description |
|--------|-------------|
| `--rvcode=<code>` | RV code of the journal to process — mutually exclusive with `--all` |
| `--all` | Process every journal of the `REVIEW` table — mutually exclusive with `--rvcode` |
| `--protocol=<https\|http>` | Protocol of the journal URLs used for the logo images (default: `https`) |
| `--dry-run` | Report the files that would change without writing them |

Only existing files whose content changes are rewritten. A missing file is reported (`missing`) but not created,
since the layout shows no header for that language today. Files that are not generated from `WEBSITE_HEADER` are
never modified and are listed at the end of the run for a manual check:
- `orphan`: a header file exists but the journal has no `WEBSITE_HEADER` row;
- `stale`: a header file exists for a language the journal does not offer.

---

## Volumes

### `volume:merge-pdf`

Merges the PDFs of all papers in each volume for a given journal. Requires `pdfunite` to be installed.

```bash
php scripts/console.php volume:merge-pdf [options]
```

| Option | Description |
|--------|-------------|
| `--rvcode <code>` | Journal RV code, or `allJournals` |
| `--dry-run` | Simulate without downloading or merging PDFs |
| `--ignore-cache` | Bypass cache and force re-merge |
| `--remove-cache` | Clear the cache for the given RV code before processing |

---

## DOAJ

### `doaj:export-volumes`

Creates DOAJ-compliant XML export files for journal volumes.

```bash
php scripts/console.php doaj:export-volumes [options]
```

| Option | Description |
|--------|-------------|
| `--rvcode <code>` | Journal RV code, or `allJournals` |
| `--dry-run` | Simulate without writing files or updating cache |
| `--ignore-cache` | Bypass cache and force re-export |
| `--remove-cache` | Clear the cache for the given RV code before processing |

---

### `doaj:check-journals`

Queries the DOAJ public API with ISSNs stored in `REVIEW_SETTING` to check journal indexing presence in DOAJ, display the matching DOAJ records, and detect missing journals.

```bash
php scripts/console.php doaj:check-journals
```

---

## DOI Management

### `doi:manage`

Manages the DOI lifecycle for articles: assigns DOIs to accepted or published papers, submits deposits to the Crossref API, checks submission status, and updates metadata. With `--volumes`, registers and checks the DOIs of proceedings volumes. Replaces `scripts/getDoi.php`.

```bash
php scripts/console.php doi:manage [options]
```

| Option | Description |
|--------|-------------|
| `--all` | Process every active journal with pending DOIs; only with `--request` or `--check` |
| `--rvcode <code>` | Journal RV code |
| `--rvid <id>` | Journal RVID (integer) |
| `--paperid <id>` | Restrict `--update` or `--retry-failed` to a single paper ID; with `--update`, also re-sends a paper whose update is pending or was rejected |
| `--assign-accepted` | Assign DOIs to accepted papers |
| `--assign-published` | Assign DOIs to published papers |
| `--request` | Submit assigned DOIs to Crossref deposit API |
| `--check` | Check Crossref submission status |
| `--update` | Re-send metadata to Crossref for already-registered DOIs (free update) |
| `--retry-failed` | Re-send the deposits rejected by Crossref (`failed`, `update-failed`). Manual use only, never in a cron |
| `--force` | Skip the confirmation asked above 20 DOIs (`--request`, `--update`, `--retry-failed`); no effect with the other actions |
| `--volumes` | With `--request` or `--check` (and `--all`): handle the DOIs of proceedings volumes instead of papers |
| `--fetch-journals` | Deprecated, use `--all`: fetch active journals list from the API (removed once the legacy crons are gone); refused with any target, action, `--paperid` or `--volumes` |
| `--dry-run` | Simulate without writing; uses Crossref test API for `--request`/`--check`/`--update` |

Each call takes exactly one action and exactly one of `--all`, `--rvcode` and `--rvid`; `--paperid` is only accepted
with `--update` and `--retry-failed`, `--volumes` only with `--request` and `--check`. Inconsistent options are refused before any database connection, with a message
on stderr (also with `--quiet`).

Every deposit (`--request`, `--update`) goes through `Episciences\Crossref\DoiUpdater`: the Crossref XML is
generated locally at sending time, and the deposit is refused (nothing sent, DOI status unchanged) when the paper
does not meet the deposit rules (published version, DOI of the journal prefix, matching XML...). `--request` lists the
DOIs to register before sending them. The command exits with a failure code when a paper was not sent, or when a
deposit was sent but its DOI status could not be saved.

`--check` moves a deposit rejected by Crossref to `failed` (registration) or `update-failed` (metadata update) and
keeps the Crossref message in `doi_queue.last_error`; `--retry-failed` sends these deposits again once their cause is
fixed. A rejection is logged as an error (also with `--dry-run`, which writes nothing), and `--check` exits with a
failure code when a deposit was rejected or its status could not be read or saved; the other papers are checked anyway. See [DOI management workflow](doi-management-workflow.md).

#### Proceedings volumes (`--volumes`)

A DOI set in the volume form is queued in `doi_queue_volumes` with status `assigned`. From then on the form can no
longer change it (`assigned`, `requested`, `public`); only a `failed` DOI can be changed or removed again.

- `--request --volumes` claims the DOI (`assigned` -> `requested`, under the journal lock shared with the volume form,
  so that the form cannot change it meanwhile), checks it, then deposits the volume (conference and proceedings
  metadata, without its papers) as `{rvcode}-volume-{vid}.xml`. The XML is the one of `/volume/export/id/{vid}`.
  A DOI being edited in the form is skipped with a warning and sent on the next run.
- The deposit is refused (nothing sent, error logged, DOI set to `failed`) when the journal does not register its
  DOIs with Crossref or has them disabled, when the DOI is not a valid DOI of the journal's current prefix
  (`DoiDepositGuard::checkProceedingsDoi()`), or when the volume is not a proceedings or has no DOI, conference name or
  title. A failed upload (network, Crossref error) gives the DOI back (`assigned`) to be sent on the next run.
- `--check --volumes` sets the status to `public` once Crossref confirms the DOI. A deposit rejected by Crossref is
  logged as an error and becomes `failed`, like a refused deposit: the cron no longer sends it, the volume form unlocks the DOI and shows
  "Dépôt à reprendre", and saving the volume queues it again (`assigned`) for the next `--request --volumes`.
- A DOI claimed but unknown to Crossref (`unknown_submission`) one hour after its claim, for instance because the
  process stopped before the upload, is logged as an error and goes back to `assigned`, to be sent on the next run.
- Before the first deployment, apply `src/mysql/2026-12-02-alter-doi_queue_volumes-failed-status.sql`: it adds the
  `failed` status and sets aside the `assigned` rows written by the former volume form, so that the cron does not
  deposit them without a decision.

```bash
php scripts/console.php doi:manage --rvcode=<code> --request --volumes [--dry-run]
php scripts/console.php doi:manage --rvcode=<code> --check --volumes [--dry-run]
```

#### All journals (`--all`)

`--all` only processes the active journals that have DOIs waiting for the action: `assigned` for `--request`,
`requested` or `update-pending` for `--check`, on published papers; with `--volumes`, `assigned` for `--request` and
`requested` for `--check`, in `doi_queue_volumes`. It is refused with `--assign-*` (mass assignment),
`--update` (one-off operation) and `--retry-failed` (manual use only).

- Journals are processed in random order, in a single process. An exception on a journal is logged and the next
  journals are processed.
- A fatal PHP error (memory exhausted, `exit()` in a dependency) stops the process. The log line
  `Processing journal {rvcode}` written before each journal names the journal in cause; the random order keeps it from
  blocking the same journals at every run.
- Every line logged while a journal is processed carries its code in the `rvcode` extra field.
- An inactive journal that still has pending DOIs is skipped, with a `debug` line only (the cron runs every minute):
  handle its DOIs manually with `--rvcode`.
- `--all` refuses to run when the `RVCODE` environment variable is set: its journal constants would apply to every
  journal.
- No pending DOI: exit code `0` and a single info line in the log.

#### Confirmation above 20 DOIs

Above 20 DOIs, `--request`, `--update` and `--retry-failed` ask for a confirmation. Without a terminal
(`--no-interaction`, cron) the answer is no: the DOIs of this journal stay pending and a warning is logged at every run
until someone sends them:

```
{rvcode}: 25 DOIs pending, above the limit of 20. Run doi:manage --rvcode {rvcode} --request --force to send them.
```

#### One run per journal and action

Each journal is processed under a non-blocking lock per action
(`{CACHE_PATH_METADATA}{rvcode}/doi_manage_{action}.lock`), taken by every `doi:manage` process. A manual
`--rvcode X --request --force` and the `--all --request` cron therefore never send the same DOIs twice: the run that
finds the lock held logs a warning, skips the journal and exits with `1`.

#### Exit codes

- `0`: every journal processed, including when no journal had pending DOIs.
- `1`: invalid options, unknown journal, or at least one journal failed (journal locked by another run, exception, paper
  refused by `DoiUpdater`, deposit or volume rejected by Crossref, volume refused, status not fetched or not saved,
  confirmation refused above 20 DOIs). The failed journals and their cause are listed in a final `error` log line.

A paper refused by `DoiUpdater` (most often a DOI that must not be deposited) is a real problem, not noise: it is
logged as an error (`{rvcode}: N of M paper(s) were not sent to Crossref`, after the reason given by `DoiUpdater`) at
every run until the paper or its DOI is fixed, and keeps its `assigned` status. One error never stops the run: the
other papers of the journal and the other journals are processed; only the exit code reports it. An exception on a
paper or a volume (database error...) is handled the same way, and so is a proceedings volume refused or rejected by
Crossref.

#### Cron

```cron
# Register the assigned DOIs of all active journals (every minute)
* * * * * flock -n /var/lock/episciences_doi_request.lock /usr/bin/php /path/to/episciences/scripts/console.php doi:manage --all --request --no-interaction --quiet >> /path/to/episciences/logs/doi_request_cron.log 2>&1

# Check the Crossref status of the deposits of all active journals (every 5 minutes)
*/5 * * * * flock -n /var/lock/episciences_doi_check.lock /usr/bin/php /path/to/episciences/scripts/console.php doi:manage --all --check --no-interaction --quiet >> /path/to/episciences/logs/doi_check_cron.log 2>&1

# Register, then check, the proceedings volume DOIs of all active journals (every 5 minutes)
*/5 * * * * flock -n /var/lock/episciences_doi_volumes_request.lock /usr/bin/php /path/to/episciences/scripts/console.php doi:manage --all --request --volumes --no-interaction --quiet >> /path/to/episciences/logs/doi_volumes_cron.log 2>&1
*/5 * * * * flock -n /var/lock/episciences_doi_volumes_check.lock /usr/bin/php /path/to/episciences/scripts/console.php doi:manage --all --check --volumes --no-interaction --quiet >> /path/to/episciences/logs/doi_volumes_cron.log 2>&1
```

With `--quiet`, the reference log is `getDoi_YYYY-MM-DD.log`; the cron output file only receives what Monolog cannot
catch (fatal PHP errors, option errors).

---

## zbJATS

### `zbjats:zip`

Downloads the PDF and zbJATS XML for each paper in every volume, then packages them into a ZIP archive.

```bash
php scripts/console.php zbjats:zip [options]
```

| Option | Description |
|--------|-------------|
| `--rvid <id>` | RVID (integer) or comma-separated list of RVIDs to process |
| `--rvcode <code>` | RV code (string) or comma-separated list of RV codes to process |
| `--config <path>` | Path to INI file containing journal list (default: `scripts/zbjats/journals.ini`) |
| `--zip-prefix <prefix>` | Optional prefix for the ZIP filename (e.g. `2024_`) |
| `--dry-run` | Simulate without downloading files or writing the ZIP |
| `--remove-cache` | Clear the PDF/XML cache for the processed journal(s) |

When neither `--rvcode` nor `--rvid` is provided, the command automatically processes journals defined in `scripts/zbjats/journals.ini`.

---

## Export

### `export:papers`

Exports papers to a semicolon-separated CSV file, in the exact same 19-column format
`import:papers` reads — the intended workflow is to export, edit the file (e.g. to move papers to
another volume, change their status, or fix a DOI), then feed it back into `import:papers` to
apply the update. Business logic lives in
`Episciences\Paper\Export\Csv\{Filters,RowBuilder,PaperCsvExporter}`, reusing
`Episciences\Paper\Import\Row` as the shared CSV row DTO and
`Episciences\Paper\Import\ReviewResolver` for `--rvid`.

```bash
php scripts/console.php export:papers --rvid=<id> --csv-file=<path> [options]
```

| Option | Description |
|--------|-------------|
| `--rvid <id>` | Journal RVID (integer) or RVCODE — required, one journal per run |
| `--csv-file <path>` | Path to write the CSV file to — required |
| `--volume-id <id>` | Only export papers in this volume |
| `--section-id <id>` | Only export papers in this section |
| `--year <yyyy>` | Only export papers published in this year |
| `--docid <id>` | Only export this docid (repeatable) |
| `--identifier <id>` | Only export papers matching this archive identifier |
| `--version <n>` | Only export this version of `--identifier` (ignored without `--identifier`) |
| `--status <n>` | Only export papers with this status (repeatable) |
| `--repoid <id>` | Only export papers from this source repository |
| `--uid <id>` | Only export papers submitted by this user |
| `--sql-where <clause>` | Additional raw SQL `WHERE` clause on `PAPERS`. **Trusted input only** — passed as-is to the query, same escape hatch as `papers:update-document --sqlwhere` |
| `--limit <n>` | Maximum number of papers to export |

**CSV format**: identical to `import:papers` — see the column table above. `volume_id`/`section_id`
are exported alongside the human-readable `volume_title_*`/`section_title_*`/`volume_num`/
`volume_year` for readability, but on a later `import:papers` run the **id always wins**
(`VolumeSectionResolver` only falls back to the title columns when the id is empty) — editing the
title columns in the CSV has no effect unless the corresponding id column is also cleared.

Columns `PAPERID`, `RECORD`, `DOCUMENT`, `CONCEPT_IDENTIFIER`, `FLAG`, `PASSWORD`, `WHEN`,
`MODIFICATION_DATE` and `TYPE` are not part of the format (same as `import:papers`) — `RECORD`/
`DOCUMENT` in particular are regenerated by `import:papers` itself from the source repository, so
their absence from the CSV is expected.

> **Editors and already-published papers.** Re-importing a CSV whose `editors` column is filled
> for a paper that is already published re-triggers an assign *and* unassign
> (`Episciences\Paper\Import\PaperImporter::processEditors()`) — this is existing `import:papers`
> behavior, not a bug, but it does add log noise for every published paper in the file.

---

## Papers

### `papers:update-document`

Updates the `DOCUMENT` JSON column in the `PAPERS` table from `Paper::toJson()`. Replaces `scripts/UpdatePapersNewJsonFieldDocument.php`.

```bash
php scripts/console.php papers:update-document [options]
```

| Option | Default | Description |
|--------|---------|-------------|
| `--docid <id>` | | Process only this DOCID |
| `--sqlwhere <clause>` | | SQL `WHERE` clause to filter DOCIDs (trusted input only) |
| `--buffer <n>` | `500` | Number of papers to process per page |
| `--update-record` | | Refresh the `RECORD` column from repository before updating `DOCUMENT` |
| `--notify` | | Send COAR notifications after processing each paper |
| `--json` | | Output each paper JSON to stdout (one per line, compatible with jq) |
| `--dry-run` | | Build SQL queries without executing |

The papers to process are listed once, at the start: a filter on a column that the command updates (e.g. `--sqlwhere "DOCUMENT IS NULL"`) is safe. Papers added during the run are not processed.

---

### `papers:clean-hal-descriptions`

Strips HAL non-abstract `dc:description` markers from the `RECORD` XML column in `PAPERS` to keep legacy rows consistent with new ingestions. Can automatically update `PAPERS.DOCUMENT` and queue Solr re-indexing.

```bash
php scripts/console.php papers:clean-hal-descriptions [options]
```

| Option | Default | Description |
|--------|---------|-------------|
| `--docid <id>` | | Process only this DOCID |
| `--buffer <n>` | `500` | Number of papers to process per page |
| `--update-document` | | Regenerate `PAPERS.DOCUMENT` for modified papers via `papers:update-document` |
| `--no-reindex` | | Do not queue a Solr reindex for modified papers |
| `--dry-run` | | Report what would change without writing anything |

---

### `papers:delete`

Deletes paper versions of a journal, with their files and every related row (tables listed in `Episciences_PapersManager::VERSION_TABLES` and `PAPER_TABLES`). Replaces `scripts/DeletePaper.php`.

```bash
php scripts/console.php papers:delete --rvcode=<code> <docid>... [--dry-run]
```

| Argument / option | Default | Description |
|--------|---------|-------------|
| `docids` | | DOCIDs of the paper versions to delete, separated by spaces or commas; required |
| `--rvcode` | | Code of the journal the papers belong to; required |
| `--dry-run` | off | Check the papers without deleting anything |

Deleting cannot be undone: before deleting, the command asks to type `Yes delete I understand the consequences`.
Any other answer, or the non-interactive mode (`-n`), deletes nothing. `--dry-run` does not ask.

A paper of another journal, or a missing paper, is reported and skipped. Rows shared by every version of a
paper (authors, DOI queue, volume position, projects, conflicts of interest) are deleted with the last version
only. The deletion of a paper version is all or nothing: when it fails, nothing is deleted and the cause is
displayed. The command exits with a failure code if any paper version could not be deleted. Deletions and
failures are logged to `papers_delete-YYYY-MM-DD.log` in the log directory.

Example:

```bash
php scripts/console.php papers:delete --rvcode=dev 123 124 --dry-run
php scripts/console.php papers:delete --rvcode=dev 123,124
```

---

### `papers:backfill-licenses`

Stores the licence of the paper versions saved without any licence (no raw licence, no SPDX code), the way
a new version gets it ([#1578](https://github.com/CCSDForge/episciences/pull/1578)): from the repository licence
API (HAL, arXiv, Zenodo, ARCHE, BAOBAB), or, for a tmp version, copied from the previous version. The paper
versions saved before that change have no licence, and the journal is asked to set one before publication.
Run it once after the deployment.

```bash
php scripts/console.php papers:backfill-licenses [options]
```

| Option | Description |
|--------|-------------|
| `--dry-run` | List the paper versions to process, without calling the repositories nor writing |
| `--rvcode <code>` | Restrict processing to one journal |
| `--docid <id>` | Restrict processing to this DOCID; repeatable |

A licence chosen by the journal is never replaced: only the paper versions without any licence are selected, in the
enabled journals.
Obsolete, deleted, removed, refused and abandoned versions are left out, except the obsolete tmp versions: the
next tmp version copies their licence. Versions are processed oldest first, so that a tmp version finds the
licence of the previous version.

The paper versions of a repository without licence API are listed as `skipped`: their licence comes from the
metadata of the record. A version still without licence after the run (`still missing`) has no licence in its
repository: the journal can set it. A version reported as `all rights reserved` got the HAL copyright notice from
its repository, which grants no licence (the missing licence alert stays: the journal can set a licence or choose
"No license"), or, for a tmp version, the "No license" chosen by the journal for the previous version. Results are logged to `papers_backfill-licenses-YYYY-MM-DD.log` in the
log directory.

Example:

```bash
php scripts/console.php papers:backfill-licenses --rvcode=dev --dry-run
php scripts/console.php papers:backfill-licenses --docid 123 --docid 124
```

---

## Import

### `import:sections`

Imports journal sections from a semicolon-separated CSV file. Business logic lives in
`Episciences\Section\Import\{Row,Importer}`.

```bash
php scripts/console.php import:sections [options]
```

| Option | Description |
|--------|-------------|
| `--csv-file <path>` | Path to the CSV file containing sections data |
| `--dry-run` | Simulate the import without writing to the database |

**CSV format** (semicolon-separated, with header row):

| Column | Description |
|--------|-------------|
| `rvid` | Journal RVID (integer) — required on every row |
| `position` | Section position (integer); auto-incremented if empty |
| `title_fr` | French title — at least one of `title_fr` / `title_en` is required |
| `title_en` | English title |
| `description_fr` | French description (used only if `title_fr` is set) |
| `description_en` | English description (used only if `title_en` is set) |
| `status` | `1` = open (default), `0` = closed |

A row with a `position` that already exists for the journal is skipped. Example:
[`scripts/importSamples/sample-sections.csv`](../scripts/importSamples/sample-sections.csv).

---

### `import:volumes`

Imports journal volumes from a semicolon-separated CSV file. Business logic lives in
`Episciences\Volume\Import\{Row,Importer}`.

```bash
php scripts/console.php import:volumes [options]
```

| Option | Description |
|--------|-------------|
| `--rvid <id>` | Journal RVID (integer) |
| `--csv-file <path>` | Path to the CSV file containing volumes data |
| `--dry-run` | Simulate the import without writing to the database |

**CSV format** (semicolon-separated, with header row):

| Column | Description |
|--------|-------------|
| `position` | Volume position (integer); currently unused by the importer |
| `status` | Volume status flag |
| `current_issue` | `1` if this is the current issue, `0` otherwise |
| `special_issue` | `1` if this is a special issue, `0` otherwise |
| `bib_reference` | Bibliographic reference (optional) |
| `title_en` | English title — at least one of `title_en` / `title_fr` is required |
| `title_fr` | French title |
| `description_en` | English description (optional) |
| `description_fr` | French description (optional) |
| `num` | Volume number (optional) |
| `year` | Volume year (optional) |

Example: [`scripts/importSamples/sample-volumes.csv`](../scripts/importSamples/sample-volumes.csv).

---

### `import:papers`

Imports new papers or updates existing ones from a semicolon-separated CSV file. This
replaces the legacy interactive `scripts/update_papers.php` script — every parameter comes
from the CSV, there is no interactive prompt. Business logic lives in
`Episciences\Paper\Import\{Row,ReviewResolver,VolumeSectionResolver,PublicationDateResolver,PaperImporter}`.

```bash
php scripts/console.php import:papers [options]
```

| Option | Description |
|--------|-------------|
| `--csv-file <path>` | Path to the CSV file containing papers data |
| `--dry-run` | Simulate the import without writing to the database |

**CSV format** (semicolon-separated, with header row):

| Column | Description |
|--------|-------------|
| `identifier` | Paper external id (e.g. HAL id) — required |
| `repoid` | Source repository id (open archive) — required |
| `version` | Paper version |
| `status` | Paper status id (default: accepted) |
| `volume_id` | Existing volume id, reused as-is if set |
| `volume_title_fr` | French volume title — used to find or create a volume when `volume_id` is empty |
| `volume_title_en` | English volume title |
| `volume_num` | Volume number, used only when creating a volume |
| `volume_year` | Volume year, used only when creating a volume |
| `section_id` | Existing section id, reused as-is if set |
| `section_title_fr` | French section title — used to find or create a section when `section_id` is empty |
| `section_title_en` | English section title |
| `uid` | Contributor id (default: a randomly picked chief editor) |
| `publication_date` | Publication date |
| `editors` | Dash-separated (`-`) editor uids, e.g. `12-34` |
| `doi` | DOI |
| `docid` | Paper docid — matched against an existing paper to decide an update instead of an import |
| `rvid` | Journal RVID (numeric) **or** RVCODE (string) — required |
| `submission_date` | Submission date (default: now) |

A paper is imported if no existing paper matches it (by `identifier`+`version`, or by
`docid`) for the resolved journal, or updated otherwise.

A volume/section referenced only by title is looked up (case/whitespace-insensitive, across
both languages) among the journal's existing volumes/sections; the first match is reused,
otherwise a new one is created on the fly. Ids created this way are reused across later rows
of the same CSV that reference the same title.

> **One journal per run.** All rows in a CSV file must resolve to the same journal — RVID is
> a process-wide PHP constant, locked from the first valid row. A row referencing a different
> journal is rejected as a per-row error without aborting the rest of the import.

Example: [`scripts/importSamples/sample-papers.csv`](../scripts/importSamples/sample-papers.csv).

---

### `import:ref-pps`

Imports PPS data from a CSV file into the `ref_pps` Solr core.

```bash
php scripts/console.php import:ref-pps [csv-file]
```

| Argument | Default | Description |
|----------|---------|-------------|
| `csv-file` | `data/ref_pps/pps-current.csv` | Path to the CSV file to import |

---

### `download:ref-pps`

Downloads the PPS CSV file from IRIT. Includes a 48h limit check and keeps timestamped backups of previous versions.

```bash
php scripts/console.php download:ref-pps [options]
```

| Option | Description |
|--------|-------------|
| `--force` / `-f` | Force download even if the 48h limit is not reached |

---

## Statistics

### `stats:import-logs`

Parses Apache Combined Log Format access logs for one or all journals and bulk-inserts raw article
visits into `STAT_TEMP`. Supports plain and `.gz`-compressed log files. Duplicate runs are skipped
via the `STAT_PROCESSING_LOG` table (use `--force` to reprocess).

> **Prerequisite:** run `src/mysql/2025-08-24-stat-processing-log-table.sql` before the first use.
> See [docs/statistics-update-readme.md](./statistics-update-readme.md) for the full pipeline overview.

```bash
php scripts/console.php stats:import-logs [options]
```

| Option | Description |
|--------|-------------|
| `--rvcode <code>` | Journal to process — mutually exclusive with `--all` |
| `--all` | Process all journals with `is_new_front_switched = yes` |
| `--date <YYYY-MM-DD>` | Single day (default: yesterday) |
| `--month <YYYY-MM>` | Entire month |
| `--year <YYYY>` | Entire year |
| `--start-date <YYYY-MM-DD>` | Start of custom range (requires `--end-date`) |
| `--end-date <YYYY-MM-DD>` | End of custom range (requires `--start-date`) |
| `--force` | Reprocess dates already in `STAT_PROCESSING_LOG` |
| `--logs-path <path>` | Override the base Apache log directory (default: `../logs/httpd`) |

```bash
# Via Make (recommended)
make import-apache-logs rvcode=epiga              # yesterday's logs
make import-apache-logs all=1                     # all journals, yesterday
make import-apache-logs rvcode=epiga month=2025-06
make import-apache-logs rvcode=epiga start-date=2025-06-01 end-date=2025-06-30
make import-apache-logs rvcode=epiga force=1      # reprocess already-processed dates
```

Recommended cron schedule: daily at 01:00, before `stats:process`.

---

### `stats:download-kpi`

Aggregates download and page-view statistics for all published papers (those with a DOI and `STATUS = 16`) and writes the result to `data/kpi_downloads.json`. The output is keyed by journal `rvcode` and includes per-year breakdowns and per-country geographic data. See [docs/kpi-downloads-format.md](./kpi-downloads-format.md) for the full JSON schema.

```bash
php scripts/console.php stats:download-kpi [options]
```

| Option | Description |
|--------|-------------|
| `--output <path>` | Destination path for the JSON file (default: `data/kpi_downloads.json`) |
| `--rvcode <code>` | Restrict to one journal |
| `--pretty` | Pretty-print the JSON output |
| `--dry-run` | Print a summary without writing any file |

```bash
# Via Make (recommended)
make stats-download-kpi pretty=1           # all journals, pretty-printed
make stats-download-kpi rvcode=epiga       # one journal only
make stats-download-kpi output=/srv/kpi.json  # custom output path
make stats-download-kpi dry-run=1          # summary only, no file written
```

---

`stats:process` depends on two external data files that must be present before the first run:

| File | Provided by |
|------|-------------|
| `scripts/geoip/GeoLite2-City.mmdb` | [`geoip:update`](#geoipupdate) |
| `cache/counter-robots/COUNTER_Robots_list.txt` | [`stats:update-robots-list`](#statsupdate-robots-list) |

### `geoip:update`

Downloads and installs the [GeoLite2-City](https://dev.maxmind.com/geoip/geolite2-free-geolocation-data) database required by `stats:process` for IP geolocation. Verifies the SHA-256 checksum before installation and backs up the existing database with a timestamped suffix.

**Prerequisites:** a free MaxMind account — sign up at <https://www.maxmind.com/en/geolite2/signup>. Set your credentials in `config/pwd.json`:

```json
"GEO_IP": {
  "DATABASE_PATH": "/absolute/path/to/scripts/geoip/",
  "DATABASE": "GeoLite2-City.mmdb",
  "ACCOUNT_ID": "your_account_id",
  "LICENSE_KEY": "your_license_key",
  "DB_URL": "https://download.maxmind.com/geoip/databases/GeoLite2-City/download?suffix=tar.gz",
  "DB_SHA256": "https://download.maxmind.com/geoip/databases/GeoLite2-City/download?suffix=tar.gz.sha256"
}
```

```bash
php scripts/console.php geoip:update [options]
```

| Option | Description |
|--------|-------------|
| `--force` | Re-download even if the local database is already up to date |
| `--dry-run` | Show what would be done without writing any file |

```bash
# Via Make (recommended)
make update-geoip

# Force re-download
make update-geoip force=1
```

Recommended schedule: run monthly (MaxMind updates GeoLite2 on the first Tuesday of each month).

---

### `stats:update-robots-list`

Downloads the [COUNTER Robots list](https://github.com/atmire/COUNTER-Robots) and stores it locally so that `stats:process` can perform UA-based bot detection.

```bash
php scripts/console.php stats:update-robots-list [options]
```

| Option | Description |
|--------|-------------|
| `--force` | Re-download even if the local file is recent |
| `--dry-run` | Show what would be done without writing any file |

Recommended cron schedule: weekly (e.g. every Monday at 03:00).

---

### `stats:process`

Processes raw visit records from `STAT_TEMP` into the `PAPER_STAT` table. For each record it validates the IP, performs a GeoIP lookup, detects bots via the COUNTER Robots list, anonymizes the IP (255.255.0.0 mask), then inserts or increments the hit counter. Bot visits are discarded. Replaces the legacy `scripts/stat.php`.

```bash
php scripts/console.php stats:process [options]
```

| Option | Description |
|--------|-------------|
| `--date-s <yyyy-mm-dd>` | Process records up to this date (default: yesterday) |
| `--all` | Process **all** records regardless of date (mutually exclusive with `--date-s`) |
| `--dry-run` | Display each row's classification without writing to the database |
| `--no-dns` | Skip reverse-DNS lookup — the `DOMAIN` column is left empty but processing is much faster |

Recommended cron schedule: daily (e.g. every day at 02:00).

> **Performance note:** By default, the command performs a reverse-DNS lookup (`gethostbyaddr`) for each unique IP to populate the `DOMAIN` column. This call is blocking and can take 5–30 seconds per IP with no timeout. On datasets with many unique IPs (> a few hundred), this makes the command appear frozen. **Use `--no-dns` for large backfills or when domain data is not required.**
>
> ```bash
> # Recommended for backfills or large datasets
> php scripts/console.php stats:process --all --no-dns
>
> # Default (with DNS — suitable for small daily batches)
> php scripts/console.php stats:process
> ```

> **Note:** Run `stats:update-robots-list` at least once before the first execution of `stats:process`.

---

## Next.js Cache Revalidation

### `next:revalidate-cache`

Immediately sends a revalidation request for one or more cache tags to the Next.js frontend, bypassing the async queue by default — or enqueues them with `--queue` instead (symmetry with `solr:index`'s default-enqueue + `--sync`). Use the immediate form for urgent manual invalidation or smoke testing. Requires `NEXT_BASE_URL` and a valid token to be configured in `config/pwd.json` or `data/{rvcode}/config/pwd.json`.

See [docs/next-revalidation.md](./next-revalidation.md) for the full feature documentation (architecture, tag reference, worker setup, configuration).

```bash
php scripts/console.php next:revalidate-cache <rvcode> <tag> [<tag> ...]
php scripts/console.php next:revalidate-cache --queue <rvcode> <tag> [<tag> ...]
```

| Argument / option | Description |
|--------------------|-------------|
| `rvcode` | Journal code (e.g. `epijinfo`) |
| `tag` | One or more cache tags to invalidate (e.g. `article-42`, `news-epijinfo`, `volumes-epiga`) |
| `--queue` | Enqueue the tag(s) on the `next_revalidation` Messenger queue instead of POSTing immediately |

Exit code `0` if every tag succeeded (or was enqueued), `1` if any tag failed.

```bash
# Invalidate the news list for epijinfo
php scripts/console.php next:revalidate-cache epijinfo news-epijinfo

# Force-refresh the article list for epiga
php scripts/console.php next:revalidate-cache epiga articles-epiga

# Invalidate a specific article
php scripts/console.php next:revalidate-cache epijinfo article-1234

# Emergency broad invalidation, enqueued rather than blocking on N sequential POSTs
php scripts/console.php next:revalidate-cache --queue epijinfo articles articles-accepted sitemap
```

---

## Messenger queues

Three independent queues share the same generic Symfony Messenger + Doctrine
DBAL transport infrastructure (`library/Episciences/Messenger/*`), each with
its own `messenger_messages`/`messenger_failed` rows (scoped by the
`queue_name` column) and its own dispatch-failure table:

| Transport (`--transport=`) | Producer | Purpose | Failure table |
|---|---|---|---|
| `solr_index` | `Episciences\Solr\Indexing\Enqueue\SolrIndexing` | Index/delete a paper in Solr | `solr_enqueue_failures` |
| `next_revalidation` | `Episciences\Next\RevalidationService` | POST a Next.js `revalidateTag()` request | `next_revalidation_enqueue_failures` |
| `crossref_deposit` | `Episciences\Crossref\Enqueue\CrossrefDeposit` | Send a Crossref metadata update of a registered DOI (off unless `DOI.AUTO_UPDATE_ENABLED`, see [DOI management workflow](doi-management-workflow.md#automatic-metadata-updates)) | `crossref_deposit_enqueue_failures` |

Both are consumed and administered by the same two generic commands,
`episciences:worker` and `episciences:queue`, selected via `--transport`
(see `scripts/Messenger/TransportProfileRegistry.php`). This is the **only**
path for either kind of work — paper publication/deletion/import and every
Next.js-facing model hook all enqueue here; there is no synchronous fallback
and no legacy cron for either.

The Doctrine bridge filters every read (`get()`, `find()`, `getMessageCount()`)
by `queue_name`, so `--transport=solr_index` and `--transport=next_revalidation`
never see each other's rows even though they share the same tables — verify
this with `episciences:queue --transport=<name> --stats` on both while both
workers are running. One exception: `messenger_failed.id` is a single shared
sequence across every transport, so a `--retry=<id>` for the wrong transport
correctly answers "not found" rather than replaying the wrong queue's
message, but `--list-failed` ids will look non-contiguous per transport —
that's expected, not data loss.

Retries and failures are handled natively by Messenger instead of being
silently swallowed. Backoff differs by transport, tuned to how much a delayed
message is still worth:

| Transport | Retries | Backoff | Dead-letter after |
|---|---|---|---|
| `solr_index` | 5 | 5s, 15s, 45s, ... (×3, capped at 30min) | up to ~30min |
| `next_revalidation` | 4 | 1s, 4s, 16s, 60s (×4) | ~81s |
| `crossref_deposit` | 5 | 1min, 3min, 9min, 27min, 1h (×3, capped at 1h) | ~1h40 |

Each delay is randomised by ±10% (the default jitter of Messenger's
`MultiplierRetryStrategy`), so retries of messages that failed together do
not all hit Solr or Next.js at the same instant.

A failed message stays in `messenger_failed` until inspected or retried via
`episciences:queue --transport=<name>`.

**Both workers must run continuously, supervised** (a dedicated Docker
Compose service each, or one systemd unit instance per transport on bare
metal), **in every environment.** There is no synchronous fallback and no
periodic-cron alternative for either: if a worker isn't running, its enqueued
work is simply never processed, with no error visible anywhere else in the
app. See [Deploying the workers](#deploying-the-workers) below.

Before first use in an environment, set up each transport once (the second
call skips re-diffing the shared `messenger_messages`/`messenger_failed`
tables the first one already created — see `--setup` below):

```bash
php scripts/console.php episciences:queue --transport=solr_index --setup
php scripts/console.php episciences:queue --transport=next_revalidation --setup
php scripts/console.php episciences:queue --transport=crossref_deposit --setup
```

The `crossref_deposit` worker is only needed where automatic Crossref updates
are on (`DOI.AUTO_UPDATE_ENABLED`). It is not part of the Docker Compose stack,
so that a development environment never sends a deposit to Crossref; on a
server, enable `episciences-worker@crossref_deposit`. It refuses to start
without the Crossref credentials.

### Deploying the workers

**Docker Compose (this repo's own stack — dev, and any environment using this
`docker-compose.yml`):** two dedicated services, `worker-solr-index` and
`worker-next-revalidation`, run them, reusing the `php-fpm` image
(`docker-compose.yml`). They start with `make up` / `docker compose up -d`
like any other service — no manual step needed. `restart: always` covers
crash recovery, and `--time-limit=3600` (same bound as the systemd unit
below) makes each periodically recycle its process; `--memory-limit` differs
per service — `512M` for `worker-solr-index` (document building is heavier),
`256M` for `worker-next-revalidation` — unlike the systemd unit below, which
uses `512M` for both since it's a single template. Check with:

```bash
docker compose logs -f worker-solr-index worker-next-revalidation
docker compose exec -u www-data -w /var/www/htdocs php-fpm php scripts/console.php episciences:queue --transport=solr_index --stats
docker compose exec -u www-data -w /var/www/htdocs php-fpm php scripts/console.php episciences:queue --transport=next_revalidation --stats
```

A container does **not** run systemd as PID 1 (confirmed by
`systemctl status` failing with "not booted with systemd" inside `php-fpm`),
so nothing under `/etc/systemd/system` inside that container is ever started
automatically — this was the actual cause of a stuck queue after a container
rebuild: the systemd unit below is inert unless installed on a real
systemd-managed host.

**Bare-metal / VM without this Compose stack:** a ready-to-use systemd
*template* unit ships in the repo at
[`src/php-fpm/episciences-worker@.service`](../src/php-fpm/episciences-worker@.service)
(it's also baked into the `php-fpm` Docker image at
`/etc/systemd/system/episciences-worker@.service` at build time, so a
`docker cp episciences-php-fpm:/etc/systemd/system/episciences-worker@.service .`
against the image always gets the current version without checking out the
repo). Install it on each such server that must run these workers, then
enable one instance per transport (the `%i` in the unit becomes the
`--transport` value):

```bash
# Recommended: create a symlink to the repo's unit file so future git pulls
# update the definition automatically without manual file copying:
sudo ln -sf /var/www/htdocs/src/php-fpm/episciences-worker@.service /etc/systemd/system/episciences-worker@.service

# (Alternatively, copy it directly if preferred, or via docker cp from a running/built php-fpm image:
#  sudo cp "src/php-fpm/episciences-worker@.service" /etc/systemd/system/)

sudo systemctl daemon-reload
sudo systemctl enable --now episciences-worker@solr_index episciences-worker@next_revalidation

# Check status / logs
sudo systemctl status episciences-worker@solr_index episciences-worker@next_revalidation
sudo journalctl -u episciences-worker@solr_index -f
# (StandardOutput/StandardError are also appended to /var/www/logs/<transport>-worker.log)
```

Each instance runs as `www-data`, restarts automatically on crash
(`Restart=always`), and self-recycles hourly (`--time-limit=3600`) or past
512M memory (`--memory-limit=512M`) so `Restart=always` periodically refreshes
the process instead of a single PHP process running forever — edit
`ExecStart` in the unit file to change either bound (or override per-instance
with a `systemctl edit episciences-worker@next_revalidation` drop-in).
`WorkingDirectory` and `ExecStart` assume the app lives at `/var/www/htdocs`,
matching this repo's Docker/prod convention (`CNTR_APP_DIR` in the
`Makefile`); adjust both paths if a given server checks out the app
elsewhere.

`User`, `Group`, and `ReadWritePaths` assume the same account and filesystem
layout as the Docker image (`www-data`, `/var/www/logs`, `/var/www/data`,
`/var/www/cache`). If a given server uses a different user/group or
different paths, don't edit the symlinked file directly — use a drop-in
instead, so `git pull` still updates the rest of the unit:

```bash
sudo systemctl edit episciences-worker@.service
```

```ini
[Service]
User=<prod-user>
Group=<prod-group>
ReadWritePaths=
ReadWritePaths=/path/to/prod/logs /path/to/prod/data /path/to/prod/cache
```

The empty `ReadWritePaths=` line is required: it's a list directive, so a
drop-in appends to the base file's value by default — without resetting it
first, the unit ends up with both the container paths and the prod paths.

This drop-in can be laid down by a deployment tool instead of by hand — e.g.
a SaltStack state templating the same content from pillar data, one
`file.managed` per host/environment, followed by a `daemon-reload` and a
restart of the worker instances on change:

```yaml
episciences-worker-override:
  file.managed:
    - name: /etc/systemd/system/episciences-worker@.service.d/override.conf
    - makedirs: True
    - contents: |
        [Service]
        User={{ pillar['episciences']['worker_user'] }}
        Group={{ pillar['episciences']['worker_group'] }}
        ReadWritePaths=
        ReadWritePaths={{ pillar['episciences']['worker_logs'] }} {{ pillar['episciences']['worker_data'] }} {{ pillar['episciences']['worker_cache'] }}

episciences-worker-reload:
  module.run:
    - name: service.systemctl_reload
    - onchanges:
      - file: episciences-worker-override
```

(this state lives in the infra/Salt repo, not here — the point is only that
the values come from pillar, not hardcoded, keeping this repo's unit file
generic across environments.)

The unit only orders itself after `network-online.target`, not after a local
`mysql.service`/`mariadb.service` — the database can live on a different
host, where those unit names wouldn't exist anyway (and `After=` on a
nonexistent unit name is silently a no-op, not a startup failure). Actual
resilience to the database not being reachable yet comes from `Restart=always`
+ `RestartSec=5` below: if the worker starts before the remote database
accepts connections, it fails and gets retried every 5s until it succeeds.

When using a symlink, whenever the unit file is modified in git, you only need
to run:
`sudo systemctl daemon-reload && sudo systemctl restart episciences-worker@solr_index episciences-worker@next_revalidation`
to pick up the changes.

### `solr:index`

Enqueues (or synchronously runs) Solr re-indexing for one or more papers.

```bash
php scripts/console.php solr:index [options]
```

| Option | Description |
|--------|-------------|
| `--docid <id>` | Index only this DOCID |
| `--sqlwhere <clause>` | SQL `WHERE` clause to select DOCIDs (e.g. `'RVID = 42'`), always ANDed with `STATUS = 16` (published). **Trusted input only.** |
| `--file <path>` | Path to a file of DOCIDs, one per line |
| `--priority <n>` | Message priority (informational only — the Doctrine DBAL transport does not reorder by priority, unlike legacy `INDEX_QUEUE.PRIORITY`) |
| `--sync` | Build and send each document immediately instead of enqueuing it (bypasses Messenger entirely) |

`--docid`, `--sqlwhere` and `--file` are mutually exclusive; exactly one is required.

Only published papers (`STATUS = 16`) are ever indexed: `--sqlwhere` always ANDs
`STATUS = 16` onto the caller-supplied clause, and `IndexPaperMessageHandler`
re-checks status before building/sending the document — so a non-published
docid passed via `--docid` or `--file` is silently skipped rather than indexed.

---

### `solr:delete`

Enqueues (or synchronously runs) a Solr deletion, by DOCID or by raw query.

```bash
php scripts/console.php solr:delete [options]
```

| Option | Description |
|--------|-------------|
| `--docid <id>` | Delete this DOCID |
| `--query <query>` | Raw Solr delete query, e.g. `'docid:19'`. **Trusted input only.** |
| `--sync` | Run the deletion immediately instead of enqueuing it |

Exactly one of `--docid` or `--query` is required.

---

### `episciences:worker`

Continuously consumes one Messenger queue, selected by `--transport`. For
`solr_index`, index and delete messages share the same transport and are
routed to the correct handler automatically; there is no update/delete mode
flag. For `next_revalidation`, refuses to start if `NEXT_BASE_URL` is not
configured (see [docs/next-revalidation.md](./next-revalidation.md)).

```bash
php scripts/console.php episciences:worker --transport=<solr_index|next_revalidation> [options]
```

| Option | Description |
|--------|-------------|
| `--transport <name>` | **Required.** `solr_index` or `next_revalidation` |
| `--limit <n>` | Stop after processing this many messages |
| `--time-limit <seconds>` | Stop after this many seconds |
| `--memory-limit <size>` | Stop once memory usage exceeds this limit (e.g. `512M`) |

**Must run continuously under a process supervisor (systemd/supervisord),
one process per transport.** A periodic cron tick is not sufficient — this
is the only path either kind of work gets processed through, with no
synchronous fallback. Running one process per transport (rather than one
process alternating between both) means a slow Solr document build never
delays a Next.js revalidation POST.

---

### `episciences:queue`

Inspects and manages one Messenger queue, selected by `--transport` — a
minimal, hand-rolled equivalent of Symfony FrameworkBundle's
`messenger:failed:*` commands (this app has no bundle system to auto-register
them).

```bash
php scripts/console.php episciences:queue --transport=<solr_index|next_revalidation> [options]
```

| Option | Description |
|--------|-------------|
| `--transport <name>` | **Required.** `solr_index` or `next_revalidation` |
| `--stats` | Show pending and failed message counts |
| `--list-failed` | List failed messages (id, message class, exception, error) |
| `--retry <id>` | Retry the failed message with this id, synchronously, in this process |
| `--retry-all` | Retry the failed messages synchronously, in this process (at most `--limit`, default: 500) |
| `--setup` | Create the `messenger_messages`/`messenger_failed` tables and this transport's own dispatch-failure table if they don't exist yet (one-time, per environment *and per transport* — see above) |
| `--list-dispatch-failures` | List enqueue calls that failed even after their bounded producer-side retry — these never made it into `messenger_messages` at all, so they don't show up in `--list-failed` |
| `--retry-dispatch-failure <id>` | Re-attempt a recorded dispatch failure; removes it from the dispatch-failure table on success |
| `--limit <n>` | Limit for `--list-failed` / `--list-dispatch-failures` (default: 50) or `--retry-all` (default: 500) |

Exactly one of `--stats`, `--list-failed`, `--retry`, `--retry-all`, `--setup`,
`--list-dispatch-failures` or `--retry-dispatch-failure` is required, and
both it and `--transport` are validated before any bootstrap.

---

## Turnitin

### `episciences:manuscript:probe`

Resolves and downloads the manuscript of a paper version exactly as the Turnitin
similarity check will (`Episciences\Tca\Manuscript\RepositoryManuscriptSource`),
and prints its file name, size and MIME type. Use it to check that a repository
serves an analysable file before submitting anything to Turnitin.

The main file is always downloaded from the repository, never read from the local
backup copy (`data/{rvcode}/files/{docid}/documents/{docid}.pdf`), which may hold
another file of the paper or a previous version. For a dataset or software, the
repository holds the data or the code: the file checked is the latest data
descriptor uploaded to Episciences (`data/{rvcode}/files/{docid}/dd/`). A temporary
version is uploaded to Episciences too: its file is read from
`data/{rvcode}/files/{paperid}/tmp/`. Its only file is the manuscript; among
several files (the article and the answer to the reviewers, for instance), it is
the one designated in the *Files* panel of the paper (see the
[user guide](user-guide-main-file.en.md)). Temporary versions with several files
and no designated manuscript, datasets and software without data descriptor,
missing, removed or restricted files and files not downloaded within 15 minutes
give no manuscript: run with `-v` to print the reason. Run the command as the
web server user (`www-data`), which can write the log. The log is written to
`tca_manuscript-<date>.log`, the same file as the Turnitin integration.

```bash
php scripts/console.php episciences:manuscript:probe <docid> [--save=<path>] [-v]
```

| Option | Description |
|--------|-------------|
| `--save <path>` | Write the downloaded file to this path (refused if it already exists) |
| `-v` | Print every step of the resolution, including why no manuscript was found |

Exit codes: `0` a manuscript was found, `1` no analysable manuscript or the
repository failed (the message says whether a retry may succeed), `2` invalid
arguments.

### `tca:health`

Checks the Turnitin Core API credentials and what the license of the tenant covers.
Calls `GET /api/v1/features-enabled`, refreshes its 24-hour cache, then lists the
licensed search repositories and exclusion options. Turnitin silently ignores the
options a license does not cover instead of rejecting the request: the command
reports every configured option (the five search repositories and the default
exclusions `exclude_preprints`, `exclude_bibliography`, `exclude_quotes`,
`exclude_small_matches`) that the license does not cover, and checks that
`tenant.require_eula` is `false`, as agreed under Crossref Similarity Check.

The tenant URL, API key and webhook signing secret are read from the `TCA` section
of `config/pwd.json` (`BASE_URL`, `API_KEY`, `WEBHOOK_SECRET`). Every call is logged
to `tca-<date>.log`, with the API key, the signing secret and personal data masked.

```bash
php scripts/console.php tca:health
```

Exit codes: `0` the credentials are valid and every configured option is licensed,
`1` configuration error, Turnitin unreachable or refusing the key, EULA required, or
an option not covered by the license. Suitable for monitoring.

A check goes through `QUEUED → CREATING → CREATED → UPLOADED → REPORT_REQUESTED →
PDF_REQUESTED → COMPLETE`. `ERROR` (Turnitin could not process the file, or no
manuscript) and `PURGED` are final. `FAILED` (retries exhausted) and `STALLED` (no
progress at Turnitin within 48 hours) are blocked states, resumed with `tca:retry`.
The commands below are run by operators or by cron; the worker of the `tca` queue
(`episciences-worker@tca`) does the Turnitin calls of the checks.

Recommended cron entries:

```cron
*/10 * * * *  php scripts/console.php tca:check-pending
30 3 * * *    php scripts/console.php tca:retention:purge
```

### `tca:webhook:register`

Registers the platform callback URL at Turnitin, once (spec §4.6). Lists the
registered webhooks, then registers ours for `SUBMISSION_COMPLETE`,
`SIMILARITY_COMPLETE` and `PDF_STATUS` unless a webhook already has this URL. The
signing secret is `TCA.WEBHOOK_SECRET` of `config/pwd.json` (base64, e.g. the output
of `openssl rand -base64 32`). Turnitin never returns it: to change it, delete the
webhook in the Turnitin console, update `pwd.json` on every server, then run the
command again.

```bash
php scripts/console.php tca:webhook:register --url=https://www.episciences.org/tca/webhook [--dry-run]
```

The URL must be HTTPS and served by the portal (`POST /tca/webhook`).

### `tca:submit`

Starts a similarity check of a paper version: the same message as the button of the
editorial interface. **Each submission is billed**: the command asks for confirmation,
or takes `--force`. The paper author is the Turnitin owner; `--uid` is the editorial
user starting the check (Turnitin submitter). Refused while a check of the version is
running or blocked, in maintenance mode, and when the journal of the paper has not
switched the check on in its settings.

```bash
php scripts/console.php tca:submit <docid> --uid=<uid> [--force]
```

### `tca:status`

Shows the checks of a paper version (latest first), or the check of a Turnitin
submission id: state, blocked step and reason, scores, report PDF, dates. `--refresh`
asks Turnitin at once about the latest check: about the step it is waiting for, whose
answer is handled in the command so that the database is up to date when it ends, or
otherwise about its submission, shown without changing the check.

`ERROR` is final and `tca:retry` does not resume it. When the latest check of the version
ended in `ERROR`, the command says what to do: start a new check with `tca:submit` (new
submission, billable) when Turnitin failed to process the file, or nothing when the file
itself was refused. Each check ended in `ERROR` is also logged as a warning
(`Turnitin check ended in error`) in the TCA log.

```bash
php scripts/console.php tca:status <docid|submission_id> [--refresh]
```

### `tca:retry`

Resumes a check at the step it stopped at, without billing a new submission: the
manuscript download, creation or upload is queued again; a report or PDF is checked
at Turnitin at once. A check still `QUEUED` or `CREATED` (message lost, worker
stopped) is queued again.

A check blocked **during the creation** of its Turnitin submission, or left in
`CREATING` for more than 12 hours, may be billed already (`tca:status` shows a caution):
check the Turnitin console, then resume it with `--force`, which creates a new
submission. `--all-failed` never forces. `--dry-run` only applies to
`--all-failed`: with a DOCID it is refused, as the check would be resumed.

```bash
php scripts/console.php tca:retry <docid> [--force]
php scripts/console.php tca:retry --all-failed [--limit=50] [--dry-run]
```

Refused in maintenance mode.

### `tca:check-pending`

Polling backstop of the webhooks (spec §4.9), every 10 minutes by cron. A check
waiting for a webhook for 30 minutes is asked to Turnitin, then every 30 minutes; when
Turnitin has finished the step, the message the webhook would have triggered is
queued. After 48 hours without progress at Turnitin, the check is marked `STALLED`.
A step found finished without its webhook, while no webhook at all was received for 24
hours, logs a `CRITICAL` entry at each run: the webhooks do not reach the platform
(certificate, firewall, proxy). It is only a line of the TCA log: watch the log.
A transient Turnitin failure never stalls a check. Checks waiting for the worker
for more than 12 hours are logged (is the `tca` worker running?) but left as they are.
Does nothing in maintenance mode.
Runs never overlap: a run started while the previous one is still going stops at once
(MySQL lock `GET_LOCK`, named after the database, so shared by every host). Each check
is asked once, without the retries of the client: during a Turnitin outage, a run would
otherwise last longer than the 10 minutes between two runs. A check not answered is
asked again 30 minutes later.

```bash
php scripts/console.php tca:check-pending [--limit=200]
```

### `tca:maintenance`

Platform-wide kill switch, for a Turnitin maintenance or outage: no submission is
sent, `tca:submit`, `tca:retry` and `tca:gdpr:purge` refuse, polling and the retention
purge pause, and the worker
keeps every message in the queue until it is turned off. Without option, shows the
current state. The flag is a file of the application cache directory
(`CACHE_PATH_METADATA`): the web servers and the workers must share it, and the cache
must not be wiped while the mode is on.

```bash
php scripts/console.php tca:maintenance [--on|--off]
```

### `tca:gdpr:purge`

GDPR erasure (article 17) of the checks of a paper, every version included (`--docid`
of any of its versions), or of an author (`--uid`). Each Turnitin submission is
deleted for good (`DELETE ?hard=true`), then the report PDFs (of every report of the
check), the received webhook events and the scores. The check is kept as an audit trail
(`PURGED`): DOCID, PAPERID, journal, Turnitin ids and dates, without UID nor score;
it stays linked to the paper while the paper exists. With `--uid`, the user is also
removed from the checks they started as an editor, and the received webhook events of
those checks, whose payloads name the submitter, are deleted.

The purge works on the current state of each check, even when the worker is processing
it at the same time. Asks for confirmation, or takes `--force`; refused in maintenance
mode. Exit code `1` when:

- Turnitin could not delete a submission: that check is left untouched, run the command
  again;
- a check was being created, or was interrupted during the creation of its Turnitin
  submission: a billed submission holding the manuscript may exist at Turnitin with an
  unknown id. The command and the `tca` log name the check; find the submission in the
  Turnitin console (its metadata carry the DOCID) and delete it;
- Turnitin refused to delete a submission (HTTP 409, documented for a submission in
  error): the check is erased on the platform, and the `tca` log gives the submission id
  to delete in the Turnitin console;
- report files could not be deleted from the disk (permissions): the check is erased at
  Turnitin and in the database, but the erasure is not complete. The `tca` log gives the
  paths: delete them by hand, or fix the permissions and run the command again with
  `--docid`, which also takes the checks of the paper already purged and finishes them.

The TCA log (`tca-<date>.log`) is not rewritten: it keeps the UIDs and webhook payloads
of the checks for the retention period of the platform logs.

```bash
php scripts/console.php tca:gdpr:purge --docid=<docid> | --uid=<uid> [--force]
```

### `tca:retention:purge`

End of the retention periods (spec §4.10), daily by cron. Checks are erased as for a
GDPR request once their reference date is older than `--years` (5 by default). The
reference date depends on the current status of the paper: publication date if
published; date of the check if refused, abandoned, deleted, removed or no longer in
`PAPERS`; never for a paper still in the editorial process, nor for a published paper
without publication date. Webhook events older than
12 months are deleted. Does nothing in maintenance mode; exit code `1` when a Turnitin
submission could not be deleted (taken again by the next run).

```bash
php scripts/console.php tca:retention:purge [--dry-run] [--years=5] [--limit=500]
```

---

## Notifications

### `notify:process-inbox`

Processes inbound COAR Notify notifications from repository inboxes (e.g. HAL).
Aliases: `inbox:process`.

```bash
php scripts/console.php notify:process-inbox [options]
```

| Option | Shortcut | Default | Description |
|--------|----------|---------|-------------|
| `--dry-run` | | | Simulate processing without writing to the database or dispatching notification emails |
| `--delNotifs` | `-d` | | Delete successfully processed notifications from the inbox table |
| `--limit` | `-l` | `1000` | Maximum number of inbound notifications to fetch and process |
| `--notification-id` | | | Process only this specific notification ID (UUID) — useful for debugging issues |

**Logs:** Output is written to `logs/inboxNotifications_YYYY-MM-DD.log` and printed to stdout.

---

## Translations

### `translations:update`

Updates translation strings in a PHP array file based on a YAML configuration file. Replaces `scripts/translationUpdater.php`.

```bash
php scripts/console.php translations:update --config=<path> [options]
```

| Option | Description |
|--------|-------------|
| `--config <path>` | **Required.** Path to YAML configuration file (defines `inputFile`, `outputFile`, `search`, `replace`) |
| `--force` | Overwrite destination file without prompting |
| `--case-sensitive` | Case-sensitive search (default is case-insensitive) |
| `--log <path>` | Optional path to a log file |

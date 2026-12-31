# End-to-end tests (Playwright)

The suite drives the application in a real browser, against the docker-compose development stack
(`https://dev.episciences.org`), or against the PHP built-in server on CI.

## Prerequisites

1. The docker-compose stack is running (`make up`), including Mailpit.
2. `config/pwd.json` uses the local authentication adapter and has the HMAC secrets (both are set
   in `config/dist-dev.pwd.json`):
   ```json
   "EPISCIENCES": { "AUTH_ADAPTER_NAME": "MYSQL" },
   "REVIEWER_INVITATION": { "HMAC_SECRET": "..." },
   "UPLOADED_FILE": { "HMAC_SECRET": "..." }
   ```
   With the CAS adapter, the login form is on the CAS server, where the E2E accounts do not exist.
   Without `UPLOADED_FILE.HMAC_SECRET`, every file upload is refused.
3. `dev.episciences.org` and `mailpit.episciences.org` resolve to the stack (`/etc/hosts`).
4. The PHP container can reach arXiv and HAL: locally, papers are fetched from the real repositories
   (the CI uses simulated ones, see [Simulated repositories](#simulated-repositories)).

## Running

```bash
yarn test:e2e                                    # whole suite
npx playwright test tests/e2e/specs/07-review/   # one directory
npx playwright test -g "minor revision"          # by test title
yarn test:e2e:ui                                 # interactive mode
yarn test:e2e:report                             # last HTML report
yarn lint:e2e                                    # ESLint with eslint-plugin-playwright, run by the CI
yarn test:e2e:network                            # recorded arXiv and HAL answers against the real ones
                                                 # (also make test-e2e-network)
```

Before the tests, `global-setup.js` runs `php scripts/console.php app:e2e-seed --reset`:

- it creates (or resets) the E2E accounts, all with the password `password123`:
  `e2e_author`, `e2e_reviewer`, `e2e_referee` (second reviewer), `e2e_editor`, `e2e_guest_editor`, `e2e_copyeditor`,
  `e2e_secretary`, `e2e_admin` (administrator and editor in chief);
- it removes what previous runs left in the journal: every paper of `e2e_author`, then every volume
  and section whose English title starts with `E2E `, with the rating grid of each removed volume.
  Nothing else is touched;
- it sets the journal settings the suite relies on: one completed review at least before a paper can
  be accepted, published or sent back for revision (`requiredReviewers`). The specs have the paper
  reviewed first (`completeReview()` in `helpers/editorial-workflow.js`). Reviewers can send
  messages to authors (`reviewersCanCommentArticles`), and the conflict of interest declaration
  (`isCoiEnabled`) follows `E2E_COI`. The initial settings are restored after the run.

Environment variables:

| Variable        | Default                                                           | Purpose                                           |
|-----------------|-------------------------------------------------------------------|---------------------------------------------------|
| `BASE_URL`      | `https://dev.episciences.org/`                                    | Journal under test                                |
| `APP_MODE`      | -                                                                 | `manager` for the `*-epi-manager` branches (default `BASE_URL`: `https://manager-dev.episciences.org/dev/`) |
| `E2E_RVCODE`    | `dev`                                                             | Code of the journal under test (seed, reminders)  |
| `MAILPIT_URL`   | `https://mailpit.episciences.org`                                 | Mailpit API                                       |
| `E2E_PHP_EXEC`  | `docker exec -u www-data -w /var/www/htdocs episciences-php-fpm php` | Runs the PHP scripts (seed, mail queue)        |
| `E2E_SKIP_SEED` | -                                                                 | `1` to skip the seed and reset                    |
| `E2E_COI`       | -                                                                 | `1` to run with the conflict of interest declaration enabled |

PHP scripts run as `www-data`: run as root, they would leave cache files the web server cannot
write anymore (`Failed saving metadata to metadataCache` notices).

### Manager mode (`*-epi-manager` branches)

On the `main-epi-manager` and `preprod-epi-manager` branches, a journal is served under its code
(`https://manager-dev.episciences.org/dev/paper/view/...`) instead of its own host name. The same
suite runs in both modes; on a `*-epi-manager` checkout:

```bash
APP_MODE=manager yarn test:e2e
```

The journal must be switched to the new front-end, otherwise its code is not read from the URL:
`UPDATE REVIEW SET is_new_front_switched = 'yes' WHERE CODE = 'dev';`. The `manager-dev`
virtual host (`src/apache/vhost.conf`) has no `RVCODE`, which would disable the prefix.

## Layout

```
tests/e2e/
├── *.spec.js                  anonymous pages (home, browse, search, login guard...)
├── specs/
│   ├── 01-auth/               access of each role
│   ├── 02-volumes/            volume CRUD and reordering
│   ├── 03-sections/           section CRUD and reordering
│   ├── 04-paper-sorting/      paper list sorting, filtering and paging
│   ├── 05-comments/           comment attachment deletion security
│   ├── 06-submission/         submission from arXiv
│   ├── 07-review/             reviewer invitation by email, acceptance (also by the editor on behalf
│   │                          of the reviewer), review with a volume grid
│   ├── 08-editorial-decisions/ acceptance, rejection
│   ├── 09-revisions/          minor revision with a new version, major revision answered as is
│   ├── 10-publication/        publication in a volume, copy editing by the author
│   ├── 11-journal-configuration/ rating grid lifecycle, journal settings
│   ├── 12-conflict-of-interest/ declaration of conflicts of interest (one test per E2E_COI mode)
│   ├── 12-mail-recipients/    recipients search of the mail forms, anonymity of the reviewers in the status modals
│   ├── 13-mail-history/       mail history sorting, unexpected sort directions
│   ├── 14-paper-management/   paper management endpoints, by role
│   └── 15-repository-fixtures/ recorded arXiv and HAL answers: comparison checks, @network tests
├── fixtures/
│   ├── e2e-fixtures.js        logged-in page per role (authorPage, reviewerPage, refereePage, editorPage,
│   │                          guestEditorPage, copyEditorPage, secretaryPage, adminPage) and the mailpit client
│   ├── files/minimal.pdf      file uploaded by the tests
│   └── repositories/          recorded arXiv and HAL answers, one file per document and metadata format
├── helpers/
│   ├── editorial-workflow.js  submit, assign an editor, decide, invite, create a volume or a grid...
│   │                          through the UI
│   ├── mailpit-client.js      waits for an email, extracts its links
│   ├── xhr.js                 sends a request the way the page scripts do (session, XHR header, request token)
│   ├── app-cli.js             runs the PHP scripts (seed and reset, mail queue)
│   ├── app-url.js             base URL of both URL modes, toAppPath() for links read in emails or pages
│   ├── datatables.js          sorts a server-side DataTables table and reads its cells from the server answer
│   ├── modal.js               waits for the shared modal to be fully opened, before typing in it
│   └── login.js               logs in through the login form
├── mock-repositories/
│   ├── repositories.js        simulated repositories, documents and metadata formats to record
│   ├── server.js              OAI-PMH server answering from the recorded answers (CI)
│   ├── record-fixtures.js     records and checks the answers
│   └── key-fields.js          fields of an answer the application reads, for the @network comparison
└── global-setup.js
```

## Writing tests

- **One session per worker.** Each worker logs in once per role (`.auth/<role>-worker-<n>.json`).
  Flash messages and one-time form tokens live in the PHP session: two tests sharing a session would
  consume each other's confirmation messages.
- **Each workflow test owns its data.** A test submits its own arXiv preprint (one preprint can be
  submitted only once to a journal, so every spec uses a different identifier) and creates its own
  volumes and grids, titled `E2E ...` so that the next run removes them. Never rely on existing
  papers, volumes or document ids of the journal: they do not exist on CI.
- **Never publish a paper submitted from HAL.** Submitting from HAL only reads HAL, but publishing
  the paper sends a COAR Notify announcement to the HAL inbox (`NOTIFY_TARGET_HAL.INBOX`). On the CI,
  this inbox is a placeholder (`config/dist-pwd.json`); locally, it must never be the production inbox
  of HAL.
- **A new arXiv or HAL document needs a recorded answer.** The CI only answers the documents listed
  in `mock-repositories/repositories.js`: see [Simulated repositories](#simulated-repositories).
- **Emails.** The application queues emails on disk; `mailpit.waitForEmail()` flushes the queue
  (`scripts/send_mails.php`) before each search. Tests share the mailbox: never empty it, match on
  something only your test can match, such as the paper id that every paper email subject contains
  (`dev #123 - ...`).
- **A workflow is one test**, split with `test.step()`: its steps depend on each other. There is no
  retry, as a failed workflow cannot run again on the same data until the next reset.
- **Assert, do not guard.** Do not wrap actions in `if (await locator.isVisible())`: a test that
  silently skips its actions passes for the wrong reason. Conditions are only legitimate for journal
  settings (for instance the data descriptor some journals require at submission). `yarn lint:e2e`
  flags conditional assertions, fixed waits and `networkidle`.
- **Conflict of interest.** Every test must pass with `E2E_COI=1` and without it. With the
  declaration enabled, the editorial team is sent to `/coi/report` before managing a paper:
  `openPaperManagement()` answers "no conflict" itself, so always open the management page through it.
- **Rating comments.** Fill the criterion comments with `fillRatingComments()`: the rating page also
  holds the TinyMCE editor of the message to the author.
- **TinyMCE editors.** Some buttons are only enabled by an `input` event of the editor: type into
  its iframe (`frameLocator('#<id>_ifr').locator('body')`) rather than calling `setContent()`.

- **Relative URLs only.** Navigate with paths relative to the base URL (`page.goto('paper/view')`,
  never `'/paper/view'`), and turn the links read in emails or in the page (`href`) into such paths
  with `toAppPath()` (`helpers/app-url.js`): the manager mode serves the journal under `/dev/`.
  `yarn lint:e2e` rejects absolute paths in `goto()` / `request.get()`. Match URLs with unanchored
  patterns (`toHaveURL(/paper\/ratings/)`).

## Simulated repositories

The application fetches the papers from arXiv and HAL over OAI-PMH, from the base URL of the
repository (`metadata_sources.base_url`). These requests are sent by the PHP server, out of reach of
`page.route()`. The real arXiv may take minutes to answer a record missing from its cache: on the CI,
the repositories are simulated by `mock-repositories/server.js`, which answers from the recorded
answers of `fixtures/repositories/`. It also simulates the HAL search API
(`metadata_sources.api_url`), which the application asks for the citation of the HAL documents
linked to a submitted paper.

Only arXiv and HAL are simulated, and only arXiv, HAL and DataCite are blocked on the CI: a spec
submitting from another repository (Zenodo, bioRxiv...) would query it for real, unnoticed.
Simulating it first needs its URLs to be read from `metadata_sources`, as some are constants in the
code (e.g. `Zenodo\Hooks::API_RECORDS_URL`), then recorded answers of its API.

### On the CI

`.github/workflows/e2e.yml`:

1. points `metadata_sources.base_url` to the simulated repositories (`http://127.0.0.1:8090/arxiv`,
   `http://127.0.0.1:8090/hal/`), the HAL `api_url` to `http://127.0.0.1:8090/hal-api`, and disables the DataCite fallback of the arXiv submission
   (`EPISCIENCES.ARXIV_DATACITE_FALLBACK = false`);
2. maps `oaipmh.arxiv.org`, `arxiv.org`, `api.archives-ouvertes.fr`, `hal.science`,
   `api.datacite.org`... to `127.0.0.2` in `/etc/hosts` (`BLOCKED_REPOSITORY_HOSTS`): a request to a
   real repository fails at once instead of depending on it;
3. checks the recorded answers (`record-fixtures.js --check`) and starts the server;
4. after the tests, prints a summary of the requests received (count, repository, HTTP method,
   OAI-PMH verb, identifier, metadata format, answer), and fails if a request was not answered from a
   recorded answer:
   - `MISSING tests/e2e/fixtures/repositories/...`: a document or format without a recorded answer,
     see below;
   - `UNSUPPORTED VERB`, `BAD ARGUMENT`, `UNEXPECTED QUERY`, `-> 404`: a request the server does not
     simulate (only `GET`, `GetRecord` with an identifier of the repository and a metadata format, and
     the HAL search of a document by its identifier are).
5. warns, without failing, when the web server or application logs name a blocked server: such a
   request never reaches the simulated repositories, and the application may only report it with a
   notice (e.g. the HAL search API, which lists the versions of a paper, returns no version).

**Known limitation: arXiv licences.** When an arXiv paper is saved, the application reads its licence
from DataCite (`10.48550/arXiv.<id>`), at a URL written in the code
(`Episciences_Paper_LicenceManager::DATACITE_DOI_API`), not in `metadata_sources`. This request goes to
the blocked `api.datacite.org` and fails: on the CI, the arXiv papers are stored without a licence, and
step 5 lists `api.datacite.org` on every run. No spec checks the licence of an arXiv paper. Simulating
DataCite first needs its URL to be read from `metadata_sources`, like the other repositories.

As the answers come at once, the fetch of a document waits 15 seconds and is not retried on the CI
(`REPOSITORY_TIMEOUT` and `REPOSITORY_FETCH_ATTEMPTS` in `helpers/editorial-workflow.js`); locally,
it waits 60 seconds and is tried 3 times.

The tests tagged `@network` are excluded from the CI (`grepInvert` in `playwright.config.js`).

### Locally

Nothing is simulated: the application fetches the papers from the real arXiv and HAL, as in
production, and `yarn test:e2e` also runs the `@network` tests.

### Recorded answers

`fixtures/repositories/<repository>/<identifier>.<metadata format>.xml` holds the answer of the real
server to a `GetRecord` request, as it was received. `mock-repositories/repositories.js` lists the
documents and the formats the application asks for:

- arXiv: `oai_dc` (record) and `arXivRaw` (versions of the preprint), for each preprint submitted by
  the specs (`ARXIV_IDS`);
- HAL: `oai_dc` (record), `oai_dcterms` (embargo date) and `xml-tei` (ORCIDs, affiliations, licence
  and linked data) of `hal-05428815v4`;
- HAL search API (`HAL_SEARCH`): `fixtures/repositories/hal-api/<identifier>.search.json`, the answer
  to the search of `hal-05758441`, linked to `hal-05428815v4` in its TEI. A linked software deposit
  (`docType_s` `SOFTWARE`) is refused by the recording: the application would then fetch its codemeta
  from `hal.science`, which is not simulated.

The answers are recorded by hand and committed, never downloaded by the CI:

```bash
node tests/e2e/mock-repositories/record-fixtures.js                     # records the missing answers
node tests/e2e/mock-repositories/record-fixtures.js --only 1706.03762   # one document
node tests/e2e/mock-repositories/record-fixtures.js --force --only 1706.03762   # records it again
node tests/e2e/mock-repositories/record-fixtures.js --check             # checks them, no network
```

`--check` also fails when an arXiv or HAL identifier written between quotes in a spec has no recorded
answer: a HAL identifier with a version needs this version, one without a version (submitted with
its version apart, e.g. `submitHalPaper()`) needs a version of the document. A HAL identifier that a
spec only expects to find in a page is written as a regular expression (`/hal-05758441/`). A request
that arXiv has to build may time out: run the script again a minute later, arXiv answers it from its
cache by then.

**A spec submitting a new document:** add its identifier to `ARXIV_IDS` (or a HAL record to
`REPOSITORIES.hal.records`, and the HAL documents its TEI links to `HAL_SEARCH.records`), run
`record-fixtures.js`, and commit the new files with the spec.

### `@network` tests: are the recorded answers up to date?

```bash
yarn test:e2e:network        # or: make test-e2e-network
```

runs, without the application nor the seed, the three tests of `specs/15-repository-fixtures/`
tagged `@network`: they fetch `1706.03762` from the real arXiv, `hal-05428815v4` from the real HAL and
the search of `hal-05758441` from the HAL search API (documents found, without the score), and compare the fields the application reads (title, authors, ORCIDs, affiliations, licence, embargo,
linked data, versions...) with the recorded answers (`mock-repositories/key-fields.js`). What changes
on every request (`responseDate`, date of the TEI export), the order of the attributes and the
indentation are ignored. The other tests of the directory, run on the CI, check that the comparison
ignores these and catches a changed field.

When a `@network` test fails, the repository changed its answer: the message names the file and the
field. Record it again (`record-fixtures.js --force --only <identifier>`), check that the specs still
pass, and commit it. To run one `@network` test, give its file and line
(`E2E_SKIP_SEED=1 npx playwright test tests/e2e/specs/15-repository-fixtures/repository-fixtures.spec.js:<line>`):
`-g` would replace the `--grep @network` of the script.

## CI

`.github/workflows/e2e.yml` installs the application on the runner, serves it with
`php -S` (`.github/scripts/e2e-router.php` mirrors `public/.htaccess`) under `dev.episciences.org`,
which absolute URLs require, and runs the suite with `E2E_PHP_EXEC=php`. arXiv and HAL are simulated
(see [Simulated repositories](#simulated-repositories)).

The CI database is the development dataset (`src/mysql/docker/episciences/dev-episciences.sql`,
also loaded by `make load-dev-db`): the dev journal with its repositories, settings and mail
templates. The Messenger tables are created with `episciences:queue --setup`, and
`tests/fixtures/e2e-navigation.json` declares the public pages of the journal. A new migration
must also be applied to that dataset, or the E2E suite runs on an outdated schema. A Solr
container (configset of `src/solr/episciences`) and the Solr indexing worker run next to the web
server: the volume pages list the papers indexed in Solr.

It runs on pull requests targeting `staging`, `main`, `main-epi-manager` or `preprod-epi-manager`,
and can be triggered manually (`workflow_dispatch`):

- pull requests targeting a `*-epi-manager` branch (for instance the merge of `main` into
  `main-epi-manager`) run in manager mode: the journal is flagged `is_new_front_switched`, served
  without `RVCODE` under `manager-dev.episciences.org/dev/`, and the router mirrors the aliases of
  the manager virtual host. A manual run chooses the mode (`app_mode` input);

- draft pull requests and documentation only changes (`docs/**`, `*.md`) are not tested; a draft is
  tested once marked ready for review;
- a new push to a pull request cancels the run of its previous commit;
- the suite runs without the conflict of interest declaration on every pull request, and also with
  it (`E2E_COI=1`) on pull requests targeting `main` and on manual runs. Each mode has its own
  runners and database;
- each mode is split into two shards (`--shard`) running at the same time, each with its own report
  artifact.

Locally, run both modes one after the other (`make test-e2e E2E_COI=1` or `E2E_COI=1 yarn test:e2e`): the setting applies to the
whole journal.

# DOI management workflow (Crossref)

How Episciences assigns article DOIs and deposits them with Crossref. Proceedings volume DOIs
(`doi_queue_volumes`, `doi:manage --volumes`) are described in [console commands](console-commands.md#proceedings-volumes---volumes).
The DOIs of the review reports (`review_reports`, `review-reports:process`) are described in
[deposit of review reports](review-report-deposit.md): `doi:manage` does not handle them.

A DOI registered with Crossref is billed and cannot be deleted. Before each deposit, the code checks that the paper
is published and that its DOI is consistent: the DOI shown to the operator, the DOI stored on the published version,
the journal prefix and the generated XML must all match (see [Deposit rules](#deposit-rules)). These checks do not
tell whether the DOI was assigned to the right paper in the first place: that stays the responsibility of the
assignment step.

## Overview

```mermaid
flowchart LR
    J[Journal settings<br/>prefix, format, assign mode] --> A[Assignment<br/>PAPERS.DOI + doi_queue]
    A --> R[Registration<br/>doi:manage --request]
    R --> C[Confirmation<br/>doi:manage --check]
    C --> P[DOI public]
    P --> U[Metadata update<br/>doi:manage --update]
    U --> C
    C --> F[Rejected deposit<br/>failed / update-failed]
    F --> RF[doi:manage --retry-failed]
    RF --> C
```

- `PAPERS.DOI` holds the DOI of each version of a paper.
- `doi_queue` holds one row per paper (`paperid`), with the deposit status `doi_status`.
- Only the published version of a paper is deposited.

## Assignment

The DOI settings of a journal (`Episciences_Review_DoiSettings`) hold the DOI prefix, the DOI format (template,
for example `%R%-%P%`, rvcode and paper id), the registration agency (`crossref`) and the assign mode:

| Assign mode | Behaviour |
|---|---|
| `automatic` | A DOI is assigned when the paper is accepted (`Episciences_Paper::createPaperDoi()`) |
| `manual` | An editor assigns the DOI from the paper page |
| `disabled` | No DOI is assigned, and no deposit is sent |

Assignment writes `PAPERS.DOI` and a `doi_queue` row in status `assigned`, and logs `doi_assigned` in the paper
history. It is local only: nothing is sent to Crossref.

`doi:manage --assign-accepted` / `--assign-published` assign the missing DOIs of the accepted / published papers of a
journal in one run (same result).

A paper with a DOI and no `doi_queue` row has a DOI typed by hand: it is shown as `manual` and is never deposited.

## Deposit

Every deposit goes through `Episciences\Crossref\DoiUpdater::submit()`, for the console command and for the
`crossref_deposit` queue worker (see [Automatic metadata updates](#automatic-metadata-updates)):

1. take the deposit lock of the paper (MySQL `GET_LOCK`, no wait): a paper already being sent by another process
   (overlapping cron runs, an operator and the cron, the queue worker) is refused, and the lock is held until the
   status is recorded;
2. read the `doi_queue` row and the published version of the paper again from the database;
3. check the deposit rules on the journal, the status and the paper;
4. generate the Crossref XML locally with `Episciences\Paper\Export::getCrossref()`, at sending time;
5. check the deposit rules on the XML; the queue worker also sends nothing when the XML is identical to the last
   deposit sent (`last_deposit_hash`);
6. POST the XML to the Crossref deposit API, file name `{rvcode}-{paperid}.xml`;
7. move `doi_status` (conditional update, see below) and log `doi_crossref_deposit` in the paper history
   (operation, DOI, docid, origin, hash of the XML).

The XML is the same as the web export (`/export/crossref`) of the paper: the API Episciences export is no longer used,
since it serves the copy stored in Solr at indexing time, with stale metadata and a stale `<timestamp>`, which
Crossref rejects (`submitted version <= previously submitted version`).

`<timestamp>` and `<doi_batch_id>` carry the generation date; `Export::getCrossref()` accepts a fixed date for
reproducible output. The deposit hash leaves both out.

### Deposit rules

Checked by `Episciences\Crossref\DoiDepositGuard` right before the POST. A rule not met means: no request to Crossref,
status unchanged, an error in the log with the reason, and a failure exit code for the command.

| Rule | Checks |
|---|---|
| Journal | Crossref credentials configured (`DOI` section of `config/pwd.json`); DOI settings loaded; agency `crossref`; assign mode not `disabled`; valid prefix (`10.NNNN`) |
| Status | registration only from `assigned` (or from `failed` with `--retry-failed`); update only from `public`, `update-pending` or `update-failed` |
| Published version | a version with status published exists, belongs to the same paper and journal, and has a publication date |
| DOI | not empty (the XML builder is never called without one: `Export::getCrossref()` would create one); valid syntax; starts with the journal prefix (or, for an update only, with a former prefix of the journal, see below); same as the DOI shown to the operator |
| XML | well formed; exactly one `journal_article`; its `<doi>` is the expected DOI; its `<resource>` is the article page on the journal site |

### Former DOI prefixes

A journal that changed its DOI prefix keeps the DOIs registered with the former one. Their metadata updates are
allowed when the former prefix is listed for the journal in `config/pwd.json`; a registration always requires the
current prefix, since Crossref creates the DOI when it does not exist yet (a new, billed DOI):

```json
"DOI": {
  "LEGACY_PREFIXES": {
    "dmtcs": ["10.23638"]
  }
}
```

The DOI format (template) is not checked: DOIs built with a former format are accepted, as long as the prefix
is accepted and the DOI syntax is valid.

The list is read when the command starts: edit the file, no deployment needed. Entries that are not a valid prefix
(`10.NNNN`) are ignored.

The status is moved with `UPDATE ... WHERE paperid = ? AND doi_status = <status read>`: a status changed by another
process since it was read is never overwritten (the case is logged as critical, since the deposit already reached
Crossref).

## Statuses

```mermaid
stateDiagram-v2
    [*] --> assigned: assignment
    assigned --> requested: --request
    requested --> public: --check (Success)
    requested --> failed: --check (Failure)
    failed --> requested: --retry-failed
    public --> update_pending: --update, crossref_deposit queue
    update_pending --> public: --check (Success)
    update_pending --> update_failed: --check (Failure)
    update_failed --> update_pending: --retry-failed, --update --paperid, crossref_deposit queue
    update_pending --> update_pending: --update --paperid, crossref_deposit queue
```

| `doi_status` | Meaning | Set by | Shown to the journal as |
|---|---|---|---|
| `assigned` | DOI assigned locally, not sent yet | assignment | `assigned` |
| `requested` | registration sent, waiting for `--check` | `--request`, `--retry-failed` | `requested` |
| `failed` | registration rejected by Crossref: the DOI is not active | `--check` | `failed` (red) |
| `public` | DOI registered and active at Crossref | `--check` | `public` |
| `update-pending` | metadata update sent, waiting for `--check` | `--update`, `--retry-failed`, `crossref_deposit` queue | `public` |
| `update-failed` | metadata update rejected by Crossref: the DOI is still registered and resolves | `--check` | `public` |

`not-assigned` and `manual` are computed for display, never stored.

The journal sees `public` for `update-pending` and `update-failed`
(`Episciences_Paper_DoiQueue::getJournalDisplayStatus()`): the DOI resolves during and after a metadata update,
whatever its outcome. A rejected update is followed by the support team (command, `last_error`), not by the journal.

Rules:

- a paper whose registration is not confirmed (`requested`, `failed`) always stays on the registration path: it is
  never sent as an update, otherwise a rejection would become `update-failed`, shown as `public` for a DOI that does
  not exist;
- only `--check` confirms a deposit (`public`, `failed`, `update-failed`): the queue only sends;
- a registration is never automatic: only `--request` and `--retry-failed` send one;
- no status ever goes back to `assigned`.

### Tracking columns

| Column | Content |
|---|---|
| `last_error` | message of the last deposit rejected by Crossref, written by `--check`; cleared when a deposit is accepted |
| `last_deposit_hash` | sha256 of the last XML sent, `<timestamp>` and `<doi_batch_id>` excluded; written by every deposit sent, cleared by `--check` when Crossref rejects the deposit (Crossref does not hold these metadata, so the same XML must be sent again); the queue worker sends nothing when the new XML has the same hash |

### What `--check` does

The status of each `requested` and `update-pending` paper is read from Crossref (`{rvcode}-{paperid}.xml`):

| Crossref answer | Result |
|---|---|
| batch not processed yet | unchanged, checked again next time |
| DOI not in the answer | unchanged, warning in the log |
| record `Success` | `public`, `last_error` cleared |
| record `Failure` | `requested` -> `failed`, `update-pending` -> `update-failed`; Crossref message in `last_error`, `last_deposit_hash` cleared; error in the log, exit code 1 |
| other record status (`Warning`...) | unchanged, warning in the log |

A status change that cannot be saved (database error, status changed by another process in the meantime) is logged as an error and also makes `--check` exit with code 1: the paper must be checked by hand.

## Automatic metadata updates

When the metadata of a published paper change, its DOI metadata can be sent to Crossref automatically, through the
`crossref_deposit` Messenger queue (see [Messenger and queues](messenger-and-queues.md)).

- **Switch**: `DOI.AUTO_UPDATE_ENABLED` in `config/pwd.json` (constant `DOI_AUTO_UPDATE_ENABLED`), off by default,
  the same for every journal. It is read when a paper is queued and by the worker before each deposit: once it is
  off, the messages already queued are consumed and dropped, nothing is sent. The worker reads `pwd.json` when it
  starts (it restarts at least every hour).
- **Triggers**: each one calls `Episciences\Crossref\Enqueue\CrossrefDeposit::enqueueUpdate($paperId)` after the
  change is saved, only when data sent to Crossref changed:

  | Trigger | When |
  |---|---|
  | `Episciences_PapersManager::updateRecordData()` | metadata reloaded from the repository, anything changed |
  | `AdministratepaperController::savemastervolumeAction()` | published paper moved to another volume (volume and its editors) |
  | `AdministratepaperController::savesectionAction()` | published paper moved to another section (sent as the issue) |
  | `AdministratepaperController::savepublicationdateAction()` | publication date changed |
  | `AdministratepaperController::savespdxlicenseAction()` | license changed by the journal |
  | `PaperController::postorcidauthorAction()` | ORCID of the authors changed |
  | `PaperController::addaffiliationsauthorAction()` | affiliations of an author changed |
  | `AdministratelinkeddataController` (`addld`, `removeld`, `setnewinfold`) | linked data added, removed or changed (sent as relations) |
  | `enrichment:creators` (`GetCreatorDataCommand`) | the stored authors (ORCID, affiliations) changed |
  | `enrichment:funding` (`GetFundingDataCommand`) | fundings inserted or updated (not `--refresh-all` alone) |
  | `enrichment:licences` (`GetLicenceDataCommand`) | license read from the repository and stored |
  | `papers:licenses` (`UpdateLicensesCommand`) | SPDX code inserted or changed |

  Not triggers, the data are not in the Crossref XML or the papers have no registered DOI: secondary volumes,
  `enrichment:citations` (citing works, which Crossref computes from the other deposits), imports of papers.
  Renaming a volume or a section, which changes the deposit of all its papers, is not a trigger either: run
  `doi:manage --update --rvcode X` when needed.
- **Queued only when eligible** (`Episciences\Crossref\AutoUpdateResolver`): `doi_status` is `public`,
  `update-pending` or `update-failed`, the paper has a published version and every deposit rule that does not need
  the XML passes (credentials, Crossref journal, prefix, DOI). A paper is queued once per request or batch; a paper
  not eligible is checked again at its next change. If the check itself fails (database error), the paper is queued
  anyway and the worker check decides.
- **The message holds the paper ID only**: the worker reads the paper and generates the XML at sending time, so the
  `<timestamp>` of the deposits follows the real sending order.
- **Worker** (`UpdateDoiMetadataMessageHandler`): checks the switch and the eligibility again, then sends the deposit
  as a metadata update through `DoiUpdater` (origin `queue` in the paper history), unless the XML is identical to the
  last deposit sent. `--check` confirms it as for the console command.

| Worker outcome | Result |
|---|---|
| switch off, paper no longer eligible, XML identical to the last deposit | message acknowledged, nothing sent |
| deposit sent | status `update-pending`, hash saved |
| HTTP error, paper being sent by another process (deposit lock) | retried (1 min, 3 min, 9 min, 27 min, 1 h), then `messenger_failed`; the XML is generated again at each attempt |
| deposit sent but its status not saved | straight to `messenger_failed` (a retry would send it again): reconcile the row, see [Troubleshooting](#troubleshooting) |
| deposit refused by a rule, invalid XML | straight to `messenger_failed` (a retry would give the same result) |

```mermaid
sequenceDiagram
    participant App as Trigger (e.g. updateRecordData())
    participant F as CrossrefDeposit
    participant Q as crossref_deposit queue
    participant W as Worker
    participant U as DoiUpdater
    participant CR as Crossref
    App->>F: enqueueUpdate(paperId)
    F->>F: switch on, paper eligible
    F->>Q: UpdateDoiMetadataMessage(paperId)
    W->>Q: consume
    W->>W: switch on, paper still eligible
    W->>U: submit(update, skip if unchanged)
    U->>U: deposit rules, local XML, XML rules, hash
    U->>CR: POST {rvcode}-{paperid}.xml
    U->>U: public/update-failed -> update-pending, hash, paper log
    Note over CR: doi:manage --check confirms it later
```

## Sequences

### Registration

```mermaid
sequenceDiagram
    participant Op as Operator / cron
    participant Cmd as doi:manage
    participant U as DoiUpdater
    participant DB as Database
    participant CR as Crossref
    Op->>Cmd: --request --rvcode X
    Cmd->>DB: papers published, doi_status = assigned
    Cmd->>Op: list of DOIs to register (confirmation above 20)
    loop each paper
        Cmd->>U: submit(registration)
        U->>DB: read doi_queue + published version
        U->>U: deposit rules, local XML, XML rules
        U->>CR: POST {rvcode}-{paperid}.xml
        U->>DB: assigned -> requested, paper log
    end
    Op->>Cmd: --check --rvcode X (later)
    Cmd->>CR: status of {rvcode}-{paperid}.xml
    Cmd->>DB: requested -> public when Crossref reports Success
```

### Metadata update

Same sequence with `--update`: `public -> update-pending`, then `--check` moves it back to `public`. Crossref does not
bill an update of an existing DOI.

## Operation

| Command | Use |
|---|---|
| `doi:manage --all --request` | registration of the assigned DOIs of every active journal (cron) |
| `doi:manage --all --check` | confirmation of the deposits sent, every active journal (cron) |
| `doi:manage --request --rvcode X` | registration of the assigned DOIs of published papers (billed) |
| `doi:manage --check --rvcode X` | confirmation of the deposits sent |
| `doi:manage --update --rvcode X` | re-sends the metadata of public DOIs |
| `doi:manage --update --rvcode X --paperid N` | re-sends the metadata of one paper, also when its update is pending or was rejected (`update-pending`, `update-failed`); refused for a registration not confirmed |
| `doi:manage --retry-failed --rvcode X [--paperid N]` | sends again the rejected deposits: `failed` as a registration (back to `requested`), `update-failed` as an update (back to `update-pending`) |
| any of the above with `--dry-run` | Crossref test API, no database write |

`--request` and `--retry-failed` print the DOIs to send before sending them, and ask for confirmation above 20
papers (`--force` skips it; without a terminal the answer is no). The commands sent by hand ignore `last_deposit_hash`: the deposit is always sent, and its hash saved.

Recommended crons: `--all --request` and `--all --check` later (Crossref processes the deposits asynchronously), see
[`doi:manage`](console-commands.md#doimanage); `--update` when needed. With automatic updates on, `--check` also confirms the deposits sent by the
`crossref_deposit` worker: keep it scheduled.

Automatic updates need the `episciences-worker@crossref_deposit` systemd instance and the dispatch-failure table
(`episciences:queue --transport=crossref_deposit --setup`), see [Messenger and queues](messenger-and-queues.md).

**Never schedule `--retry-failed`**: a rejected registration usually comes from the metadata (ISSN, title,
authors...) and is rejected again until they are fixed. Read `last_error`, fix the metadata, then run it by hand.

## Troubleshooting

- Log file: `getDoi_YYYY-MM-DD.log` in the log directory. Each refused paper has a line
  `Paper #N: deposit refused, nothing sent to Crossref: <reason>`.
- Paper history: one `doi_crossref_deposit` entry per deposit that Crossref answered (origin `cli` or `queue`). A
  deposit whose HTTP request failed (for example a timeout) has no entry and keeps its status, yet Crossref may have
  received it: before running the command again, look for `{rvcode}-{paperid}.xml` in the Crossref deposit history
  (or run `--check` after moving the row to `requested` / `update-pending` by hand).
- Queue worker: log file `crossrefWorker_YYYY-MM-DD.log`; messages that failed:
  `episciences:queue --transport=crossref_deposit --list-failed`, then `--retry=<message-id>` once the cause is fixed.
  A paper not queued while it should be: check `DOI.AUTO_UPDATE_ENABLED` and its `doi_status`.
- `deposit sent to Crossref but the DOI status ... was not saved` (critical): the deposit reached Crossref but
  `doi_status` was not moved, and the command exits with a failure code. Reconcile the row before the next run:
  move it by hand to the status the deposit should have set (`requested` after a registration, `update-pending`
  after an update), then run `--check`. Otherwise the next `--request` sends the same deposit again (no new DOI is
  billed, but the deposit is redundant).
- `another process is sending a deposit for this paper`: two runs overlapped; the paper is sent by the other run
  (the queue worker tries its message again later).
- `submitted version <= previously submitted version` from Crossref: should no longer happen with the local XML;
  if it does, check the server clock.
- Rejected deposit: the Crossref message is in `doi_queue.last_error` and in the log
  (`deposit rejected by Crossref, DOI status is now ...`):
  ```sql
  SELECT paperid, doi_status, last_error, date_updated FROM doi_queue WHERE doi_status IN ('failed', 'update-failed');
  ```
  Fix the cause, then `doi:manage --retry-failed --rvcode X --paperid N` (or `--update --paperid N` for a rejected
  update), and `--check` later.
- A paper stuck in `requested` or `update-pending`: run `--check`; if the DOI is not in the Crossref answer, the
  status stays unchanged (see the log).

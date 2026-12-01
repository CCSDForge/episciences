# DOI management workflow (Crossref)

How Episciences assigns article DOIs and deposits them with Crossref. Volume DOIs (`doi_queue_volumes`,
manual per-volume deposit) are out of scope of this document.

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

Every deposit goes through `Episciences\Crossref\DoiUpdater::submit()`, for the console command today and for the
future queue worker:

1. take the deposit lock of the paper (MySQL `GET_LOCK`, no wait): a paper already being sent by another process
   (overlapping cron runs, an operator and the cron) is refused, and the lock is held until the status is recorded;
2. read the `doi_queue` row and the published version of the paper again from the database;
3. check the deposit rules on the journal, the status and the paper;
4. generate the Crossref XML locally with `Episciences\Paper\Export::getCrossref()`, at sending time;
5. check the deposit rules on the XML;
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
| Status | registration only from `assigned`; update only from `public` or `update-pending` |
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
    public --> update_pending: --update
    update_pending --> public: --check (Success)
```

| `doi_status` | Meaning | Set by |
|---|---|---|
| `assigned` | DOI assigned locally, not sent yet | assignment |
| `requested` | registration sent, waiting for `--check` | `--request` |
| `public` | DOI registered and active at Crossref | `--check` |
| `update-pending` | metadata update sent, waiting for `--check` | `--update` |
| `failed`, `update-failed` | registration / update rejected by Crossref (allowed by the schema, not set yet) | `--check` (planned) |

`not-assigned` and `manual` are computed for display, never stored.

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
| `doi:manage --request --rvcode X` | registration of the assigned DOIs of published papers (billed) |
| `doi:manage --check --rvcode X` | confirmation of the deposits sent |
| `doi:manage --update --rvcode X [--paperid N]` | re-sends the metadata of public DOIs |
| any of the above with `--dry-run` | Crossref test API, no database write |

`--request` prints the DOIs to register before sending them, and asks for confirmation above 20 papers.

## Troubleshooting

- Log file: `getDoi_YYYY-MM-DD.log` in the log directory. Each refused paper has a line
  `Paper #N: deposit refused, nothing sent to Crossref: <reason>`.
- Paper history: one `doi_crossref_deposit` entry per deposit that Crossref answered. A deposit whose HTTP request
  failed (for example a timeout) has no entry and keeps its status, yet Crossref may have received it: before
  running the command again, look for `{rvcode}-{paperid}.xml` in the Crossref deposit history (or run `--check`
  after moving the row to `requested` / `update-pending` by hand).
- `deposit sent to Crossref but the DOI status ... was not saved` (critical): the deposit reached Crossref but
  `doi_status` was not moved, and the command exits with a failure code. Reconcile the row before the next run:
  move it by hand to the status the deposit should have set (`requested` after a registration, `update-pending`
  after an update), then run `--check`. Otherwise the next `--request` sends the same deposit again (no new DOI is
  billed, but the deposit is redundant).
- `another process is sending a deposit for this paper`: two runs overlapped; the paper is sent by the other run.
- `submitted version <= previously submitted version` from Crossref: should no longer happen with the local XML;
  if it does, check the server clock.

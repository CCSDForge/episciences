# Deposit of review reports in HAL

A journal can publish the review report of a published paper: the PDF is deposited in HAL, receives its own DOI
(Crossref, type `peer_review`), has a public page on the journal website, and is linked to the paper.
There is at most one report per paper.

The code is in `Episciences\ReviewReport`; it talks to HAL through the [HAL SWORD client](hal-sword-client.md).

## Overview

```mermaid
flowchart LR
    F[Deposit form<br/>page of the paper] --> H[HAL<br/>moderation]
    H -->|online| D[Crossref<br/>DOI registration]
    D -->|public| R[Relation<br/>hasReview on the paper]
    R --> U[Crossref update<br/>of the DOI of the paper]
    H -->|changes requested, refused| F
```

The deposit is made by a user. The rest is done by [`review-reports:process`](console-commands.md#review-reportsprocess),
run by cron.

## Set up

1. Run the SQL scripts `src/mysql/2026-12-22-create-review-reports-table.sql`, then
   `src/mysql/2026-12-23-insert-review-report-mail-template.sql`.
2. Fill in the `HAL_SWORD` section of `config/pwd.json` (template: `config/dist-pwd.json`):

   | Key | Description |
   |---|---|
   | `URL` | Base URL of the SWORD API, HTTPS only, without the portal |
   | `PORTAL` | HAL portal that receives the deposits |
   | `LOGIN`, `PASSWORD` | HAL account that deposits on behalf of the users |

3. Schedule `review-reports:process` (see [console commands](console-commands.md#review-reportsprocess)).
4. Enable the deposits in the settings of the journal (`/review/settings`, section "Reviewing"):
   `halReviewReportEnabled`, and optionally `halReviewReportDomain`, the HAL domain offered by default.

The setting is off by default. It cannot be enabled while the platform has no HAL account, while the journal cannot
register DOIs at Crossref (agency, assign mode, prefix, credentials), or when the journal uses the new front-end, which
has no page for the reports.

## Who can deposit, and when

Secretaries, administrators and chief editors, from the page of the paper. `EligibilityPolicy` checks the
rules when the form is displayed and again when it is sent:

- the setting of the journal is enabled, and still could be;
- the paper is published and its DOI is registered at Crossref (`public`, `update-pending` or `update-failed`);
- the paper has no report in HAL, or HAL asked for changes, refused the report, or the deposit failed.

These rules come before the deposit because a document online in HAL cannot be freely deleted: a report must never
be online without a possible DOI.

### Anonymity of the reviewers

- No reviewer is named by default. Adding a reviewer of the paper, whatever the version they reviewed, requires
  confirming their consent, which is recorded in `review_reports.consents`.
- A person named as a reviewer without a recorded consent appears neither on the public page, nor in the Crossref
  metadata, nor in the citation of the report.
- The user confirms that the PDF itself (text, annotations, properties) reveals no reviewer without their consent.
  Nothing checks the content of the file.

## Life cycle

`review_reports` holds one row per paper, with three independent statuses.

| `hal_status` | Meaning | Next |
|---|---|---|
| `depositing` | Being sent | `submitted`, or `failed` |
| `submitted` | Waiting for the moderation of HAL | `online`, `changes_requested` or `refused` |
| `changes_requested` | HAL asks for changes; the depositor gets a mail | The user sends the report again: same document |
| `refused` | Refused by HAL; the depositor gets a mail | The user prepares a new deposit: new document |
| `online` | Public in HAL | The DOI is registered |
| `failed` | The deposit did not succeed, or its result is unknown | The user tries again |

| `doi_status` | Meaning | Next |
|---|---|---|
| `assigned` | Reserved | Sent once the report is online and the DOI of the paper is registered |
| `requested` | Sent to Crossref | `public`, `failed`, or `assigned` again if Crossref never received it |
| `public` | Registered | - |
| `failed` | Rejected by Crossref, or refused by the deposit rules | A user starts it again |

`relation_status` goes from `pending` to `done` once the paper is linked to the report.

The transitions are `UPDATE ... WHERE status = <expected>`: two processes cannot both send the same report or DOI.

### Disabling the setting

No new deposit, correction or DOI retry is possible. The reports already deposited are still followed up to their DOI
and their relation, and the public pages stay open: a registered DOI must keep working.

## DOI

- The DOI of the report is the current prefix of the journal, the suffix of the DOI of the paper, and `.review`:
  `10.12345/jtest.42` gives `10.12345/jtest.42.review`. A former prefix is never used for a new registration.
- Crossref bills each DOI, and a registered DOI cannot be deleted.
- The deposit file is `{rvcode}-review-{paperid}.xml` (`Crossref\DoiDepositGuard::checkReviewReportDoi()`,
  `ReviewReport\CrossrefExporter`), with the relation `isReviewOf` to the DOI of the paper.
- `doi:manage` does not handle these DOIs.

## Public page

`https://{journal}/{paperid}/review` is the address registered at Crossref. A DOCID also works, and so does
`/articles/{paperid}/review`; the canonical address is always the first one.

The page shows the title, the authors, the date, the licence, the reviewed article and a preview of the PDF read from
HAL. The DOI appears only once it is `public`. As long as the paper is not published or the report not `online`, the
answer is the same 404 as for an unknown paper.

## Relation with the paper

When the DOI is `public`, the report is added to the linked data of the published version (`hasReview`, see
[linked data relationships](linked-data-relationships.md)). It replaces a relation to the same HAL document, which is
not added again when the TEI of the paper is read later.

The DOI of the paper is then updated at Crossref to declare the relation:

- `DOI.AUTO_UPDATE_ENABLED` on: the update is queued (see
  [automatic metadata updates](doi-management-workflow.md#automatic-metadata-updates));
- off, the default: nothing is sent. The command writes the line to run by hand in its log and its summary:
  `doi:manage --rvcode=<code> --update --paperid=<paperid>`. It is shown once, when the relation is created.

## Files

The PDF sent to HAL is kept in the `review-report/` directory of the paper version, in the private files of the journal.
It is never served to the public: the public page reads the file from HAL.

## Troubleshooting

- Log: `reviewReports_YYYY-MM-DD.log`. The last failure is in `review_reports.last_error`, shown on the page of the paper.
- Unfinished reports:
  ```sql
  SELECT paperid, hal_id, hal_status, doi, doi_status, relation_status, last_error
  FROM review_reports
  WHERE hal_status <> 'online' OR doi_status <> 'public' OR relation_status <> 'done';
  ```
- **"Unknown result"**: the answer of HAL was lost, or the process stopped during the deposit. Look for the report in
  HAL before trying again: sending it blindly could create a duplicate. If the report is there, the new attempt is
  refused as a duplicate, and the user can then link the existing document.
- **`doi_status` stays `assigned`**: the report is not online yet, the DOI of the paper is not registered, or the
  Crossref credentials are missing (see the log).
- **`doi_status` is `failed`**: read the cause, fix it (metadata, DOI settings of the journal), then use the button
  "Start the DOI registration again" on the page of the paper. It is never retried by the cron.
- **`relation_status` stays `pending`**: the next run tries again, without creating a duplicate.

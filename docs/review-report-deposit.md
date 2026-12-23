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
    D -->|public| N[DOI added<br/>to the HAL record]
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

`review_reports` holds one row per paper, with four statuses.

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

`relation_status` goes from `pending` to `done` once the paper is linked to the report, and `hal_doi_status` from
`pending` to `present`, or `failed`, once the DOI is in the HAL record (see [DOI in the HAL record](#doi-in-the-hal-record)).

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

## DOI in the HAL record

Last step of the command, once the DOI is `public`. Nothing else depends on it.

- The record is read from HAL again just before, never from the cache, so that no recent correction is lost. When it
  cannot be read, nothing is sent and the next run tries again.
- The DOI is added in the name of the depositor. For a report that was already in HAL, the account of the platform acts
  alone: HAL may refuse it on the documents of other accounts. It only changes a document recognized as the report of the
  paper: when a user confirmed another title or type, the DOI has to be added in HAL by hand.
- A DOI already in the record is never replaced. If it is another one, the status is `failed`: correct the record in
  HAL, then use the button "Add the DOI to HAL again" on the page of the paper.
- `failed` is never retried by the cron. The DOI of the report and its relation remain valid.

## Reports already in HAL

A report deposited in HAL without Episciences can receive a DOI and a page too. It enters `review_reports` with
`origin = existing`, no depositor, `online` in HAL and a DOI `assigned`; `review-reports:process` does the rest. Crossref
bills each DOI. The paper must meet the same rules as for a deposit.

- **For a whole journal**: [`review-reports:import-existing`](console-commands.md#review-reportsimport-existing), from the
  `hasReview` relations of the published papers to HAL documents.
- **For one paper**: "Link a report that is already in HAL" on the page of the paper, from the identifier of the document.

A document is recognized when its type is `OTHER`, its title is "Open Review of" or "Review of" followed by the title of
the paper (whatever the quotes, the case and the spaces), and it has a file. The command sets the other cases aside, as
well as the papers with several reports and the documents that name a reviewer of the paper. The page of the paper accepts them once the user has confirmed.

HAL does not tell who is an editor or a reviewer: everyone is an `author` by default. The roles are chosen when the report
is linked from the page of the paper. After the command, they can be changed from the same page until the DOI is sent to
Crossref, which happens at the next run of `review-reports:process`: when the roles matter, link the report from the page
of the paper instead. Naming a reviewer requires their consent, as for a deposit.

When HAL only gives the year or the month of the report, the day it was put online is used.

## Files

The PDF sent to HAL is kept in the `review-report/` directory of the paper version, in the private files of the journal.
It is never served to the public: the public page reads the file from HAL.

## Troubleshooting

- Log: `reviewReports_YYYY-MM-DD.log`. The last failure is in `review_reports.last_error`, shown on the page of the paper.
- Unfinished reports:
  ```sql
  SELECT paperid, hal_id, hal_status, doi, doi_status, relation_status, hal_doi_status, last_error
  FROM review_reports
  WHERE hal_status <> 'online' OR doi_status <> 'public' OR relation_status <> 'done' OR hal_doi_status <> 'present';
  ```
- **"Unknown result"**: the answer of HAL was lost, or the process stopped during the deposit. Look for the report in
  HAL before trying again: sending it blindly could create a duplicate. If the report is there, the new attempt is
  refused as a duplicate, and the user can then link the existing document.
- **`doi_status` stays `assigned`**: the report is not online yet, the DOI of the paper is not registered, or the
  Crossref credentials are missing (see the log).
- **`doi_status` is `failed`**: read the cause, fix it (metadata, DOI settings of the journal), then use the button
  "Start the DOI registration again" on the page of the paper. It is never retried by the cron.
- **`relation_status` stays `pending`**: the next run tries again, without creating a duplicate.

# Turnitin Similarity Check: Operations Guide

How to install, run and repair the Turnitin similarity check (Turnitin Core API, "TCA", under the Crossref Similarity Check agreement). For administrators and support staff. What editors see is described in [The editorial interface](#the-editorial-interface).

The options and exit codes of each command are in the [console command reference](./console-commands.md#tcahealth). This guide says which one to use, and when.

---

## The essentials

- **One integration for the whole platform**: one Turnitin tenant, one API key and one webhook URL, shared by every journal.
- **Nothing starts on its own.** Every check is started by a person, from the paper management page or with `tca:submit`, and **every new submission is billed**. Resuming a blocked check never bills a second submission, except with `tca:retry --force`.
- **Each journal chooses.** The check is off until a journal switches it on in its settings, which also hold its exclusions and indexing choice.
- **The worker does the work.** Without the `tca` worker, checks stay `QUEUED`. Nothing is lost: they start when the worker does.
- **Webhooks drive the steps, polling covers for them.** If a webhook is lost, `tca:check-pending` asks Turnitin 30 minutes later.

```mermaid
flowchart LR
    Start["Paper page, or tca:submit"] --> Q[("queue: tca")]
    Q --> W["tca worker"]
    W -->|"file, report, PDF"| T["Turnitin"]
    T -->|"POST /tca/webhook"| E["Webhook endpoint (portal)"]
    E --> Q
    C["tca:check-pending (cron)"] -->|"asks when no webhook came"| T
    C --> Q
    W --> D[("scores, report PDF")]
```

### States of a check

| State | Meaning | Action |
|---|---|---|
| `QUEUED` | Waiting for the worker | None. If it lasts, check the worker |
| `CREATING` | The submission is being created at Turnitin | None. See [possible double billing](#a-check-may-already-be-billed) if it lasts more than 12 hours |
| `CREATED` | Submission created, file not sent yet | None. If it lasts, check the worker |
| `UPLOADED` | Turnitin is processing the file | None |
| `REPORT_REQUESTED` | Turnitin is computing the report | None |
| `PDF_REQUESTED` | Turnitin is rendering the report PDF | None |
| `COMPLETE` | Scores stored and PDF archived | None |
| `FAILED` | Blocked: retries exhausted, or request refused | Fix the cause, then `tca:retry` |
| `STALLED` | Blocked: no progress at Turnitin within 48 hours | `tca:retry` |
| `ERROR` | Final: file not processed, or no manuscript | Run `tca:status`, which says what to do |
| `PURGED` | Final: data erased | None |

On the test tenant, a check usually takes 2 to 11 minutes.

---

## Installation

Follow this order: each step relies on the previous ones.

For a production deployment, start with the [deployment runbook](./tca-deployment.md): go / no-go, staging validation, checks after, switching it off.

### 1. Create the tables

Run `src/mysql/2026-11-24-tca-submissions.sql` on the main database. A database that got an earlier version of this file lacks the index of the paper list sort; add it:

```sql
ALTER TABLE tca_submissions ADD KEY idx_rvid_docid (rvid, docid, id);
```

Check with `SHOW INDEX FROM tca_submissions WHERE Key_name = 'idx_rvid_docid';`: the file creates the tables only if they do not exist, so running it again does not add the index.

Then create the queue tables:

```bash
php scripts/console.php episciences:queue --transport=tca --setup
```

### 2. Set the credentials

In `config/pwd.json`, on **every** web server and worker host:

```json
"TCA": {
  "BASE_URL": "https://<tenant>.turnitin.com",
  "API_KEY": "<integration API key>",
  "WEBHOOK_SECRET": "<output of: openssl rand -base64 32>"
}
```

| Key | Notes |
|---|---|
| `BASE_URL` | HTTPS URL of the tenant |
| `API_KEY` | Never commit it, nor paste it in a ticket |
| `WEBHOOK_SECRET` | Must be base64. We choose it, and Turnitin receives it in step 5. While it is empty, the endpoint answers `500` |

Use the test tenant on staging and the production tenant in production. Never mix them.

### 3. Check the connection and the license

```bash
php scripts/console.php tca:health
```

The command must end with `[OK]`. Turnitin **silently ignores** options the license does not cover, so do not go further if it reports one.

Run it as `www-data` (`sudo -u www-data php scripts/console.php tca:health`): it stores the license in `cache/`, and files written there as root cannot be replaced by the worker nor read by the web server.

In the Turnitin administration console (*Web & Api* tab, *Preprint sources*), select **"Label and exclude preprint sources"**. With another value, Turnitin ignores our request to exclude preprints, and a manuscript already on arXiv or HAL matches itself. `tca:health` cannot see this setting.

### 4. Start the worker

```bash
sudo systemctl enable --now episciences-worker@tca
```

In development (`docker-compose.yml`), the `worker-tca` service only starts on purpose, since every check is billed: `docker compose --profile tca up -d worker-tca`, with sandbox credentials.

The worker needs to write in `data/` (report PDFs), `cache/` (maintenance switch, license) and the log directory. With several hosts, `cache/` must be shared by every web server and worker host. The web server must be able to read what the worker writes: the license in `cache/` (journal settings page) and the report PDFs in `data/` (*Download the PDF report*). See [Messenger & Async Queues](./messenger-and-queues.md) for the service itself.

### 5. Register the webhook

The endpoint is `POST /tca/webhook` on the **portal** host. It must be reachable from the Internet over HTTPS with a valid certificate. Check the URL first, then register it once per tenant:

```bash
php scripts/console.php tca:webhook:register --url=https://<portal host>/tca/webhook --dry-run
php scripts/console.php tca:webhook:register --url=https://<portal host>/tca/webhook
```

To test the route from outside, send an unsigned request. It must answer `403`:

```bash
curl -i -X POST -d '{}' https://<portal host>/tca/webhook
```

`500` means that `WEBHOOK_SECRET` or the `TCA` section is missing on that server. Any other answer comes from something in front of the application, such as a proxy or a firewall.

### 6. Add the cron jobs

Run them as `www-data`:

```cron
*/10 * * * *  cd /var/www/htdocs && php scripts/console.php tca:check-pending
30 3 * * *    cd /var/www/htdocs && php scripts/console.php tca:retention:purge
15 4 * * *    cd /var/www/htdocs && php scripts/console.php tca:health
```

`tca:health` refreshes the cached license that the journal settings page reads; the cache expires after 24 hours.

### 7. Switch the check on for a journal

In *Journal management > Journal > Settings*, section *Turnitin similarity check*, a chief editor, an administrator or a secretary of the journal ticks *Enable the Turnitin similarity check for this journal*. Until then, the journal cannot start a check, not even with `tca:submit`. See [Journal settings](#journal-settings).

### 8. Run a first check

From the paper management page (*Start the Turnitin plagiarism check*), or from the command line. In production this submission is billed.

```bash
php scripts/console.php episciences:manuscript:probe <docid>
php scripts/console.php tca:submit <docid> --uid=<editor uid>
php scripts/console.php tca:status <docid>
```

`COMPLETE` proves that the credentials, worker and storage work. To prove that the **webhooks** work too, look for `Turnitin webhook received` in the TCA log. Without them the check still ends, but each step waits for the polling.

---

## The editorial interface

### Journal settings

*Journal management > Journal > Settings*, section *Turnitin similarity check*: chief editors, administrators and secretaries of the journal.

| Setting | Default | Sent to Turnitin as |
|---|---|---|
| Enable the Turnitin similarity check for this journal | Off | Nothing: without it, no check can be started |
| Exclude the bibliography | On | `exclude_bibliography` |
| Exclude quoted text | On | `exclude_quotes` |
| Exclude preprints | On | `exclude_preprints` (needs the console setting of [step 3](#3-check-the-connection-and-the-license)) |
| Small matches threshold (words), 0 to 1,000 | 8 | `exclude_small_matches` |
| Add the checked manuscripts to the Turnitin index | Off | `add_to_index` |

The settings apply when the report of a check is requested. The page never calls Turnitin: it reads the license cached by the worker and `tca:health`. An exclusion the license does not cover is shown disabled and keeps its value. When the license is not cached, or the cache is older than 24 hours (run `tca:health` daily as `www-data` to keep it), every option is offered and the page says so; Turnitin ignores the options it does not cover, and the TCA log lists them.

Switching the check off blocks new checks. A check still waiting for the worker then ends in `JOURNAL_DISABLED` without anything sent to Turnitin; a check whose submission already exists at Turnitin (already billed) goes on. The panel and the list keep showing the existing checks.

### The paper management page

A *Turnitin similarity check* panel, below the DOI panel, for chief editors, administrators, secretaries, and the editors and guest editors **assigned to the paper**. Copy editors, reviewers and authors never see it. Every endpoint checks these rules on the server, and refusals are written to the security log.

| Button | Shown when | Same as |
|---|---|---|
| Start the Turnitin plagiarism check | Version never checked, journal switched on, latest version, paper neither deleted nor removed | `tca:submit` (billed, confirmed) |
| Start a new check (billed) | `ERROR` that a new check may solve (see [the table](#a-check-ended-in-error)) | `tca:submit` (billed, confirmed) |
| Refresh the status | Turnitin is working on the check (`UPLOADED`, `REPORT_REQUESTED`, `PDF_REQUESTED`), paper neither deleted nor removed | `tca:status --refresh` |
| Start the check again | `FAILED` or `STALLED`, or a check the worker has not taken up for 12 hours, paper neither deleted nor removed | `tca:retry` (never `--force`, never billed) |
| View the interactive report | Scores received | Opens the Turnitin viewer in a new tab |
| Download the PDF report | Report archived | Serves the PDF stored on the platform |

The server only accepts a button the panel offers: a forged request cannot bill a check. A check that needs a manual check (see [A check may already be billed](#a-check-may-already-be-billed)) offers only *View the interactive report*, when scores exist, and tells the editor to contact support. In maintenance mode, every button except *Download the PDF report* answers *The similarity check is under maintenance. Try again later.*

The viewer URL is valid for less than a minute and carries a token: it is sent to the browser once, and never logged nor cached. In the viewer, editors see neither the details nor the full text of matching submissions from other journals or Turnitin customers, and changes made in the viewer are not saved.

### The paper lists

*Article management* and *Assigned articles* get a last column, *Similarity*, for secretaries and above, editors and guest editors (not copy editors), when the journal switched the check on or has checks. It shows the score of the current check of each version with its level (low below 15 %, moderate from 15 to 30 %, high above 30 %), or its state. Editors only see the scores of the papers they are assigned to, a dash elsewhere, and only users who see every score (secretaries and above) can sort by it.

---

## Monitoring

| What | How | Alert when |
|---|---|---|
| Credentials and license | `tca:health` (daily is enough) | Exit code is not `0` |
| Worker | `systemctl is-active episciences-worker@tca` | Not active |
| Queue | `episciences:queue --transport=tca --stats` | Pending messages keep growing, or any failed message |
| TCA log | `tca-<date>.log` | Any `CRITICAL` or `ERROR` entry |

### Logs

| File | Content |
|---|---|
| `tca-<date>.log` | Calls to Turnitin, webhooks, errors, state changes that need attention; also the calls made from the paper page |
| `tca_manuscript-<date>.log` | Manuscript downloads run by `episciences:manuscript:probe` |
| `tca-worker.log` | Output of the worker service |

The API key, signing secret, tokens, names, e-mail addresses and manuscript file names are masked in the TCA log. User ids (UIDs) are not. These files are never deleted by the application: their rotation belongs to the platform's log policy.

### Messages that need action

| Message in the TCA log | Level | Action |
|---|---|---|
| `Turnitin webhooks are not received` | `CRITICAL` | [Webhooks do not arrive](#webhooks-do-not-arrive) |
| `...delete it in the Turnitin console` | `CRITICAL` | Find the submission in the Turnitin console (its metadata hold the DOCID) and delete it |
| `Turnitin webhook not handled: no signing secret configured` | `ERROR` | Set `WEBHOOK_SECRET` on every web server |
| `Turnitin requires the EULA` | `ERROR` | Contact Turnitin: the Crossref agreement waives it |
| `Turnitin check could not be marked FAILED` | `ERROR` | Check the database, then `tca:status` |
| `Turnitin submission not deleted` | `ERROR` | Run the purge again |
| `Turnitin check ended in error` | `WARNING` | [A check ended in `ERROR`](#a-check-ended-in-error) |
| `Turnitin check blocked until tca:retry` | `WARNING` | [A check is `FAILED` or `STALLED`](#a-check-is-failed-or-stalled) |
| `Turnitin checks waiting for the worker for more than 12 hours` | `WARNING` | Start the worker, then `tca:retry <docid>` for those that do not move |
| `Turnitin webhook refused: missing or invalid signature` | `WARNING` | Isolated: ignore. Repeated: the secret differs from the one registered at Turnitin |
| `Turnitin license does not cover some configured options` | `WARNING` | Run `tca:health`; the journal settings page greys out the options not covered |

---

## Incidents

Always start with the state of the check:

```bash
php scripts/console.php tca:status <docid>
```

Add `--refresh` to ask Turnitin immediately instead of waiting for the next poll.

### A check ended in `ERROR`

`ERROR` is final and `tca:retry` does not resume it. `tca:status` shows the code and what to do.

| Code | Cause | New check useful? |
|---|---|---|
| `PROCESSING_ERROR`, or a code missing from this table | Turnitin failed, for example after an outage during the upload | **Yes**: *Start a new check* on the paper page, or `tca:submit` (billed) |
| `MANUSCRIPT_UNAVAILABLE` | No usable file in the repository | Yes, once `episciences:manuscript:probe <docid> -v` finds one |
| `CANNOT_EXTRACT_TEXT` | Scanned or image-only PDF | No, the same file fails again |
| `TOO_LITTLE_TEXT` | Fewer than 20 words | No |
| `TOO_MUCH_TEXT` | More than 2 MB of text | No |
| `TOO_MANY_PAGES` | More than 800 pages | No |
| `FILE_LOCKED` | Password-protected file | No |
| `CORRUPT_FILE` | Damaged file | No |
| `UNSUPPORTED_FILETYPE` | Format not accepted by Turnitin | No |
| `MANUSCRIPT_TOO_LARGE` | File over 100 MB | No |
| `JOURNAL_DISABLED` | The journal switched the check off before the submission was created; nothing was billed | Only once the journal switches it on again |

When the answer is "No", the author must provide a corrected file, usually as a new version of the paper. The paper page offers a new check only when the answer is "Yes".

Turnitin sometimes returns codes it does not document. `InternalServerError` was seen on the test tenant: the upload got an HTTP 500, then the submission failed. A new `tca:submit` worked.

### A check is `FAILED` or `STALLED`

1. Read the reason in `tca:status`.
2. Fix the cause: worker stopped, repository unreachable, disk full, Turnitin outage.
3. Resume the check where it stopped, with *Start the check again* on the paper page or the command below. This never bills a second submission:

```bash
php scripts/console.php tca:retry <docid>
```

After an outage, resume all of them. List them first:

```bash
php scripts/console.php tca:retry --all-failed --dry-run
php scripts/console.php tca:retry --all-failed
```

Use `tca:retry`, never `episciences:queue --transport=tca --retry`: the latter sends the failed **messages** again, but does not resume the **check**, which stays `FAILED` on the paper page.

### A check may already be billed

If the connection breaks while a submission is being created, nobody knows whether Turnitin created it. The application never repeats this call by itself, and `tca:status` shows a caution.

1. Look for the submission in the Turnitin console, by title or DOCID.
2. If it is there, delete it.
3. Resume with `--force`. **This creates a new, billed submission:**

```bash
php scripts/console.php tca:retry <docid> --force
```

### Webhooks do not arrive

Alerted by `Turnitin webhooks are not received` (`CRITICAL`, repeated at each run of `tca:check-pending`): a step
finished at Turnitin without its webhook, and no webhook was received for 24 hours. A partial loss (some webhooks
still arriving) does not raise it. Checks still finish, but slowly: each step waits 30 to 40 minutes for polling.
In order:

1. Send the [unsigned test request](#5-register-the-webhook) from outside the network. It must answer `403`.
2. Check the certificate, firewall and proxy.
3. Run `tca:webhook:register --url=... --dry-run`: the URL must be listed with its three events.
4. Look for `invalid signature` in the TCA log: the secret is not the one registered.

Turnitin sends an event again for about 25 hours, then gives up. Nothing has to be replayed by hand: polling catches up.

### Turnitin is down or in maintenance

Short outages need no action: calls are retried for about 8 hours. For an announced maintenance or a long outage, turn the switch on:

```bash
php scripts/console.php tca:maintenance --on
php scripts/console.php tca:maintenance --off
```

While it is on, nothing is sent to Turnitin and the messages wait in the queue. The switch is a file in `cache/`, which has two consequences:

- web servers and workers must share this directory;
- **do not clear the cache while the switch is on**, as this silently turns it off (clearing `cache/` also drops the cached license, until the next `tca:health`).

Editors see *The similarity check is under maintenance. Try again later.* on the buttons of the paper page.

This is not the [read-only mode](./read-only-mode.md) of the platform, during which the worker must be stopped.

### Change the API key or the webhook secret

**API key:** replace it in `config/pwd.json` on every server, restart the worker, then run `tca:health`.

**Webhook secret:** Turnitin never returns it and it cannot be edited.

1. Delete the webhook in the Turnitin console.
2. Replace `WEBHOOK_SECRET` on every server.
3. Restart the worker.
4. Run `tca:webhook:register` again.

Events sent in between are refused, and polling catches up.

---

## Personal data

### What Turnitin receives

| Data | Sent |
|---|---|
| Manuscript file, its name and the paper title | Yes |
| Author | UID only, never the name or e-mail address |
| Editor who started the check, or who opens the interactive report | UID only (and the interface language, fr or en, for the viewer) |
| Chief editors of the journal | Name and e-mail address (already public on the journal site) |
| Journal, volume, PAPERID, DOCID, submission date | Yes |

The manuscript is **not** added to a Turnitin index, unless its journal ticked *Add the checked manuscripts to the Turnitin index* in its settings. Indexed manuscripts become sources for later checks, including for other journals of the platform and other Turnitin customers. The choice applies when the report is requested; unticking it later does not remove manuscripts already indexed (only `tca:gdpr:purge` deletes them at Turnitin).

### Erasure request (GDPR, article 17)

Erasure cannot be undone, at Turnitin or on the platform.

```bash
# A paper, every version included
php scripts/console.php tca:gdpr:purge --docid=<docid>

# A user: the checks of their papers are erased, and they are removed from the checks they started as an editor
php scripts/console.php tca:gdpr:purge --uid=<uid>
```

1. Run the command and confirm.
2. Read the exit code. With `1`, follow the message:
   - a submission was not erased at Turnitin: run the command again;
   - a submission must be looked for in the Turnitin console: delete it there;
   - report files could not be deleted from the disk (permissions): their paths are in the TCA log. Delete them by hand, or fix the permissions and run the command again **with `--docid`**: a purge by paper finishes the checks already purged, a purge by user no longer finds them.
3. Check with `tca:status <docid>`: the checks are `PURGED`.

A purged check keeps its ids and dates as an audit trail, without UID, score or report. The paper page then says the data were erased and offers no new check: sending the manuscript again is a decision for support (`tca:submit`). Existing TCA log files are not rewritten: they keep UIDs until they are rotated.

### Retention

| Data | Kept | Erased by |
|---|---|---|
| Scores, report PDF, Turnitin submission | 5 years (`--years`) | `tca:retention:purge` |
| Received webhook events | 12 months | `tca:retention:purge` |

The 5 years start at the publication date for a published paper, and at the date of the check for a paper refused, abandoned, deleted or removed. A paper still under review is never purged. Preview a run with `tca:retention:purge --dry-run`.

Report PDFs are stored in `data/<journal code>/files/<docid>/tca/`, which the web server does not expose. Include this directory in the backups: Turnitin keeps its own PDFs for only 14 days.

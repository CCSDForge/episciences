# Turnitin Similarity Check: Operations Guide

How to install, run and repair the Turnitin similarity check (Turnitin Core API, "TCA", under the Crossref Similarity Check agreement). For administrators and support staff.

The options and exit codes of each command are in the [console command reference](./console-commands.md#tcahealth). This guide says which one to use, and when.

---

## The essentials

- **One integration for the whole platform**: one Turnitin tenant, one API key and one webhook URL, shared by every journal.
- **Nothing starts on its own.** Every check is started by a person, and **every new submission is billed**. Resuming a blocked check with `tca:retry` never bills a second submission, except with `--force`.
- **The worker does the work.** Without the `tca` worker, checks stay `QUEUED`. Nothing is lost: they start when the worker does.
- **Webhooks drive the steps, polling covers for them.** If a webhook is lost, `tca:check-pending` asks Turnitin 30 minutes later.

```mermaid
flowchart LR
    Start["tca:submit"] --> Q[("queue: tca")]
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

### 1. Create the tables

Run `src/mysql/2026-11-24-tca-submissions.sql` on the main database. Then create the queue tables:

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

In the Turnitin administration console (*Web & Api* tab, *Preprint sources*), select **"Label and exclude preprint sources"**. With another value, Turnitin ignores our request to exclude preprints, and a manuscript already on arXiv or HAL matches itself. `tca:health` cannot see this setting.

### 4. Start the worker

```bash
sudo systemctl enable --now episciences-worker@tca
```

The worker needs to write in `data/` (report PDFs), `cache/` (maintenance switch) and the log directory. See [Messenger & Async Queues](./messenger-and-queues.md) for the service itself.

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
```

### 7. Run a first check

In production this submission is billed.

```bash
php scripts/console.php episciences:manuscript:probe <docid>
php scripts/console.php tca:submit <docid> --uid=<editor uid>
php scripts/console.php tca:status <docid>
```

`COMPLETE` proves that the credentials, worker and storage work. To prove that the **webhooks** work too, look for `Turnitin webhook received` in the TCA log. Without them the check still ends, but each step waits for the polling.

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
| `tca-<date>.log` | Calls to Turnitin, webhooks, errors, state changes that need attention |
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
| `PROCESSING_ERROR`, or a code missing from this table | Turnitin failed, for example after an outage during the upload | **Yes**: `tca:submit` (billed) |
| `MANUSCRIPT_UNAVAILABLE` | No usable file in the repository | Yes, once `episciences:manuscript:probe <docid> -v` finds one |
| `CANNOT_EXTRACT_TEXT` | Scanned or image-only PDF | No, the same file fails again |
| `TOO_LITTLE_TEXT` | Fewer than 20 words | No |
| `TOO_MUCH_TEXT` | More than 2 MB of text | No |
| `TOO_MANY_PAGES` | More than 800 pages | No |
| `FILE_LOCKED` | Password-protected file | No |
| `CORRUPT_FILE` | Damaged file | No |
| `UNSUPPORTED_FILETYPE` | Format not accepted by Turnitin | No |
| `MANUSCRIPT_TOO_LARGE` | File over 100 MB | No |

When the answer is "No", the author must provide a corrected file, usually as a new version of the paper.

Turnitin sometimes returns codes it does not document. `InternalServerError` was seen on the test tenant: the upload got an HTTP 500, then the submission failed. A new `tca:submit` worked.

### A check is `FAILED` or `STALLED`

1. Read the reason in `tca:status`.
2. Fix the cause: worker stopped, repository unreachable, disk full, Turnitin outage.
3. Resume the check where it stopped. This never bills a second submission:

```bash
php scripts/console.php tca:retry <docid>
```

After an outage, resume all of them. List them first:

```bash
php scripts/console.php tca:retry --all-failed --dry-run
php scripts/console.php tca:retry --all-failed
```

### A check may already be billed

If the connection breaks while a submission is being created, nobody knows whether Turnitin created it. The application never repeats this call by itself, and `tca:status` shows a caution.

1. Look for the submission in the Turnitin console, by title or DOCID.
2. If it is there, delete it.
3. Resume with `--force`. **This creates a new, billed submission:**

```bash
php scripts/console.php tca:retry <docid> --force
```

### Webhooks do not arrive

Checks still finish, but slowly. In order:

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
- **do not clear the cache while the switch is on**, as this silently turns it off.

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
| Editor who started the check | UID only |
| Chief editors of the journal | Name and e-mail address (already public on the journal site) |
| Journal, volume, PAPERID, DOCID, submission date | Yes |

The manuscript is **not** added to a Turnitin index (`add_to_index` is `false`).

### Erasure request (GDPR, article 17)

Erasure cannot be undone, at Turnitin or on the platform.

```bash
# A paper, every version included
php scripts/console.php tca:gdpr:purge --docid=<docid>

# A user: the checks of their papers are erased, and they are removed from the checks they started as an editor
php scripts/console.php tca:gdpr:purge --uid=<uid>
```

1. Run the command and confirm.
2. Read the exit code. With `1`, at least one submission was not erased or must be looked for in the Turnitin console: follow the message, then run the command again.
3. Check with `tca:status <docid>`: the checks are `PURGED`.

A purged check keeps its ids and dates as an audit trail, without UID, score or report. Existing TCA log files are not rewritten: they keep UIDs until they are rotated.

### Retention

| Data | Kept | Erased by |
|---|---|---|
| Scores, report PDF, Turnitin submission | 5 years (`--years`) | `tca:retention:purge` |
| Received webhook events | 12 months | `tca:retention:purge` |

The 5 years start at the publication date for a published paper, and at the date of the check for a paper refused, abandoned, deleted or removed. A paper still under review is never purged. Preview a run with `tca:retention:purge --dry-run`.

Report PDFs are stored in `data/<journal code>/files/<docid>/tca/`, which the web server does not expose. Include this directory in the backups: Turnitin keeps its own PDFs for only 14 days.

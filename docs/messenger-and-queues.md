# Asynchronous Processing & Symfony Messenger Architecture

Episciences uses [Symfony Messenger 7.x](https://symfony.com/doc/current/messenger.html) backed by a **Doctrine DBAL transport** (`doctrine://`) to handle asynchronous background tasks without requiring an external broker like RabbitMQ or Redis.

This architecture replaces legacy MySQL polling tables (`QUEUE_MESSAGE`, `QUEUE_SOLR_INDEX`) with standard message queues, automatic retries with jitter, failure dead-lettering, and dedicated CLI worker daemons.

---

## Architecture Overview

```mermaid
flowchart TD
    subgraph App["Episciences Application (Web / CLI)"]
        Event["Domain Event (publish, edit, enrich)"]
        Dispatcher["BoundedRetryDispatcher (bounded retry)"]
        Event --> Dispatcher
    end

    subgraph MySQL["MySQL Storage (Doctrine DBAL Transport)"]
        QSolr[("messenger_messages (queue: solr_index)")]
        QNext[("messenger_messages (queue: next_revalidation)")]
        QCrossref[("messenger_messages (queue: crossref_deposit)")]
        QFailed[("messenger_failed (Dead-Letter Queue)")]
    end

    subgraph Workers["Daemon Workers (systemd / Docker)"]
        WorkerSolr["Worker: episciences:worker --transport=solr_index"]
        WorkerNext["Worker: episciences:worker --transport=next_revalidation"]
        WorkerCrossref["Worker: episciences:worker --transport=crossref_deposit"]
    end

    subgraph Targets["Target Services"]
        Solr["Apache Solr (/update/json)"]
        Next["Next.js Frontend (/api/revalidate)"]
        Crossref["Crossref deposit API"]
    end

    Dispatcher -->|"enqueue"| QSolr
    Dispatcher -->|"enqueue"| QNext
    Dispatcher -->|"enqueue"| QCrossref

    QSolr --> WorkerSolr
    QNext --> WorkerNext
    QCrossref --> WorkerCrossref

    WorkerSolr -->|"Index / Delete"| Solr
    WorkerNext -->|"POST Cache Tag"| Next
    WorkerCrossref -->|"POST metadata update"| Crossref

    WorkerSolr -.->|"After 5 failed retries"| QFailed
    WorkerNext -.->|"After 4 failed retries"| QFailed
    WorkerCrossref -.->|"After 5 failed retries"| QFailed
```

### Why Separate Transports?

The platform defines four independent transports sharing the same underlying `messenger_messages` table via the `queue_name` column:

1. **`solr_index`**: Heavy document building (aggregating metadata, authors, affiliations, citations, full-text extractions, translations) and sending to Apache Solr.
2. **`next_revalidation`**: Lightweight authenticated HTTP `POST` requests to Next.js ISR cache invalidation endpoints (`/api/revalidate`).
3. **`crossref_deposit`**: Crossref metadata updates of the DOIs already registered, after a metadata change of a published paper. Off unless `DOI.AUTO_UPDATE_ENABLED` is set in `config/pwd.json`; never a first registration (billed), which stays a manual `doi:manage --request`. See [DOI management workflow](doi-management-workflow.md#automatic-metadata-updates).
4. **`tca`**: Turnitin similarity checks of the submitted manuscripts (submission, upload, report and PDF). See the [operations guide](./tca-operations.md).

**Separation rationale:** Isolating transports prevents resource contention. A long Solr document build or Solr server pause will never delay or starve real-time cache invalidations on the public Next.js frontend.

---

## Message Types and Handlers

| Transport | Message Class | Handler Class | Trigger | Action |
|-----------|---------------|---------------|---------|--------|
| `solr_index` | `Episciences\Solr\Indexing\Messenger\Message\IndexPaperMessage` | `IndexPaperMessageHandler` | Paper published, volume/section edited, metadata enriched | Builds Solr document via `DocumentBuilder` and indexes it in Solr |
| `solr_index` | `Episciences\Solr\Indexing\Messenger\Message\DeletePaperMessage` | `DeletePaperMessageHandler` | Paper unpublished or deleted | Sends delete query to Solr |
| `next_revalidation` | `Episciences\Next\Messenger\Message\RevalidateTagMessage` | `RevalidateTagMessageHandler` | Article, volume, section, or menu change | Sends POST to Next.js with cache tag and authentication token |
| `crossref_deposit` | `Episciences\Crossref\Messenger\Message\UpdateDoiMetadataMessage` | `UpdateDoiMetadataMessageHandler` | A change of data sent to Crossref for a paper whose DOI is registered at Crossref: metadata reloaded from the repository (`Episciences_PapersManager::updateRecordData()`), volume, section, publication date, license, ORCID, affiliations or linked data changed from the journal pages, authors, fundings or licenses changed by the enrichment and license commands | Generates the Crossref XML at sending time and sends it as a metadata update through `DoiUpdater`, unless identical to the last deposit |
| `tca` | `Episciences\Tca\Messenger\Message\*` (4 messages) | `Episciences\Tca\Messenger\Handler\*` | Similarity check started, Turnitin webhook, polling | Submits the manuscript to Turnitin, then stores the scores and the report PDF (see the [operations guide](./tca-operations.md)) |

---

## Database Tables & Schema

All messaging state lives in the main application database (`episciences`).

### 1. `messenger_messages`
Standard Symfony Messenger table storing enqueued messages.
- `id` (bigint, auto-increment)
- `body` (longtext): serialized message and envelope stamps
- `headers` (longtext): envelope metadata
- `queue_name` (varchar(190)): `'solr_index'`, `'next_revalidation'`, `'crossref_deposit'` or `'tca'`
- `created_at`, `available_at`, `delivered_at`

### 2. `messenger_failed`
Dead-letter queue table storing messages that exceeded the maximum retry count. Allows manual inspection and retrying.

### 3. Dispatch Failure Tables
- `solr_enqueue_failures`
- `next_revalidation_enqueue_failures`
- `crossref_deposit_enqueue_failures` (column `paperid`)
- `tca_enqueue_failures`

When the database or network fails completely and the producer-side `BoundedRetryDispatcher` cannot write to `messenger_messages` after all retries, the failed envelope is recorded here so it can be re-dispatched once connectivity is restored.

### Initializing Tables
Run the `--setup` command once per transport:

```bash
php scripts/console.php episciences:queue --transport=solr_index --setup
php scripts/console.php episciences:queue --transport=next_revalidation --setup
php scripts/console.php episciences:queue --transport=crossref_deposit --setup
php scripts/console.php episciences:queue --transport=tca --setup
```

---

## Reliability and Retry Strategy

### Producer Side: `BoundedRetryDispatcher`
When dispatching messages from web controllers or CLI scripts:
- Makes up to **3 attempts** if a transient database failure occurs.
- In CLI scripts, waits 100 ms then 300 ms between attempts; a web request retries without waiting, so as not to hold the response.
- Falls back to recording in the transport-specific enqueue failure table if all retries fail.

### Consumer Side: Worker Retries
When consuming messages in `episciences:worker`:
- Each transport has its own exponential retry strategy (`MultiplierRetryStrategy`, defined in its `*Transport` class):

  | Transport | Retries | Delays before each retry | Redelivery timeout |
  |-----------|---------|--------------------------|--------------------|
  | `solr_index` | 5 | 5 s, 15 s, 45 s, 2 min 15, 6 min 45 (multiplier 3, capped at 30 min) | 1 h |
  | `next_revalidation` | 4 | 1 s, 4 s, 16 s, 60 s (multiplier 4, capped at 60 s) | 5 min |
  | `crossref_deposit` | 5 | 1 min, 3 min, 9 min, 27 min, 1 h (multiplier 3, capped at 1 h) | 15 min |
  | `tca` | 13 | 1, 2, 4, 8, 16, 32 min, then 1 h (multiplier 2, capped at 1 h; about 8 h in all) | 4 h |

- **Retry Delay Jitter (Symfony 7.1+)**: Each retry delay is randomized by ±10% to prevent synchronized worker retries.
- Once its retries are exhausted, a message is sent to the `messenger_failed` dead-letter queue. A message whose handler throws an `UnrecoverableMessageHandlingException` goes there at once, without retry.
- `crossref_deposit` waits longer because Crossref limits the deposit rate, and an update sent later is still useful. A deposit refused by a deposit rule, or an invalid XML, goes straight to `messenger_failed`.
- `tca` covers the longest documented Turnitin maintenance window (about 8 hours). The HTTP retries of the Turnitin client happen inside each delivery.

---

## Operations & Production Deployment

Workers **must run continuously** under a process supervisor. A periodic cron tick is not sufficient.

### Systemd Service Configuration

A template systemd unit is provided in [`src/php-fpm/episciences-worker@.service`](../src/php-fpm/episciences-worker@.service).

1. **Install the service template:**
   ```bash
   sudo ln -sf /var/www/htdocs/src/php-fpm/episciences-worker@.service /etc/systemd/system/episciences-worker@.service
   sudo systemctl daemon-reload
   ```

2. **Enable and start the Solr, Next and Turnitin workers:**
   ```bash
   sudo systemctl enable --now episciences-worker@solr_index
   sudo systemctl enable --now episciences-worker@next_revalidation
   sudo systemctl enable --now episciences-worker@tca
   ```
   Automatic Crossref updates also need, once `DOI.AUTO_UPDATE_ENABLED` is on:
   ```bash
   sudo systemctl enable --now episciences-worker@crossref_deposit
   ```
   This worker refuses to start without the Crossref credentials (`DOI.LOGIN`, `DOI.PASSWORD`, `DOI.API`); with the
   switch off, it runs and drops the queued messages without sending anything.

3. **Monitor logs and status:**
   ```bash
   sudo systemctl status episciences-worker@solr_index episciences-worker@next_revalidation episciences-worker@crossref_deposit episciences-worker@tca
   sudo journalctl -u episciences-worker@solr_index -f
   ```

4. **Resource Management:**
   Each worker process stops, and is restarted by systemd (`Restart=always`), after:
   - Running for `--time-limit=3600` seconds (1 hour)
   - Exceeding `--memory-limit=512M` (256M for the `next_revalidation` worker in docker-compose)

### Docker Compose (Development)

In local development (`docker-compose.yml`), two services run the workers automatically:
- `worker-solr-index`
- `worker-next-revalidation`

Both share the `php-fpm` container image and start with `make up` or `make dev-setup`.

The `tca` worker (Turnitin similarity checks) has a service, `worker-tca`, but it does not start with them: every
check is billed by Turnitin. Start it on purpose, with sandbox credentials in `config/pwd.json`:
`docker compose --profile tca up -d worker-tca`, and stop it with `docker compose --profile tca stop worker-tca`.

No `crossref_deposit` worker runs in development: a deposit must never reach the Crossref production API from a
development environment. To try it, point `DOI.API` to the Crossref test API and run
`php scripts/console.php episciences:worker --transport=crossref_deposit --limit=1` by hand.

---

## Queue Administration & Troubleshooting

Use the [`episciences:queue`](./console-commands.md#episciencesqueue) CLI command:

### Check Queue Statistics
```bash
php scripts/console.php episciences:queue --transport=solr_index --stats
php scripts/console.php episciences:queue --transport=next_revalidation --stats
php scripts/console.php episciences:queue --transport=crossref_deposit --stats
```

### Inspect and Retry Dead-Letter Messages
```bash
# List failed messages
php scripts/console.php episciences:queue --transport=solr_index --list-failed

# Retry a specific failed message by ID
php scripts/console.php episciences:queue --transport=solr_index --retry=<message-id>

# Retry the failed messages in a single PHP process (at most --limit, default: 500)
php scripts/console.php episciences:queue --transport=solr_index --retry-all
php scripts/console.php episciences:queue --transport=solr_index --retry-all --limit=100
```

### Inspect and Recover Producer Dispatch Failures
```bash
# List enqueue failures
php scripts/console.php episciences:queue --transport=solr_index --list-dispatch-failures

# Retry dispatching to the main queue
php scripts/console.php episciences:queue --transport=solr_index --retry-dispatch-failure=<id>
```

### Interplay with Read-Only Maintenance Mode
During scheduled maintenance (`docs/read-only-mode.md`), database write queries are forbidden. Stop the workers before maintenance begins:
```bash
sudo systemctl stop episciences-worker@solr_index episciences-worker@next_revalidation episciences-worker@crossref_deposit episciences-worker@tca
```
Restart them once maintenance completes. The Turnitin switch `tca:maintenance` is a separate mechanism: it keeps the
`tca` worker running and defers its messages during a Turnitin maintenance, without any read-only database.

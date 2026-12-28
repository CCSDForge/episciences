# Turnitin Similarity Check: production deployment

The runbook for putting the Turnitin integration into production: what to check before, how to validate on
staging, the deployment itself, the checks after, and how to switch it off. The installation steps themselves are
in the [operations guide](./tca-operations.md#installation); this page says when and in which order to run them.

Every check sent to the production tenant is billed. Nothing is sent on its own: after the deployment, every
journal has the check switched off until a chief editor switches it on.

## 1. Go / no-go

Do not deploy to production until every line is ticked.

| # | Check | Who |
|---|---|---|
| 1 | The Turnitin certification of the integration is passed | CCSD, Turnitin |
| 2 | The production tenant URL and API key are received, and stored only in `config/pwd.json` | CCSD |
| 3 | In the Turnitin console of the **production** tenant, *Web & Api* tab, *Preprint sources* is set to **"Label and exclude preprint sources"** | CCSD |
| 4 | The integration version declared at the certification matches `TcaConfig::INTEGRATION_VERSION` (`1.0.0`), sent in the `X-Turnitin-Integration-Version` header. It does not change with deployments: raise it only when the calls to Turnitin change, and tell Turnitin | CCSD |
| 5 | The staging validation (section 2) passed, **with real Turnitin webhooks** | CCSD |
| 6 | The portal host is reachable from the Internet over HTTPS with a valid certificate, and nothing in front of it (proxy, firewall, WAF) rejects `POST /tca/webhook` | CCSD |
| 7 | `cache/` is shared by every web server and worker host (maintenance switch, cached license) | CCSD |
| 8 | `data/<journal code>/files/<docid>/tca/` is in the backups: Turnitin deletes its report PDFs after 14 days | CCSD |
| 9 | `logs/tca-*.log` are rotated and deleted by the platform log policy: they keep user ids (UIDs) | CCSD |
| 10 | The journals are informed: iThenticate v1 stops on 31 December 2026, and each chief editor must switch the check on in the journal settings | CCSD |

## 2. Validate on staging

Use the **test** tenant on staging, never the production one. Run the [installation](./tca-operations.md#installation)
steps 1 to 8 there, then check each line:

| Check | How | Expected |
|---|---|---|
| Credentials and license | `sudo -u www-data php scripts/console.php tca:health` | Ends with `[OK]` |
| Webhook route | `curl -i -X POST -d '{}' https://<portal host>/tca/webhook` | `403` (unsigned request) |
| Full cycle from the interface | Switch a test journal on, then *Start the Turnitin plagiarism check* on a paper | Score shown within minutes, without reloading the page |
| Real webhooks | `grep 'Turnitin webhook received' logs/tca-<date>.log` | One line per event: `SUBMISSION_COMPLETE`, `SIMILARITY_COMPLETE`, `PDF_STATUS` |
| Interactive report and PDF | The two buttons of the panel | The viewer opens in a new tab; the PDF downloads |
| Access rights | Open the paper as an editor not assigned to it | No Turnitin panel |
| Polling backstop | Block `POST /tca/webhook` for a while (for example at the proxy), start a check, wait 30 to 40 minutes | `tca:check-pending` moves the check on |
| Maintenance switch | `tca:maintenance --on`, start a check, then `--off` | Nothing sent while on; the check goes on after `--off` |

A check that ends with a score but **without** any `Turnitin webhook received` line means the webhooks do not reach
the platform: fix it before production (see [Webhooks do not arrive](./tca-operations.md#webhooks-do-not-arrive)).

## 3. Deployment day

1. **Deploy the code** as usual.
2. **Run the [installation](./tca-operations.md#installation) steps 1 to 6** with the production values: tables,
   credentials on every web server and worker host, `tca:health` as `www-data`, worker, webhook registration,
   cron jobs.
3. **Check:**
   ```bash
   sudo -u www-data php scripts/console.php tca:health
   systemctl is-active episciences-worker@tca
   php scripts/console.php episciences:queue --transport=tca --stats
   curl -i -X POST -d '{}' https://<portal host>/tca/webhook   # 403
   ```
4. **Run one billed check** on a real paper of a pilot journal, from its paper page
   ([installation step 8](./tca-operations.md#8-run-a-first-check)). Follow it with `tca:status <docid>` until
   `COMPLETE`, and check that `Turnitin webhook received` appears in the TCA log.
5. **Tell the journals** that they can switch the check on.

The deployment needs no downtime: until a journal switches the check on, nothing calls Turnitin.

## 4. Later deployments: restarting the worker

The worker does not stop cleanly on `SIGTERM`: `systemctl restart` stops it at once, even in the middle of a
message. A check stopped while its Turnitin submission was being created stays blocked, and needs a check in the
Turnitin console (see [A check may already be billed](./tca-operations.md#a-check-may-already-be-billed)).
The hourly recycling of the worker (`--time-limit=3600`) is safe: it only stops between two messages.

To restart it safely during a deployment:

```bash
php scripts/console.php tca:maintenance --on     # the worker stops sending; queued messages wait
tail -f logs/tca-<date>.log                      # wait until no Turnitin call is in progress (a few seconds to minutes)
sudo systemctl restart episciences-worker@tca
php scripts/console.php tca:maintenance --off
```

Do not clear `cache/` while the switch is on: the switch is a file in it.

## 5. After the deployment

| When | Check | Alert when |
|---|---|---|
| Same day | `tca:status <docid>` of the first checks | A check stays in the same state for more than an hour |
| Same day | `grep -c 'Turnitin webhook received' logs/tca-<date>.log` | `0` while checks ended: webhooks do not arrive |
| Next day | `episciences:queue --transport=tca --stats` | Failed messages, or pending messages that keep growing |
| Next day | `grep -e CRITICAL -e ERROR logs/tca-<date>.log` | Any line: see [Messages that need action](./tca-operations.md#messages-that-need-action) |
| Next day | `tca:retry --all-failed --dry-run` | Any `FAILED` or `STALLED` check |
| One week | The cron jobs ran: `tca:check-pending` every 10 minutes, `tca:retention:purge` and `tca:health` every night | A missing run |

Then follow the [monitoring](./tca-operations.md#monitoring) of the operations guide.

## 6. Switching it off

From the lightest to the strongest. Checks already done stay billed whatever is done here.

| Situation | Action | Effect |
|---|---|---|
| One journal does not want it | A chief editor unticks *Enable the Turnitin similarity check for this journal* | No new check for that journal; its existing reports stay visible. A check still waiting for the worker ends without anything sent |
| Turnitin is down, or a problem is being investigated | `tca:maintenance --on` | Nothing is sent to Turnitin for any journal; messages wait in the queue; webhooks are still recorded. `--off` resumes everything |
| Stop the integration for a longer time | `tca:maintenance --on`, then `sudo systemctl disable --now episciences-worker@tca`, and remove the three cron jobs | Nothing runs. Checks in progress resume when the worker is started again |
| Roll the code back | Redeploy the previous version | The `tca_*` tables and the `TCA` section of `pwd.json` can stay: the previous version ignores them. Turnitin keeps calling the webhook and retries for about 25 hours; after redeploying this version, `tca:check-pending` catches up on the missed events |

Do not drop the `tca_*` tables after real checks: they hold the Turnitin submission ids needed to delete the
submissions at Turnitin (GDPR erasure, 5-year retention).

## 7. Known limits at the time of writing

- **Worker stop**: no clean stop on `SIGTERM` (section 4). Handling it belongs to `episciences:worker`, shared by
  every queue.
- **One worker**: retries of Turnitin calls wait inside the worker (up to about 2.5 minutes per call), so a slow
  Turnitin or repository delays the checks of every journal. Several `tca` workers are supported: the database
  guarantees one open check per paper version, every state change is conditional, and a second message for a check
  whose submission is being created (`CREATING` for less than an hour) is put back in the queue for an hour instead
  of blocking the check. This is covered by tests simulating two workers, not yet by a run with two real workers.

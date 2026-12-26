# racoon-ops / evidence

Small local ops kit for racoon. It is intentionally conservative: it does
not copy raw user, report, or payload stores into evidence bundles by default.

## Commands

Collect an evidence bundle:

```bash
python3 ops/evidence.py collect
```

Latest bundle goes to:

```text
../racoon-evidence/evidence-YYYYMMDDTHHMMSS/
```

Verify a bundle:

```bash
python3 ops/evidence.py verify ../racoon-evidence/evidence-YYYYMMDDTHHMMSS
```

Quick status (data files, permissions, latest evidence, app reachability):

```bash
python3 ops/status.py
```

Quarantine `.bak-*` files (dry run by default):

```bash
python3 ops/quarantine.py
python3 ops/quarantine.py --apply --days 30
```

List quarantine bundles and expiry:

```bash
python3 ops/quarantine.py list
```

## What is included

- SHA-256 and size for selected code/config files, copied into `files/`.
- Data counts/summaries only: reports total/last 24h/by payload, payloads, users count, notes count.
- Smoke test `.md` reports copied; raw smoke JSON and collector logs are indexed by hash but not copied.
- Environment info: Python/platform/hostname/time.

## What is excluded by default

- `users.json`, `payloads.json`, `reports.json`, `notes.json` raw contents.
- Cookies, DOM, localStorage/sessionStorage values.
- Raw collector logs.
- Any file not listed in `ops/evidence.py`.

This keeps the evidence bundle useful for reproducibility without turning it into
a second sensitive data store. If you need raw reports, keep them in the protected
data directory and use a separate controlled backup/restore procedure.

## Retention

Suggested:

- Evidence bundles: 30–90 days, depending on need.
- Quarantine: 30 days by default; `--days` changes it.
- Verify bundles after restore/migration before relying on them.

Quarantine is dry-run until `--apply` is used. `quarantine.py list` shows expiry.

## Not included yet

- Automated backup/restore drill.
- Dashboard widget for evidence status.
- Architecture-as-map/bubble dashboard.

Those are later stages. Run `ops/status.py` after changes; it checks the data
files, permissions, latest evidence, and local app reachability.

## Page monitor (`page_monitor.py`)

Detects content changes on a list of URLs and records a history in
`../racoon-data/page_monitor.sqlite3`. Inspired by ScopeSentry's page monitoring
(hash + similarity between responses), adapted to racoon: stdlib only, no
external services, optional Telegram alerts.

```bash
python3 ops/page_monitor.py init      # seed baseline, no alerts
python3 ops/page_monitor.py run        # one pass (cron friendly)
python3 ops/page_monitor.py watch      # loop every interval_seconds
python3 ops/page_monitor.py list
python3 ops/page_monitor.py history <url> --limit 20
python3 ops/page_monitor.py stats
python3 ops/page_monitor.py targets
python3 ops/page_monitor.py prune --keep 50 [url]   # prune to retention (default 100)
python3 ops/page_monitor.py clear <url>              # delete snapshots, keep target
python3 ops/page_monitor.py clear <url> --remove-target  # also delete from config
python3 ops/page_monitor.py clear --all              # delete all snapshots
python3 ops/page_monitor.py test-alert
```

Config: `ops/page_monitor.json` (targets, interval, timeout, threshold,
history, rate limit). Storage default: `../racoon-data/page_monitor.sqlite3`.
Override the config path with `RACOON_PM_CONFIG` and the data directory with
`RACOON_DATA_DIR` (also honoured by the PHP helper in the WAF console).

The monitor normalizes request-scoped noise before comparing: Cloudflare
email-protection hashes, `ray=`/challenge params, `__CF$cv$params`, the
cloudflareinsights beacon script, and CDN build hashes in `/cdn-cgi/scripts/<hash>/`.
Without this, every run would look "changed". A change is similarity below
`similarity_threshold` or a status/final-URL/title change. Alerts are rate-limited
per target and go to Telegram when credentials exist (env or
`../racoon-data/telegram.json`, same as `app/lib/telegram.php`), otherwise to
`../racoon-data/page_monitor_alerts.log`.

Scheduling: the installer adds this entry when run with `--enable-monitor` (idempotent, with a crontab backup). Otherwise a user crontab entry can be installed from `ops/page_monitor.cron` (every 5 minutes); edit that file and run `crontab ops/page_monitor.cron`, or use a systemd timer. Either way the script takes an exclusive lock so runs never overlap, and read-only commands (`list`, `history`, `stats`) skip the lock. Cron output goes to `../racoon-data/page_monitor.cron.log` - rotate it with your usual logrotate rule, or point the cron line elsewhere.

Dashboard: `/waf?tab=monitor` (admin-only, inside the racoonwanWAF console)
shows latest state per target, history, recent changes, and action buttons
(add, clear history, remove permanently, retention/prune). Candidates for new
targets come from the same SQLite/JSON history the dashboard already uses:
`reports.json`/`alerts.json`, `skyx/jobs/*.json`, `skyx/reports/*.json`,
`waf/sites.json`, `nexus/last-batch.json`, and the current monitor config.
`/monitor` is a thin 302 admin-only redirect to that tab, so old bookmarks
keep working. The console is local-only (on this machine
http://127.0.0.1:8099/waf?tab=monitor, login at /manage) and is not exposed
through the public collector tunnel.

### WhatsApp alerts (Meta Cloud API)

Alerts try `alert_channels` in order (default telegram, whatsapp, log). Create a
WhatsApp Business account / Meta app with the WhatsApp product, then copy the
phone number ID and an access token with `whatsapp_business_messaging` into a
file outside the repo, e.g. `../racoon-data/whatsapp.json` (copy
`ops/whatsapp.example.json`, `chmod 600`):

```json
{
  "access_token": "***",
  "phone_number_id": "1234567890",
  "to": "6281234567890",
  "api_version": "21.0",
  "template": null
}
```

`to` is the recipient in E.164 without `+` (your own number, must be on WhatsApp).
Env works too: `WHATSAPP_ACCESS_TOKEN`, `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_TO`.
Test with `python3 ops/page_monitor.py test-alert`; it prints the channel and a
temp copy, and never writes the live alert log.

Caveat: free-form text is only allowed within 24h of the last message from you.
Outside that window Meta rejects with 131047/470, so use a pre-approved template
with one body variable and set `template: {"name": "racoon_alert", "language": "en"}`
(the whole alert is passed as that single parameter). If you use a gateway like
Fonnte/Wablas instead, say which HTTP API and I will adapt `whatsapp_send`.
For a clickable dashboard link, expose `/waf?tab=monitor` behind auth and set
`dashboard_url` in `ops/page_monitor.json`; a `127.0.0.1` link will not open on
your phone.

Tests: `python3 tests/test_page_monitor.py` (17/17: normalization, similarity, budget, rate limit, WhatsApp text/template payload, error capture, channel order, test-alert using a temp log, CLI clear/remove commit, and orphan cleanup respecting an empty config), `python3 tests/test_install_monitor_cron.py` (2/2: idempotent cron install and dry-run no-write), and `php tests/test_page_monitor_ui.php` (31/31: target validation, history collection from all sources, clear/prune/retention, `/monitor` redirect, template rendering, and ID/EN key parity). No external network and no writes to the real data directory.

## Not included yet

- Automated backup/restore drill.
- Dashboard widget for evidence status.
- Architecture-as-map/bubble dashboard.

Those are later stages. Run `ops/status.py` after changes; it checks the data
files, permissions, latest evidence, and local app reachability.

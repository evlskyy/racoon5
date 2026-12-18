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
# Plugins — racoon⁵

Plugin code lives outside the PHP docroot (default:
`/var/lib/racoon/plugins`). PHP only reads manifests and the tiny
`registry.json`; the Python runtime imports and fires hooks. A broken plugin is
logged and skipped, never allowed to crash the proxy.

## Layout

```
plugins/
  runtime.py                 # validator, loader, hook host, CLI
  registry.json              # enabled plugin IDs
  logs/<plugin-id>.log
  skyproxy/scope-guard/
    plugin.manifest.json
    plugin.py
    config.json              # optional overrides (mode/allow/deny)
  nexus/case-file/
    plugin.manifest.json
    plugin.py
    data/<plugin-id>/cases.json
```

## Manifest (minimum)

```json
{
  "schema_version": "1.0",
  "id": "com.example.plugin",
  "name": "Example Plugin",
  "version": "1.0.0",
  "host": "skyproxy",
  "api_version": "1.0",
  "entry_point": "plugin.py",
  "hooks": { "skyproxy.request.before": "on_request_before" },
  "permissions": [],
  "settings": { "mode": "log" }
}
```

Rules:

- `id` must match `[a-z0-9][a-z0-9._-]{2,127}`.
- `version` must be semver; `host` one of `skyx`, `skyproxy`, `nexus`, `payloads`.
- `entry_point` must be a relative `.py` file inside the plugin directory.
- `hooks` is a non-empty object mapping a hook name to a method name.
- `permissions` must be from the known set; unknown permissions invalidate the
  manifest.
- `settings` are defaults; an optional `config.json` in the plugin directory
  overrides them.

Hooks receive a JSON-serializable dict and may return a replacement dict.
Returning `False` from a filter hook stops the chain; returning a dict with
`blocked: true` from a `*.request.before` hook produces a synthetic response
(`status`, `body`, `headers`) without contacting the upstream/client.

## CLI

Python runtime (all commands):

```bash
python3 /var/lib/racoon/plugins/runtime.py validate
python3 /var/lib/racoon/plugins/runtime.py list
python3 /var/lib/racoon/plugins/runtime.py info <plugin-id>
python3 /var/lib/racoon/plugins/runtime.py enable <plugin-id>
python3 /var/lib/racoon/plugins/runtime.py disable <plugin-id>
python3 /var/lib/racoon/plugins/runtime.py logs <plugin-id> --limit 100
python3 /var/lib/racoon/plugins/runtime.py run <plugin-id> \
  --hook <hook> --input payload.json
```

`validate` exits non-zero when any manifest is invalid; `--json` gives machine
output. `run` is useful for debugging a hook with a sample payload.

PHP registry/CLI:

```bash
php bin/plugins.php validate [--json]
php bin/plugins.php list
php bin/plugins.php info <plugin-id>
php bin/plugins.php enable <plugin-id>
php bin/plugins.php disable <plugin-id>
php bin/plugins.php logs <plugin-id> --limit 100
```

Set `RACOON_PLUGIN_DIR` to point at another plugin directory.

## Web UI

`plugins.php` (linked from the top nav) lists plugins, shows manifest settings,
permissions, hooks, errors, and the last 120 log lines. Enable/disable writes
`registry.json` and redirects back with a flash message.

## SkyProxy integration

Persistent relay:

```bash
python3 proxy/skyProxy.py serve \
  --cert cert.pem --key key.pem \
  --plugins --plugin-dir /var/lib/racoon/plugins
```

Lab proxy (config file):

```json
{
  "plugins": {
    "enabled": true,
    "dir": "/var/lib/racoon/plugins"
  }
}
```

`proxy/skyProxy.py` calls `skyproxy.request.before` before every proxied request and
adds `X-SkyProxy-Plugin` when a plugin blocks. `proxy/skyproxy_lab.py` does the same
and records `plugin_blocked` events when an audit log is enabled.

Useful hardening flags on `serve`:

- `--health-port PORT` — JSON status (`clients`, `pending`, `plugins`).
- `--webhook URL` / `--webhook-secret SECRET` — signed lifecycle events.
- `--db FILE` — SQLite audit log (`client_connected`, `client_disconnected`,
  `plugin_blocked`, `secret_suspected`).
- `--secret-scan` — scan proxied bodies for credential-shaped data and log
  hash-only fingerprints; it never logs the secret value.
- `--ws-origin-allow "https://app.example,https://lab.example"` — restrict
  WebSocket origins.

## Bundled plugins

- `skyproxy/scope-guard` — allow/deny host scope with wildcard support
  (`*.example.com` matches subdomains but not the apex). Default `log` mode;
  set `mode: "enforce"` to return a synthetic 403.
- `nexus/case-file` — group reports/flows into per-payload/per-host cases and
  write `cases.json` on `nexus.report.build`.
- `cbh-skill-map` (host: `skyx`) — fires on the `skyx.report.enrich` hook of
  every skyX uniform report (`skyx_report.write_job_reports`). It maps each
  finding text to the Claude-BugHunter attack-class -> `hunt-*` skill table
  (from `engine/skill_map.py`) and applies the triage-validation 7-Question
  Gate / NEVER SUBMIT advisory (from `skills/triage-validation/SKILL.md`).
  Advisory-only: findings, severities and the report schema are unchanged;
  it also writes a `cbh-skill-map.md` sidecar next to `job-report.json`.

## Security notes

- Plugin manifests are validated before loading; invalid manifests are reported,
  not executed.
- PHP does not `include` plugin code. Only the Python runtime imports `plugin.py`.
- Keep plugin permissions minimal. `filesystem:write` is required by the case
  file plugin; the scope guard needs no permissions.
- Plugin logs can contain request metadata. Treat them as sensitive and rotate
  or restrict access to the plugin directory.

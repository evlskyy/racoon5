# Changelog

All notable changes to racoon⁵ are documented here. This file is updated whenever behavior, configuration, or documentation changes.

## [Unreleased] - 2026-12-24

### Fixed

- **skyX data directory consistency** — `skyx_worker.py` and `skyx_queue.py` now resolve `racoon-data/` next to the repo root, matching the PHP application for both bare-metal and Docker (`/var/www/racoon-data`).
- **skyX dashboard job actions** — delete and cancel actions in `app/skyx.php` use the configured data paths instead of hardcoded relative paths, and spawned workers receive `SKYX_DATA` explicitly.
- **skyX worker execution** — the worker now falls back to generic skyX install locations (`SKYX_HOME`, `~/skyX⁵`, `~/skyX`) and to the current Python interpreter; `Popen` failures mark the job `failed` instead of leaving it stuck as `running`.
- **Plugin loading** — the default `RACOON_PLUGIN_DIR` reads `racoon-data/plugins/`, with a fallback to `plugins-src/` when no registry is installed in the data directory yet.
- **Backups** — backups include plugin sources/configuration in addition to the full data tree.
- **Health checks** — `ops/status.py` probes the configured panel path and treats HTTP error responses as reachable; `ops/ecosystem-health.sh` reads the active Cloudflare tunnel config, reports failed systemd user units, and checks WAF/racproxy units; `bin/status.sh` now covers `racoon-skyx`, `racoon-waf`, and `racoon-racproxy`.

### Added

- `INSTALL.md` — install guide covering first admin creation via CLI, data/plugin locations, permissions, verification, and updates.
- `CHANGELOG.md` — public change history.

### Documentation

- Updated `README.md` and `README.id` with links to `INSTALL.md` and `CHANGELOG.md`, and documented that the first admin account is created through the local CLI rather than a web setup page.

### Security

- Data directories and sensitive JSON files should remain owner-only (`700`/`600`).
- No runtime data, `.env` files, credentials, or private paths are stored in the repository.

# Changelog

All notable changes to racoon⁵ are documented here. This file is updated whenever behavior, configuration, or documentation changes.

## [0.2.0] - 2026-12-31

### Added
- **Nexus interactive bubble graph:** replaced the oversized static radial graph with a bounded interactive bubble diagram — drag to pan, scroll or use the buttons to zoom, reset the view, and click/focus a node for a detail panel. Ring layout and the SVG viewBox are computed from the real node bounds, so outer bubbles are never clipped.
- **Recent attacks deletion:** admins can delete attack JSON files from the Nexus overview. The handler is admin-only, CSRF-protected, validates the filename, and resolves the target with `realpath` inside `racoon-data/nexus/attack/`.
- **Centered delete confirmation modal:** the native browser `confirm()` on the Recent attacks table is replaced by an in-page modal centered in the viewport, with backdrop/Escape/cancel dismissal, focus restoration, and Indonesian/English labels.
- **racun mascot pack:** twelve transparent PNG expressions/poses (`ceria`, `dadah`, `kecewa`, `lemes`, `netral`, `ngakak`, `pura-pura-mati`, `racun-duduk`, `sakit`, `senyum`, `takut`, `tidur`), the `racoon5` brand icon, and the pose source archive `maskot-racun-semua-pose-v2.zip`; a static, non-wrapping login composition of brand icon + `pura-pura-mati` + `racun-duduk` (only the middle mascot links to the viewer); mascot empty states on dashboard, reports, and sessions; and an interactive viewer at `app/assets/maskot/viewer.html` (mirrored at `docs/maskot-racun.html`).
- **Community files:** `CONTRIBUTING.md`, `SECURITY.md` with private vulnerability reporting, GitHub issue templates, README badges, and a Community section.
- Indonesian/English translations for the command palette and all new Nexus delete/modal strings.

### Changed
- Polished spacing and control sizing through the globally loaded `app-polish.css` plus page-specific styles for admin, API keys, settings, reports, report detail, WAF console, and login; the reports table columns (URL/PAYLOAD/IP/BROWSER/TIME) are no longer cramped (`reports-polish.css`).
- Synced the WAF console stylesheets and shipped the missing polish assets; WAF overview and monitor show clearer empty states and hide empty tables.
- The login `<title>` renders as `racoon⁵` only; in Nexus the duplicate hero action-button row (Surface / JS-API / Report / Lab / Telemetry / Agent shortcuts that repeated the tab bar) and the redundant layout page title above the "Attack surface hub" heading were removed. The seven-tab bar is unchanged: Overview, Surface, JS/API, Report, Lab, Telemetry, Agent.
- Bumped cache-busting query versions for updated stylesheets (`reports-polish.css?v=2`, `nexus.css?v=4`).

### Fixed
- Fixed malformed "Open" link markup (a missing tag-closing `>` made the translated label parse as a bogus attribute) in the Nexus Recent attacks, JS/API recent-files, and Telemetry snapshots tables; the labels render again and the links open their detail views.
- Fixed Nexus graph overlap, outer-node clipping, and drag/zoom coordinate handling across small and large node sets.
- Fixed Nexus language detection to use `lang_current()`; the previously referenced `app_lang()` helper did not exist.
- Localized delete handler flash/error messages and fixed the `:file` placeholder mismatch.

### Documentation
- Added the mascot asset license/attribution notice and a Mascot section to `README.md` and `README.id`; the original README structure and install instructions are unchanged.

## 2026-12-25

### Added
- Added an optional Page Monitor: `ops/page_monitor.py` polls configured target pages on a schedule, stores snapshots and similarity scores in `racoon-data/page_monitor.sqlite3`, prunes history, and rate-limits alerts.
- The monitor is served from the admin-only monitor tab in the racoonwanWAF console (`/waf?tab=monitor`); the legacy `/monitor` route (`app/page_monitor.php`) 302-redirects there and is excluded from the public collector edge.
- Added configurable alert channels (WhatsApp Cloud API, Telegram, log) with `test-alert` using a temporary log, plus crontab and config templates in `ops/`.
- Added `tests/test_page_monitor.py` covering normalization, similarity, history pruning, rate limiting, WhatsApp payloads, error capture, channel order, and `test-alert` isolation.
- Documented the optional monitor in `README.md`, `README.id`, `CHANGELOG.md`, `INSTALL.md`, and the installer's post-install notes.
- **Monitor admin console:** moved the monitor UI into the racoonwanWAF console as an admin-only tab (`/waf?tab=monitor`; `/monitor` 302-redirects there), with add-target, clear-history (per target/all), prune-to-retention, retention settings, and permanent removal. All mutations require `require_admin()` plus `csrf_check()`; permanent removal deletes the target from `ops/page_monitor.json` and from its SQLite rows (snapshots, alert state, target), and removing a target from the config cleans its orphan rows on the next run.
- **History-backed candidates:** monitor suggestions now include payload/collector reports (dict-shaped records included), alerts, skyX jobs/reports, WAF hosts, Nexus batches, and existing monitor targets.
- **Maintenance CLI:** `targets`, `prune --keep`, `clear <url>`, `clear --all`, and `clear --remove-target`, plus `RACOON_DATA_DIR`/`RACOON_PM_CONFIG` overrides, orphan cleanup in `run_cycle`, and `tests/test_page_monitor_ui.php` (31 checks: validation, source collection, clear/prune/retention, redirect, template render, i18n parity).
- Updated `README.md`, `README.id`, `INSTALL.md`, `ops/README.md`, and `install.py` post-install notes; the installer still includes the monitor files but does not enable cron.

### Fixed
- The legacy `/monitor` route no longer renders a page; it 302-redirects to the admin monitor tab in the WAF console.
- Fixed orphan cleanup in `run_cycle` skipping when the configured target list is empty, so an accidental empty config cannot wipe history; regression-tested alongside CLI clear/remove commit handling. Backend tests: 17/17.

### Security
- Credentials stay outside the repository (`racoon-data/whatsapp.json`, chmod 600, or environment variables); templates contain placeholders only.
- Crontab template uses generic install paths, tests use synthetic phone numbers, and `.vscode/` plus `whatsapp.json` are gitignored so local editor/config/credential files are never committed.
- Runtime data (`racoon-data/`, SQLite databases, `*.local.json`, `.env`) remains excluded from Git.

## [Unreleased] - 2026-12-24

### Fixed

- **skyX data directory consistency** — `skyx_worker.py` and `skyx_queue.py` now resolve `racoon-data/` next to the repo root, matching the PHP application for both bare-metal and Docker (`/var/www/racoon-data`).
- **skyX dashboard job actions** — delete and cancel actions in `app/skyx.php` use the configured data paths instead of hardcoded relative paths, and spawned workers receive `SKYX_DATA` explicitly.
- **skyX worker execution** — the worker now falls back to generic skyX install locations (`SKYX_HOME`, `~/skyX⁵`, `~/skyX`) and to the current Python interpreter; `Popen` failures mark the job `failed` instead of leaving it stuck as `running`.
- **Plugin loading** — the default `RACOON_PLUGIN_DIR` reads `racoon-data/plugins/`, with a fallback to `plugins-src/` when no registry is installed in the data directory yet.
- **Backups** — backups include plugin sources/configuration in addition to the full data tree.
- **Health checks** — `ops/status.py` probes the configured panel path and treats HTTP error responses as reachable; `ops/ecosystem-health.sh` reads the active Cloudflare tunnel config, reports failed systemd user units, and checks WAF/racproxy units; `bin/status.sh` now covers `racoon-skyx`, `racoon-waf`, and `racoon-racproxy`.
- **Beacon collection flags** — collection settings in the payload configuration are now authoritative. A client request cannot re-enable disabled DOM, localStorage, cookies, extra, referer/UA, CSP, screenshot, spider, persistent, or attach fields, and restricted payloads reject attach calls for disabled fields.
- **Probe report headers** — probe reports now save Referer and User-Agent headers according to the payload's `collect` settings, so disabled header collection stays empty.
- **Report owner fallback** — reports and alerts from payloads without an `owner_id` now fall back to the account with role `admin` first, keeping the legacy `username=admin` fallback for older data.
- **Telegram security alerts** — alert messages are sent as plain text and control characters are stripped, instead of HTML-escaping values such as `&` or `<`.
- **Collector bundle** — rebuilt `app/assets/collector-built.js` from the collector source. Note: one duplicate `data.rac_at = tok;` assignment was removed in the non-retry path, but the retry path (dom/screenshot with body cap) still contains a duplicate `data.rac_at = tok;` assignment.
- **Dashboard header** — removed the duplicate right-side `racoon⁵` text label from the topbar; the logo image remains as the brand mark.
- **Report share UI** — the share creation form, its create button, and the no-share message are no longer rendered on the report page; the unused share creation/empty translations are removed too. Existing share links remain visible, and the share link card/action appear only when at least one share exists.

### Added

- `INSTALL.md` — install guide covering first admin creation via CLI, data/plugin locations, permissions, verification, and updates.
- `CHANGELOG.md` — public change history.

### Documentation

- Updated `README.md` and `README.id` with links to `INSTALL.md` and `CHANGELOG.md`, documented CLI-first admin setup, and documented that payload collection flags are authoritative, ownerless reports fall back to the admin role, the topbar uses the logo image only, and report share creation is not shown.
- Updated `INSTALL.md` with verification notes for collection flags, report ownership fallback, plain-text Telegram alerts, and the removal of the report share creation UI.

### Security

- Data directories and sensitive JSON files should remain owner-only (`700`/`600`).
- No runtime data, `.env` files, credentials, or private paths are stored in the repository.

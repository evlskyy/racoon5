# Installing racoon⁵

This guide covers a fresh install, the first admin account, verification, and everyday operation. The Indonesian README is available at [README.id](README.id).

## Requirements

- git and Docker Engine with the Docker Compose v2 plugin.
- Python 3 for the installer; no extra Python packages are required.
- For public use through Cloudflare Tunnel: `cloudflared`, a domain you own with nameservers on Cloudflare, and your own Cloudflare API token with DNS zone (Edit) and Tunnel (Edit) permissions.
- `sudo` or root access on the target machine.

## Install with the installer

From the repo directory:

```bash
python3 -I install.py --wizard
```

The wizard asks whether to run locally or through Cloudflare Tunnel, asks for the first admin username and password (hidden input), creates the admin account, and runs `docker compose up -d --build`.

Non-interactive example:

```bash
python3 -I install.py --wizard --local --yes --mode public --domain racoon.domainkamu.com
```

`--local` uses the current directory as the source without cloning. Public mode needs your own Cloudflare token in `CF_API_TOKEN` or `~/.config/cloudflare/racoon-api.env`. Never use someone else's tunnel, domain, or token.

## Manual install

```bash
cp .env.example .env
# edit domain and ports in .env
docker compose up -d --build
```

### First admin account

racoon does **not** expose a web-based first-run setup page. The first admin is created locally from the CLI, so no setup endpoint is reachable before an admin exists. There is no default account or shared password.

Create the first admin with your own username and password:

```bash
docker compose exec -u www-data racoon php bin/init.php admin
```

- The password is read from stdin with hidden input; never pass it as a command-line argument.
- The minimum password length is 8 characters.
- The new account is stored with role `admin`.
- Until an admin exists, the login page cannot create an account and login attempts simply fail.

Reset an existing admin password:

```bash
docker compose exec -u www-data racoon php bin/init.php admin --update
```

Manage additional users:

```bash
docker compose exec -u www-data racoon php bin/user.php list
docker compose exec -u www-data racoon php bin/user.php create <username>
docker compose exec -u www-data racoon php bin/user.php reset <username>
docker compose exec -u www-data racoon php bin/user.php delete <username> --yes
```

For a bare-metal Apache + PHP install (without Docker), run the same commands from the repo root:

```bash
php bin/init.php admin
```

Then open the dashboard locally:

- Docker default: `http://127.0.0.1:8080/manage` (host port follows `dockerHttpPort` in `.env`).
- Bare-metal default: `http://127.0.0.1:8099/manage`.

## Data, plugins, and permissions

- Runtime data lives in `racoon-data/` next to the repo root (Docker mounts it as `/var/www/racoon-data`). It is gitignored and must not be committed.
- skyX jobs, reports, logs, and settings live in `racoon-data/skyx/`.
- Installed plugins live in `racoon-data/plugins/`; the PHP loader falls back to `plugins-src/` when the data plugin registry has not been installed yet.
- Keep the data directory private (`700`) and sensitive JSON files owner-only (`600`).
- Backups include the full data tree, including skyX jobs/reports and plugins. Run `bash bin/backup.sh` to create a verified backup.
- Payload `collect` flags are authoritative in the beacon and probe log: disabled fields stay empty and disabled attach fields are rejected. Reports or alerts from payloads without an owner fall back to the account with role `admin` (with legacy `username=admin` fallback). Security alerts to Telegram are sent as plain text with control characters stripped.
- The dashboard topbar shows only the logo image as its brand mark; the duplicate `racoon⁵` text label is not rendered.
- The report share creation form is not shown on the report page; the share link card appears only when at least one share exists.

## Page monitor (optional)

The page monitor is opt-in; the installer does not enable its cron job.

1. Edit `ops/page_monitor.json` with your own targets, interval, and alert channels.
2. Adjust the paths in `ops/page_monitor.cron` to your install directory and install the schedule:

```bash
crontab ops/page_monitor.cron
```

3. For WhatsApp or Telegram alerts, keep credentials outside the repo (for example `../racoon-data/whatsapp.json` with `chmod 600`, or `WHATSAPP_ACCESS_TOKEN`, `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_TO`). Never commit tokens, phone numbers, or runtime files; `ops/whatsapp.example.json` contains placeholders only.
4. Manage targets and history from the **racoonwanWAF console** as an admin: `/waf?tab=monitor` (the main dashboard shows a **Monitor Halaman** shortcut for admins). Add targets individually or from history candidates (payload/collector reports, skyX jobs/reports, WAF hosts, Nexus batches, existing monitor targets). Remove a target permanently to delete it from `ops/page_monitor.json` and all its history; clear/prune history per target or globally keeps the target monitored.
5. `/monitor` remains an admin-only 302 redirect to `/waf?tab=monitor` for old bookmarks. The console is local-only and not exposed through the public collector tunnel.

Snapshots and change history are stored in `racoon-data/page_monitor.sqlite3` (gitignored). Use `python3 ops/page_monitor.py test-alert` without touching the live log, `prune --keep N` / `clear <url>` / `clear --all` for maintenance, and `python3 tests/test_page_monitor.py` plus `php tests/test_page_monitor_ui.php` for tests. See [ops/README.md](ops/README.md) for all commands.

## Verify the install

```bash
python3 ops/status.py
bash bin/status.sh
bash ops/ecosystem-health.sh
```

The dashboard must stay local and must not be added to public tunnel ingress. Public tunnel routes are limited to the collector paths documented in [README.md](README.md).

## Updates

After pulling changes:

```bash
docker compose up -d --build
```

Check [CHANGELOG.md](CHANGELOG.md) for user-visible changes before upgrading.

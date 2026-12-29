# racoon⁵

<p align="center">
  <img src="assets/header.png" alt="Logo racoon⁵" width="1000">
</p>

<p align="center">
  <strong>Blind XSS, collector, WAF, Lab, and skyX — all self-hosted.</strong><br>
  The dashboard is not published through a tunnel; data stays local.
</p>

<p align="center">
  <a href="https://github.com/evlskyy/racoon5/releases"><img src="https://img.shields.io/github/v/release/evlskyy/racoon5?style=flat-square" alt="Release"></a>
  <a href="./LICENSE"><img src="https://img.shields.io/github/license/evlskyy/racoon5?style=flat-square" alt="License"></a>
  <a href="https://github.com/evlskyy/racoon5/stargazers"><img src="https://img.shields.io/github/stars/evlskyy/racoon5?style=flat-square" alt="Stars"></a>
  <a href="https://github.com/evlskyy/racoon5/issues"><img src="https://img.shields.io/github/issues/evlskyy/racoon5?style=flat-square" alt="Issues"></a>
</p>

**For:** bug bounty hunters, pentesters, and security labs testing systems they own or have explicit written permission to test.

racoon⁵ is a self-hosted ecosystem for blind XSS and reconnaissance. Everything runs on your machine: the app, collector, proxy, and dashboard. Reports, sessions, and screenshots stay there. If you use a Cloudflare Tunnel, the tunnel only forwards requests to your origin; the dashboard is not part of the public route. Every installation belongs to its user: localhost, Cloudflare tunnel, username, password, and domain are yours, not racoon's. The tunnel and domain are private and not used publicly.

## Main features

**Unique payloads.** Each payload gets its own token through p.php. When the target page loads that payload, the callback reaches the collector and can be traced by payload.

**Collector and beacon.** beacon.php accepts data from the exposed page, such as URL, headers, form body, and screenshots when requested. Results are saved as reports. Collection flags in the payload configuration are authoritative: a client request cannot re-enable a disabled field, and disabled fields are rejected or left empty.

**Dashboard.** The dashboard shows recent activity. Reports include details for each finding. Sessions store recorded interactions. API keys are created in the panel and used with a Bearer header for automation. The killswitch pauses collection: the beacon still runs, but new reports are not saved. Reports and alerts from a payload without an owner fall back to the account with role `admin`; security alerts sent to Telegram are plain text with control characters removed. The topbar uses the logo image as its only brand mark, without a duplicate `racoon⁵` text label. The report share creation form is not shown; existing share links remain listed.

**racoonwan-waf plugin.** The plugin inspects requests at the WAF lane. It blocks common patterns such as SQLi, XSS, path traversal, and user-agent scanners, then rate-limits per IP. It exempts /p.php and /beacon.php so callbacks are not blocked.

**skyX and Nettacker.** skyX runs reconnaissance and tests: scans, common flaws, CVEs, headers, fingerprints, APIs, subdomains, terminal, and Nettacker. Nettacker runs through an adapter, so its reports and findings land in the same panel.

**Nexus.** Nexus collects attack-surface data such as subdomains, JavaScript files, and endpoints, then builds reports. It has a telemetry tab for flows and snapshots, plus action plans that wait for approval before running.

**Page monitor (optional).** `ops/page_monitor.py` checks your configured pages on a schedule, stores normalized snapshots and similarity scores in `racoon-data/page_monitor.sqlite3`, and sends rate-limited alerts via WhatsApp Cloud API, Telegram, or local log. The monitor UI runs as an admin-only tab in the racoonwanWAF console (`/waf?tab=monitor`); the legacy `/monitor` route redirects there (admin-only) and is not exposed through the public collector tunnel. Notification credentials stay outside the repo.

**Three proxy paths.** Blind callbacks on :18081, the WAF inspection lane on :18082, and a development lab on :18080. They stay separate so tests and production do not mix.

**Data.** Everything is stored in racoon-data, outside the web docroot. That folder is not included in the Docker image and is not committed to the repo.

## Directory layout

```
.
├── app/                   web docroot
│   ├── admin.php          admin panel (settings, killswitch, users)
│   ├── api.php            JSON API
│   ├── apikeys.php        API key management (Bearer)
│   ├── beacon.php         callback endpoint
│   ├── index.php          dashboard
│   ├── login.php          login
│   ├── notes.php          notes
│   ├── page_monitor.php   legacy /monitor route (redirects to /waf?tab=monitor)
│   ├── nexus.php          Nexus panel
│   ├── p.php              per-payload collector entry
│   ├── proxy.php          proxy and testing
│   ├── reports.php        report list
│   ├── sessions.php       session list
│   ├── skyx.php           skyX panel
│   ├── waf.php            racoonwanWAF console
│   ├── config.php         basic configuration
│   ├── lib/               PHP helpers: auth, settings, i18n, API keys, plugins
│   └── assets/            CSS, JS, icons, vendor html2canvas
├── collector/             collector source
├── bin/                   CLI: user.php, init.php, status.sh, backup.sh
├── deploy/                setup_tunnel.py, docker-prep.py, apache/, nginx/
├── docs/                  public HTML (ecosystem overview)
├── nexus/                 Nexus pipeline (Python)
├── ops/                   operational/status scripts and page monitor (page_monitor.py/.cron/.json)
├── plugins-src/           plugin sources (racoonwan-waf)
├── proxy/                 proxy engines (skyProxy, racProxy) + config
├── skyx-engine/           skyX workers/queue (Python)
├── skyx-tools/            skyX helper tools
├── CHANGELOG.md           public change history
├── INSTALL.md             install and first admin guide
├── Dockerfile
├── docker-compose.yml
└── install.py
```

## Getting started from zero

### Requirements

- git and Docker Engine with the Docker Compose v2 plugin.
- Python 3 for the installer; no extra dependencies.
- If you want to publish through a tunnel: cloudflared, a domain you own whose nameservers point to Cloudflare, and your own Cloudflare API token with DNS zone (Edit) and Tunnel (Edit) permissions in your account.
- sudo or root access on the target machine.

### Install with the installer

Run it from the repo directory:

```
python3 -I install.py --wizard
```

The wizard asks for a mode: local or Cloudflare Tunnel. Public mode needs a domain and a Cloudflare token. The wizard also creates the admin account and runs `docker compose up -d --build`.

Non-interactive version:

```
python3 -I install.py --wizard --local --yes --mode public --domain racoon.domainkamu.com
```

`--wizard` is what makes `--mode public` take effect; without it the installer stays local even if `--mode public` is passed. `--local` uses this directory as the source, without cloning the repo. Public mode requires a Cloudflare token; put it in `CF_API_TOKEN` or `~/.config/cloudflare/racoon-api.env`. If the token is missing, the installer stops and asks you to fill it in.

For other installs, clone the repo first, then run `python3 -I install.py --wizard` from that directory.

### Manual install

Copy the example environment, then fill in the domain:

```
cp .env.example .env
```

Edit `domain` in `.env`, then run:

```
docker compose up -d --build
```

Create the first admin account with your own username and password; racoon does not share accounts. The password is read from stdin, not passed as an argument:

```
docker compose exec -u www-data racoon php bin/init.php admin
```

After that, open `http://127.0.0.1:8080/manage` (the host Docker port can be changed with `dockerHttpPort` in `.env`). If you run Apache and PHP directly on the machine, the dashboard is at `http://127.0.0.1:8099/manage`.

racoon does not expose a web-based first-run setup page. The first admin account is created only from the local CLI (`bin/init.php`), so no setup endpoint is reachable before an admin exists. The password is read from stdin and must be at least 8 characters. To reset an existing admin password, add `--update`; manage additional users with `php bin/user.php`. See [INSTALL.md](INSTALL.md) for the full guide and [CHANGELOG.md](CHANGELOG.md) for recent changes.

### Cloudflare Tunnel

A tunnel lets payloads reach your server while the dashboard stays private. There are two modes. Pick one; do not run both for the same tunnel.

> **The tunnel, domain, and credentials are yours.** racoon does not share a tunnel, domain, token, username, password, or dashboard. Never point your installation at someone else's tunnel or domain, and never use someone else's tunnel token. Create your own tunnel and domain in your Cloudflare account. In short, for public use: your localhost, your Cloudflare tunnel, your username, your password, your domain.

#### Mode 1: locally managed

Configuration is stored in `~/.cloudflared/racoon/config.yml` and run by the `cloudflared-racoon.service` unit.

1. Create a tunnel in your own Cloudflare account dashboard (Zero Trust → Networks → Tunnels → Create) with the locally managed type. Save the credentials JSON at `~/.cloudflared/<tunnel-id>.json`.
2. Write `~/.cloudflared/racoon/config.yml`:

```yaml
tunnel: <tunnel-id>
credentials-file: /home/USER/.cloudflared/<tunnel-id>.json
protocol: http2

ingress:
  - hostname: racoon.domainkamu.com
    path: ^/(p\.php|beacon\.php)$
    service: http://127.0.0.1:18081
  - hostname: racoon.domainkamu.com
    path: ^/$
    service: http://127.0.0.1:18081
  - hostname: racoon.domainkamu.com
    path: ^/assets/vendor/html2canvas\.min\.js$
    service: http://127.0.0.1:18081
  - hostname: racoon.domainkamu.com
    service: http_status:404
  - service: http_status:404
```

Note: the config above targets the collector at `http://127.0.0.1:18081`, which is correct for the host-run unit. For the one-off container in the Docker command below (it runs on the Compose network), change the collector service targets to `http://blind:18081` (the Compose service name).

The stock `tunnel` Compose service is Mode 2 only: it reads `TUNNEL_TOKEN` and does not read `~/.cloudflared/racoon/config.yml`. For Mode 1, run cloudflared on the host. If you need Docker with a local config, run a separate one-off container on the Compose network and mount the config and credentials; do not use the stock `tunnel` service for Mode 1. After `docker compose up -d racoon blind waf`, for example:

```
docker compose --profile tunnel run --rm --no-deps --entrypoint cloudflared \
  -v "$HOME/.cloudflared/racoon/config.yml:/etc/cloudflared/config.yml:ro" \
  -v "$HOME/.cloudflared:/home/USER/.cloudflared:ro" \
  tunnel tunnel --config /etc/cloudflared/config.yml run
```

Replace `USER` with the path prefix used in `config.yml` (for example `evilsky`), so the mounted `~/.cloudflared` is visible at that path. In Docker, the `blind` container rewrites its collector upstream to `racoon:80` through `deploy/docker-prep.py`, and the tunnel routes to `blind:18081`.

3. Route DNS: create a CNAME `racoon.domainkamu.com` → `<tunnel-id>.cfargotunnel.com` with status proxied. You can also use `cloudflared tunnel route dns racoon racoon.domainkamu.com`.
4. Create the user unit `~/.config/systemd/user/cloudflared-racoon.service` before enabling it. Replace `/usr/local/bin/cloudflared` with the output of `command -v cloudflared`:

```ini
[Unit]
Description=racoon Cloudflare tunnel (locally managed)
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart=/usr/local/bin/cloudflared tunnel --config %h/.cloudflared/racoon/config.yml run
Restart=on-failure
RestartSec=5

[Install]
WantedBy=default.target
```

5. Enable and start the unit:

```
systemctl --user daemon-reload
systemctl --user enable --now cloudflared-racoon
```

If this unit must run when you are not logged in, enable lingering:

```
loginctl enable-linger $USER
```

#### Mode 2: remotely managed

Ingress is stored in Cloudflare, not in a local file. The daemon runs with a token.

1. Let `deploy/setup_tunnel.py` create or reuse the `racoon` tunnel. If you create it manually, name it `racoon` (or pass `--tunnel-name`) so the script reuses it; do not use a token from a different tunnel. The script gets the token for that tunnel and can write it with `--write-env`.
2. If you run the Docker `tunnel` profile, `.env` must contain `TUNNEL_TOKEN` for that same tunnel; the stock service reads it. If you run the systemd unit, put the same token in `~/.config/cloudflare/racoon-tunnel.env` (permission 600). Do not run both for the same tunnel.

```
install -m 600 /dev/null ~/.config/cloudflare/racoon-tunnel.env
printf 'TUNNEL_TOKEN=%s\n' '<token>' > ~/.config/cloudflare/racoon-tunnel.env
```

3. Set up ingress and DNS through the API. `deploy/setup_tunnel.py` creates or reuses the `racoon` tunnel, writes collector-only ingress (plus the WAF host if requested; the ingress targets the host-reachable loopback ports `http://127.0.0.1:18081` for the collector and `http://127.0.0.1:18082` for the WAF), then creates the CNAME `racoon.domainkamu.com` → `<tunnel-id>.cfargotunnel.com`:

```
python3 deploy/setup_tunnel.py --domain racoon.domainkamu.com --waf-domain waf.domainkamu.com --write-env .env
```

The Cloudflare API token is read from `CF_API_TOKEN` or `~/.config/cloudflare/racoon-api.env`. Run `--dry-run` first if you want to see the plan without calling the API. `--domain` and `--waf-domain` must be domains you own; `--waf-domain` is optional and is used for the racoonwanWAF door. The default WAF host in the repo is `waf.<apex>` (for example `waf.domainkamu.com` when the collector is `racoon.domainkamu.com`). If you use another host such as `racoonwaf.domainkamu.com`, make sure its DNS and WAF routes point to the same setup. Do not use someone else's host or a private installer host.

4. Create the user unit `~/.config/systemd/user/cloudflared-racoon-remote.service` before enabling it. Replace `/usr/local/bin/cloudflared` with the output of `command -v cloudflared`:

```ini
[Unit]
Description=racoon Cloudflare tunnel (remotely managed)
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
EnvironmentFile=%h/.config/cloudflare/racoon-tunnel.env
ExecStart=/usr/local/bin/cloudflared tunnel run --token ${TUNNEL_TOKEN}
Restart=on-failure
RestartSec=5

[Install]
WantedBy=default.target
```

5. Enable and start the unit:

```
systemctl --user daemon-reload
systemctl --user enable --now cloudflared-racoon-remote.service
```

For Docker, use the stock `tunnel` profile instead of the systemd unit:

```
docker compose --profile tunnel up -d
```

It reads `TUNNEL_TOKEN` from `.env` and routes the collector to `blind:18081`. Do not run both the systemd unit and the Docker tunnel service for the same tunnel.

The written ingress only uses collector paths: `/`, `/p.php`, `/beacon.php`, and `/assets/vendor/html2canvas.min.js`. If `--waf-domain` is used, that host is pointed entirely at the racoonwanWAF service. Every other path, including `/racoon`, `/login.php`, and `/waf.php` on the collector host, returns 404 at the edge. The collector dashboard never enters the public route.

### Verify

From another machine, check the collector path using your domain (replace `racoon.domainkamu.com` with yours):

```
for p in / /p.php /assets/vendor/html2canvas.min.js; do
  printf '%s ' "$p"
  curl -s -o /dev/null -w '%{http_code}\n' "https://racoon.domainkamu.com$p"
done
```

Those paths should return 200 or 204. `/beacon.php` only accepts POST, so a GET is expected to return 405; that is the healthy reachability response:

```
code=$(curl -s -o /dev/null -w '%{http_code}\n' https://racoon.domainkamu.com/beacon.php)
test "$code" = 405
```

Then check that the dashboard stays blocked:

```
curl -s -o /dev/null -w '%{http_code}\n' https://racoon.domainkamu.com/manage
```

It should return 404. The dashboard is not published through the tunnel; open it from the machine running the installation:

```
curl -I http://127.0.0.1:8099/manage
```

If you use Docker, replace the host port with the one from `dockerHttpPort` in `.env` (default 8080).

### Page monitor (optional)

The page monitor is opt-in and is not started by the installer.

1. Set your own targets, interval, and alert channels in `ops/page_monitor.json`.
2. Adjust the paths in `ops/page_monitor.cron` to your install directory, then install the schedule with `crontab ops/page_monitor.cron`.
3. Keep WhatsApp/Telegram credentials outside the repo (for example `../racoon-data/whatsapp.json`, `chmod 600`, or `WHATSAPP_ACCESS_TOKEN` / `WHATSAPP_PHONE_NUMBER_ID` / `WHATSAPP_TO`). Never put real tokens or phone numbers in `ops/`, tests, or Git.
4. Manage targets and history from the **racoonwanWAF console** as an admin: open `/waf?tab=monitor` (the main dashboard shows a **Monitor Halaman** shortcut for admins). Add targets individually or pick candidates that already exist in your history (payload/collector reports, skyX jobs/reports, WAF hosts, Nexus batches, or existing monitor targets); each new target starts with a baseline on its first check.
5. Clear history per target or for all targets, prune to the configured retention, or remove a target **permanently** — removal deletes the target from `ops/page_monitor.json` and all of its snapshots/alert state. Removing a target from `ops/page_monitor.json` also cleans up its old rows on the next run, so history cannot grow without bound.
6. `/monitor` remains an admin-only 302 redirect to `/waf?tab=monitor`, so old bookmarks and docs keep working. The console is local-only and is not exposed through the public collector tunnel.

Use `python3 ops/page_monitor.py test-alert` to verify alert wiring without writing to the live alert log, and `python3 ops/page_monitor.py prune --keep 50` (or `clear <url>` / `clear --all`) for maintenance. Full options are in [ops/README.md](ops/README.md).

### Notes

The dashboard runs locally only. Do not add dashboard routes to the tunnel ingress, including in remotely managed mode.

The `racoon-data/` folder and `.env` are not committed. They are ignored in `.gitignore` and excluded from the image via `.dockerignore`. Back up data outside the repo directory.

Tunnel tokens, Cloudflare API tokens, admin passwords, API keys, and notification credentials such as `whatsapp.json` are not written in the repo. Keep credential files outside the repo with `chmod 600`; if something leaks, rotate it from the Cloudflare dashboard or the app panel.

Use racoon only on domains you own or have written permission for. Blind XSS executes JavaScript in other people's browsers, so it needs ethical and legal consideration.

## Changelog

See [CHANGELOG.md](CHANGELOG.md) for the public change history. Added the optional page monitor with scheduled checks, change history, and rate-limited alerts; the legacy `/monitor` route redirects to the admin monitor tab. Recent changes align the skyX data directory and worker fallback, load plugins from the data directory with a source fallback, include plugins in backups, fix health checks for the panel path, tunnel ingress, and systemd user units, enforce payload collection flags in beacon and probe reports, fall back to the admin role for ownerless reports, and send plain-text Telegram security alerts.

## Technologies Used

<p>
  <a href="https://www.php.net/"><img src="https://cdn.simpleicons.org/php" alt="PHP" width="34" height="34" /></a>
  <a href="https://www.python.org/"><img src="https://cdn.simpleicons.org/python" alt="Python" width="34" height="34" /></a>
  <a href="https://developer.mozilla.org/en-US/docs/Web/JavaScript"><img src="https://cdn.simpleicons.org/javascript" alt="JavaScript" width="34" height="34" /></a>
  <a href="https://www.docker.com/"><img src="https://cdn.simpleicons.org/docker" alt="Docker" width="34" height="34" /></a>
  <a href="https://www.cloudflare.com/"><img src="https://cdn.simpleicons.org/cloudflare" alt="Cloudflare" width="34" height="34" /></a>
  <a href="https://github.com/features/actions"><img src="https://cdn.simpleicons.org/githubactions" alt="GitHub Actions" width="34" height="34" /></a>
</p>

## Star History

<a href="https://www.star-history.com/?repos=evlskyy/racoon5&type=date&legend=top-left">
 <picture>
   <source media="(prefers-color-scheme: dark)" srcset="https://api.star-history.com/chart?repos=evlskyy/racoon5&type=date&theme=dark&legend=top-left" />
   <source media="(prefers-color-scheme: light)" srcset="https://api.star-history.com/chart?repos=evlskyy/racoon5&type=date&theme=light&legend=top-left" />
   <img alt="Star History Chart" src="https://api.star-history.com/chart?repos=evlskyy/racoon5&type=date&legend=top-left" />
 </picture>
</a>

## Repo Activity

![Alt](https://repobeats.axiom.co/api/embed/evlskyy/racoon5.svg "Repobeats analytics image")

## Contributors

<a href="https://github.com/evlskyy/racoon5/graphs/contributors">
  <img src="https://contrib.rocks/image?repo=evlskyy/racoon5" alt="Contributors" />
</a>

## Maskot

<p align="center">
  <img src="app/assets/maskot/senyum.png" alt="Maskot racun" width="220">
</p>

Meet **racun** — the racoon⁵ mascot. The 3D viewer and pose source are included in this repo:

- Viewer: [docs/maskot-racun.html](./docs/maskot-racun.html)
- Pose pack (OBJ/MTL): [app/assets/maskot/maskot-racun-semua-pose-v2.zip](./app/assets/maskot/maskot-racun-semua-pose-v2.zip)

> **Mascot asset notice:** The `racun` mascot assets (character/design, poses, PNG renders, 3D OBJ/MTL/ZIP files, and mascot viewer) are © evlskyy. **All rights reserved.** They are excluded from the repository MIT license. Copying/use is allowed as needed to install, build, and run racoon⁵ from this repository; any other reuse, modification, or redistribution (separately or in another project/product) requires written permission. The racoon⁵ source code remains under [MIT](./LICENSE).

## Community

- Contributor guide: [CONTRIBUTOR.md](./CONTRIBUTOR.md)
- Install guide: [INSTALL.md](./INSTALL.md)
- Contributing guide: [CONTRIBUTING.md](./CONTRIBUTING.md)
- Security policy: [SECURITY.md](./SECURITY.md)
- Plugin docs: [PLUGINS.md](./PLUGINS.md)
- Ecosystem overview: [docs/ekosistem-racoon.html](./docs/ekosistem-racoon.html)

## License

MIT License. See [LICENSE](./LICENSE).

# Architecture: Nettacker Enterprise / Rebuilt (a rebuild of OWASP Nettacker)

## Stack

| layer | choice | why |
| --- | --- | --- |
| web / api | FastAPI (Python) + Next.js (TypeScript) | Python backend natively supports security scanning modules, sockets, and async workers; Next.js provides a gorgeous reactive dashboard |
| database | PostgreSQL on Supabase / Neon | Robust relational storage for targets, scans, and vulnerability findings |
| auth | Supabase Auth / JWT | Secure multi-tenant user access for the web dashboard |
| jobs | Python `asyncio` / Celery + Redis | Manages concurrent long-running penetration testing and OSINT scan workers |
| hosting | Docker + Fly.io / Self-hosted | Security tools are frequently self-hosted in isolated environments via Docker |

## Schema

Tables: 4 (`users`, `scans`, `findings`, `scan_logs`). Access rules: Row Level Security (RLS) on Supabase / data-layer checks per user.

```sql
-- See replica/schema.sql for full SQL migration
```

## API

| method path | does | who | input | output | flow |
| --- | --- | --- | --- | --- | --- |
| POST `/api/v1/scans` | Create and start a new scan | Authenticated User | target, modules[], options | scan_id, status | F02 |
| GET `/api/v1/scans` | List all scans for user | Authenticated User | pagination query | scan list array | F02 |
| GET `/api/v1/scans/{id}` | Get scan details and findings | Authenticated User | scan_id path param | scan object + findings[] | F02 |
| GET `/api/v1/scans/{id}/stream` | Stream live scan logs (SSE/WebSocket) | Authenticated User | scan_id | real-time log stream | F02 |
| GET `/api/v1/modules` | List available scan modules | Authenticated User | none | module catalog | F05 |
| GET `/api/v1/reports/{id}` | Export scan report (JSON/HTML/CSV) | Authenticated User | format query | file download | F02 |

Webhooks in: None required for standalone scanner. Webhooks out: Optional webhook notifications on scan completion (Slack, Discord, Webhook URL).
Jobs: `run_scan_worker` (background task executing queued modules against target IP/domain).

## The parts that bite

- time zones: All scan timestamps stored in UTC (`timestamptz`).
- idempotency: Preventing duplicate concurrent scans against the exact same target by the same user.
- races: Handling asynchronous multi-threaded scan worker state updates without race conditions on the `scans` table.
- rate limits: Throttling aggressive port/vulnerability checks to prevent unintended Denial of Service (DoS) during authorized testing.

## Build order

1. **Vertical slice:** Core Python CLI scanner engine + basic JSON output report (F01).
2. **Must-haves:** FastAPI REST API backend, PostgreSQL database persistence, multi-threaded module execution, JSON/HTML report generation.
3. **Should-haves:** Next.js reactive dashboard, real-time log streaming (WebSocket/SSE), scan management UI.
4. **Could-haves:** User authentication, scheduled scans, proxy support (SOCKS/HTTP).

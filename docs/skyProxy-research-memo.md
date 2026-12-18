# skyProxy⁵ — Rencana A: TUI/Web Parity, Case File, Payload Playground, dan Memo Riset 3–10

Tanggal: 2026-12-09  
Status: planning/research  
Ruang lingkup: dashboard racoon⁵, skyProxy reverse proxy, endpoint publik `public.domainkamu.com`

## 0. Keputusan yang sudah dipilih

- Pilihan A: **TUI/web parity sebagai fondasi**, lalu **case file + payload playground** karena nilai langsung untuk racoon⁵.
- Items 3–10 di-realisasikan bertahap, tapi dulu masuk memo riset. Jangan langsung mengerjakan semuanya.
- Prinsip: **satu core, satu flow store, satu event/API**. Klien terminal (TUI/CLI) dan web memakai API yang sama. Jangan dua implementasi logika.
- `p.php`/`beacon.php` publik tetap terpisah dari dashboard/admin. Dashboard butuh auth; public endpoint tidak.
- Scope ini untuk flow yang lewat skyProxy. Bukan menggantikan mitmproxy untuk MITM arbitrary HTTPS.

## 1. Existing assets

- `skyProxy.py` (1067 baris): `serve-local`, SQLite cache/replay, WebSocket, auth, async webhooks, CLI `replay`.
- `skyproxy_lab.py`: `Middleware`, `Route`, `BackendPool`, `SqliteCache`, `Telemetry`/`Webhook`, lab routing/middleware/cache.
- Screenshot dashboard lab: menunjukkan counters, Requests/Cache/Routes/Webhooks/Logs, webhook delivery log, `cache.sqlite3`, `127.0.0.1:19090`.
- Path prototipe UI di screenshot (`/work/skyproxy-js/...`) **tidak ada di environment ini**. Kode web UI belum ditemukan di repo. Asumsi: prototipe JS terpisah. Butuh keputusan: reuse/rebuild frontend, atau bangun frontend baru di atas API.
- Public template `racoon-public-template`: app-only. Jangan masuk memo, proxy, data, atau config internal ke repo public.
- Live setup: `public.domainkamu.com` -> tunnel -> `127.0.0.1:18081` (public proxy) -> `127.0.0.1:8099` (PHP app). Dashboard `racoon.domainkamu.com` -> `18080` -> `8099`.

## 2. Prinsip arsitektur

1. **Core** = proxy + flow store + event/API. UI dan TUI adalah klien.
2. **Flow store** = source of truth. Event (SSE/WebSocket) hanya notifikasi; klien boleh reconnect dan ambil state.
3. **SQLite** untuk mulai; tabel `flows`, `flow_bodies` (opsional), `cases`, `case_events`, `payload_tests` nanti. Jangan campur cache respons dengan flow store; `SqliteCache` tetap untuk cache.
4. **Body cap + compress + hash + redaction**. Simpan metadata selalu; body hanya di bawah cap. Redact `Cookie`, `Authorization`, `Set-Cookie`, API key, token.
5. **Node** = instance lokal/public (`node_id`: `local`, `public`, dst.). Phase 0 per-node; agregasi/read-only hub untuk item 10 nanti.
6. **Auth**: dashboard session/2FA untuk UI; API token per-node untuk CLI/TUI; signed token singkat untuk embed di dashboard. Jangan expose API/UI publik.
7. **Non-goal**: full MITM/TLS interception, proxy untuk semua protokol, atau menggantikan mitmproxy. Kalau butuh arbitrary HTTPS, pakai mitmproxy/mitmweb.

## 3. Phase 0 — TUI/web parity

**Tujuan:** satu sumber flow; dua klien (web + terminal) bisa melihat dan melakukan aksi yang sama.

### 3.1 Skema flow minimum

- `id` (ULID/UUID), `node_id`, `started_at`, `completed_at`, `status`.
- `client`: IP, UA, session id/anon id (jangan simpan cookie penuh).
- `request`: method, scheme/host/path/query, header terpilih, body ref/hash/length, flag side-effect.
- `response`: status, header terpilih, body ref/hash/length, cache hit, upstream latency.
- `origin`/`route_id`, `error`, `ws` flag, `tags` (mis. `beacon`, `admin`, `payload`).
- Body: cap per flow (mis. 256KB–1MB), compress, simpan ke blob/table terpisah; hash untuk dedupe.
- Redaction: ganti value sensitif dengan `[REDACTED]`; allow reveal admin saja dengan audit.

### 3.2 API minimum

- `GET /api/flows?node=&limit=&cursor=&q=&method=&status=&path=`
- `GET /api/flows/{id}`
- `GET /api/events` (SSE) atau `WS /ws` — notifikasi flow baru/update.
- `POST /api/flows/{id}/replay` — default aman (GET/HEAD); method lain butuh konfirmasi + test origin.
- `POST /api/flows/{id}/mock`, `DELETE /api/flows/{id}/mock`
- `POST /api/flows/{id}/block`
- `GET /api/export?format=har|http|json`
- `GET /api/nodes`, `POST /api/nodes/{id}/...` untuk fase mesh (nanti).
- Auth: session/API token/signed token; rate limit; audit aksi.

### 3.3 Klien

**TUI (fondasi)**
- `skyproxy tui` full-screen: list flow, detail, filter, replay/mock/block.
- `skyproxy watch`, `skyproxy replay <id>`, `skyproxy mock`, `skyproxy diff`, `skyproxy export`.
- Keybinding sederhana: `j/k`, `Enter`, `/`, `r`, `m`, `x`, `q`.
- Python `Textual`/`rich` cocok karena core Python; kalau tim nyaman JS, `blessed`/`clack` tapi API sama.

**Web**
- Minimal: list + detail + filter; reuse desin screenshot kalau kodenya ada.
- Embed di dashboard racoon: tab admin `Network`, di belakang session/2FA dashboard, signed token singkat; public `p.php`/`beacon` tetap terpisah.
- Stack: core Python + FastAPI/Starlette (OpenAPI, SSE/WS); frontend statis/HTMX/Alpine atau React/Vite. Jangan pilih stack sebelum ada prototipe UI yang ada.
- CSP/`X-Frame-Options` untuk embed; jangan biarkan flow UI publik.

### 3.4 Acceptance Phase 0

- Satu flow tercatat dari core muncul di web dan TUI; detail di satu sisi terlihat di sisi lain.
- Replay/mock dari satu klien beraksi dan muncul/ter-reflect di klien lain.
- Filter/search dan pagination bekerja; body cap/redaction bekerja; auth bekerja.
- Parity matrix: list, detail, filter, replay, mock, block, export. Bedakan fitur yang belum seragam.
- Tidak ada logika proxy/UI duplikat; test integrasi core -> API -> klien.
- Spike kecil dan reversible; jangan ubah production proxy saat spike.

### 3.5 Risiko Phase 0

- Dua klien berbeda bahasa/stack; samakan contract/API, bukan copy.
- Auth embed dashboard: session/2FA PHP vs API token; butuh desain signed token.
- Body besar/WebSocket: jangan buffer semua; streaming/hash/cap.
- CSP/X-Frame-Options saat embed.
- Jangan mulai dengan full MITM/TLS; itu jalur berbeda.

## 4. Phase 1 — Case file + payload playground

### 4.1 Case file

- Setiap beacon hit otomatis menggabungkan flow: payload/slug, halaman/referer/UA, waktu, DOM/metadata, report/notes.
- Timeline: payload dibuat -> halaman dibuka -> beacon -> report -> tindakan.
- Link ke `report.php`/existing data; hindari source of truth ganda. Pilih salah satu: ekstensi data existing atau tabel baru dengan mapping.
- Tombol **reproduce** di sandbox headless browser: buka halaman/test page dengan payload, tunggu canary, catat hasil. Target sendiri/izin; allowlist; resource limit.
- Manfaat: dari sekadar log flow menjadi alat investigasi blind XSS.

### 4.2 Payload playground / matrix

- Generate payload unik per konteks (HTML, attribute, JS, SVG, dsb.) dengan canary/slug unik.
- Jalankan di browser/headless beberapa browser; tunggu hit; catat mana yang jalan, DOM/console/network (dalam sandbox).
- Coverage per input/halaman; ranking payload; laporan.
- Keamanan: authorized targets only; sandbox/allowlist; jangan capture kredensial; jangan pakai target pihak ketiga; resource limit; jangan simpan body sensitif.
- Integrasi: tab dashboard admin; kaitkan dengan case file dan payload existing.

### 4.3 Acceptance Phase 1

- Hit otomatis membuat case; timeline lengkap; link ke report.
- Reproduce berjalan di sandbox; hasil disimpan; tidak menimpa data produksi.
- Payload matrix berjalan; coverage terlihat; bisa dihentikan; aman/allowlist.
- Tetap di bawah auth dashboard; public endpoint tidak berubah.

## 5. Memo riset 3–10

Format: pertanyaan riset, hipotesis, eksperimen minimum, kriteria sukses, dependencies, risks, urutan/effort (S/M/L).

### 3. Payload playground / matrix
- Status: fase 1, sekaligus riset.
- Pertanyaan: bagaimana generate/menjalankan payload per konteks dengan aman, dan bagaimana menghubungkan hit ke case?
- Eksperimen: 1 halaman test + 5–10 payload + 2 browser; ukur waktu/akurasikan canary.
- Kriteria: hit terdeteksi otomatis, reproducibility, tidak ada side effect di target produksi.
- Risiko: XSS execution, target salah, resource, privasi. Mitigasi: sandbox/allowlist/audit.

### 4. Shadow diff local vs public
- Pertanyaan: apakah bisa membandingkan respons lokal/public untuk flow aman, tanpa mengubah response user?
- Eksperimen: ambil 20–50 flow GET/HEAD dari lab; kirim ke local/public/staging; bandingkan status/header/body/time; catat perbedaan Cloudflare/cache/cookie.
- Kriteria: diff interpretable, aman, tidak menambah latensi signifikan; POST/side-effect tidak di-mirror.
- Risiko: side effect, auth/cookie, rate limit, data. Mitigasi: test account, safe methods only, dedupe.

### 5. Flow as code / record-replay
- Pertanyaan: format dan determinisme apa agar flow bisa jadi test/regression?
- Eksperimen: rekam 1 skenario (login/payload), ekspor HAR/HTTP/Playwright; jalankan ke local/public; bandingkan.
- Kriteria: test reproducible, secrets/redacted, volatile header ditangani, hasil diff jelas.
- Risiko: ekspor berisi secret; flaky auth/time; format tool. Mitigasi: redaction, placeholders, test token.

### 6. Rule engine + canary rollout
- Pertanyaan: DSL rule apa yang cukup powerful tapi mudah diamankan? Bagaimana dry-run/canary/undo?
- Eksperimen: 3 rule (path/header/body -> modify/mock/delay/block); uji pada flow test; ukur false positive/performance.
- Kriteria: dry-run akurat, canary 1% -> 100%, undo cepat, audit.
- Risiko: rule salah mengganggu traffic; production risk. Mitigasi: default off, allowlist, audit, canary, test origin.

### 7. Traffic detective (rule-based dulu, opsional local LLM)
- Pertanyaan: apa anomali yang layak dialertkan? Seberapa baik deteksi rule vs model lokal?
- Eksperimen: 50–100 flow berlabel; aturan dasar (status, ukuran, pola path/UA, repetisi, latency); bandingkan dengan opsi local LLM; ukur precision/recall/false positive.
- Kriteria: alert actionable, false positive wajar, privasi terjaga, human approval.
- Risiko: false alarm, privasi, model/cost. Mitigasi: rule-based first, data minimal, no paid API, local model jika ada.

### 8. Self-conformance lab
- Pertanyaan: apakah bisa punya suite edge case untuk proxy dan dibandingkan dengan nginx/mitmproxy?
- Eksperimen: kasus framing, conflicting CL, chunked, gzip, HTTP/2, WS, HEAD/204; jalankan ke skyProxy/nginx/mitmproxy; kunci golden output.
- Kriteria: mendeteksi regresi, CI, laporan bug; tidak menggantikan test resmi dependensi.
- Risiko: test maintenance, versi backend. Mitigasi: fixture kecil, snapshot, mode report.

### 9. Flow Git / time machine
- Pertanyaan: versioning flow/config benar-benar berguna, atau snapshot+manifest cukup?
- Eksperimen: commit/revert 2–3 sesi; ukur ukuran/kecepatan/diff; bandingkan dengan snapshot.
- Kriteria: diff/blame bisa dipakai, biaya data wajar, privasi terjaga.
- Risiko: data volume, kompleksitas, galat versioning. Mitigasi: snapshot first, manifest, retention.

### 10. Mesh/fleet
- Pertanyaan: apakah aggregating node lokal/public di satu dashboard read-only masuk akal? Bagaimana auth/latency/consistency?
- Eksperimen: 2 node lokal, hub read-only, follow/mirror flow; ukur latency dan exposure.
- Kriteria: node discovery, token/mTLS, no public control plane, follow request lintas node.
- Risiko: exposure, kompleksitas, data sink. Mitigasi: phase nanti, mTLS/token, read-only, audit.

## 6. Cross-cutting

- **Keamanan/privasi**: auth di semua klien/API; TLS; redaction; body cap; rate limit; audit; retention; data store `chmod 700`/backup; jangan commit flow/data.
- **Data**: SQLite index/query; FTS5 opsional; body blob terpisah; retention policy; encryption at rest bila perlu.
- **Performa**: async/streaming; jangan buffer besar; ukur overhead proxy; backpressure.
- **Testing**: unit/integration core->API->klien; parity tests; fixture flow; fuzz proxy (framing/gzip/chunked); sandbox headless.
- **Docs**: memo ini, architecture diagram, runbook, parity matrix, research memo template.
- **Public-safe**: jangan masukkan data/config/proxy ke public template; repo public tetap app-only.

## 7. Roadmap / gate

1. **Gate 0 — keputusan**: lokasi UI prototipe JS; stack web/TUI; auth dashboard; node primary; body cap/retention.
2. **Phase 0 spike**: API + flow store + dua klien minimal pada flow fake/local; acceptance parity; tanpa perubahan production proxy.
3. **Phase 1**: case file + payload playground; integrasi tab dashboard; reproduce sandbox.
4. **Fase 2 (riset/build)**: 4 shadow diff, 5 flow-as-code, 8 self-conformance (relatif terkendali) -> 6 rule engine -> 7 detective -> 9 flow Git -> 10 mesh.
5. Setiap item: riset singkat -> spike kecil -> kriteria -> build/drop. Jangan langsung production.

## 8. Open questions / keputusan

1. UI prototipe JS dari screenshot: apakah ada di repo/work lain? Reuse atau rebuild?
2. Dashboard auth: pakai session/2FA PHP yang ada? Signed token untuk embed?
3. Node primary: public, local, atau keduanya? Dashboard agregasi sekarang atau nanti?
4. Body cap/retention: usulan 256KB–1MB/flow, 7–30 hari (sesuaikan).
5. Payload playground: hanya halaman test lokal atau staging berizin? Target production?
6. Budget: no paid LLM/API; rule-based/local only?
7. Standalone web UI atau hanya embedded di dashboard racoon?

## 9. Template memo riset

- ID/item:
- Tanggal/owner:
- Pertanyaan riset:
- Hipotesis:
- Metode/eksperimen:
- Data/fixture:
- Temuan/bukti:
- Kriteria sukses/gagal:
- Keputusan (lanjut/ubah/drop):
- Risiko/mitigasi:
- Next action/effort:
- Keterkaitan item lain:

## 10. Spike 0 log (2026-12-09)

- Status: fase 0 spike built & tested. Bukan production.
- Lokasi: `spike/tui-web-parity/`.
- Implemented: FastAPI/Starlette API, SQLite flow store, redaction header, body cap/hash, aksi `mock`/`replay`/`block`/`unblock`, web minimal, Textual TUI, fake source (opt-in), tests, README.
- Verification: `pytest` 7 passed (auth, webhook envelope/redaction/base64, redaction/body cap, aksi/list, TUI list/detail/refresh, config `flow_webhooks`, real core ingestion); web smoke login/dev-token -> flows -> detail -> mock tercermin.
- Acceptance phase 0 pada spike: satu flow source, dua klien, aksi reflect, auth/redaction/body cap. Kini pakai flow real, bukan fake.

### 10.1 Real core integration (2026-12-09)

- Core: `skyproxy_lab.py` tambah opt-in `flow_webhooks` (top-level atau `telemetry.flow_webhooks`), class `FlowWebhook`, dan `LabProxy._emit_flow` pada miss, cache-hit, dan 502 upstream. Payload: envelope `{"kind":"skyflow","schema_version":1,"flow":{...}}` dengan request/response headers, body (text atau base64), status, latency, cache hit, route, error.
- Spike: `/hooks/skyProxy` internal dengan `X-SkyProxy-Spike-Token`, validasi envelope, normalisasi base64, redaction/body cap, sama dengan `FlowStore`/API. Default `create_app`/`run.sh` real (fake hanya `--fake`).
- Config core opt-in, contoh: `"flow_webhooks": [{"id":"spike","url":"http://127.0.0.1:19100/hooks/skyProxy","headers":{"X-SkyProxy-Spike-Token":"dev-webhook-secret"},"body_cap":65536}]`. Tanpa blok ini, perilaku core tidak berubah.
- Verification: spike test 9 passed (SSE/ticket, WS/action, plus auth, webhook, redaction/body cap, actions, TUI, config, real core ingestion); `LabProxy` -> `FlowWebhook` -> `/hooks/skyProxy` -> API/TUI test; `run.sh` default real webhook smoke; regression inti core (routing, middleware, cache, preflight, POST, pool, webhook, replay CLI) lolos di port alternatif 28080/29001/29002/29003. Test port 18080 tidak jalan karena core sedang listen di 18080.
- Known limits: webhook internal butuh secret, bind loopback; body cap spike 2048 display, core 65536; binary base64 didukung di envelope; SSE/WS in-process, no signed token/embed; replay masih simulasi.
- Next: signed token/embed dashboard -> real safe replay -> phase 1 case file/payload playground.

### 10.2 SSE/WS live stream (2026-12-09)

- Spike: `EventHub` in-process dengan queue terbatas (event terbaru menang, seq) untuk SSE dan WS; ticket SSE 60s sekali pakai, WS pakai bearer header. Publish saat ingest dan action.
- Endpoints: `POST /api/events/ticket` (bearer), `GET /api/events/stream?ticket=...` (SSE), `WS /api/ws` (bearer). Web memakai EventSource + ticket; TUI memakai `websockets` WS dan polling 2s sebagai fallback.
- Verification: `pytest` 9 passed, termasuk SSE/ticket dan WS/action; TUI WS connect test (`_ws_live`) pass. Smoke browser web: login -> status `live · ...` dan tabel fake flow terisi (45 rows); web SSE berjalan.
- Known limits: fan-out in-process; multi-worker/proses butuh pub/sub (Redis/broker); ticket SSE 60s; WS bearer header; signed token/embed belum.
- Next: signed token/embed dashboard -> real safe replay -> phase 1 case file/payload playground.

### 10.3 Signed token & embed dashboard (2026-12-09)

- Spike: signed token HMAC-SHA256 `v1.<payload>.<sig>` dengan `sub/iat/exp/jti/scope`; `SKYSPIKE_SIGNING_KEY` untuk key persisten, random per proses bila kosong. Scope `read` dan `readwrite`; read-only di-enforce di API (ingest/action/token mint) dan di UI embed.
- Endpoints: `POST /api/tokens` (butuh static bearer atau signed readwrite; read token 403; ttl 1..86400) dan `GET /embed?token=<signed>` (menginject preauth ke dashboard; `read` -> aksi disembunyikan, `readwrite` -> full; `no-store`, `no-referrer`, CSP dasar).
- Verification: `pytest` 11 passed, termasuk signed scopes/actions/tampered token, token endpoint scope/ttl, embed read/write, expired/tampered token 401. Embed smoke browser: read -> `live`, aksi disembunyikan, read action API 403; readwrite -> `live`, aksi terlihat.
- Known limits: HMAC key in-process; token signed ada di URL embed; CSP dasar tanpa TLS/rate limit; embed bukan production. Bukan pengganti auth server-side yang kuat untuk publik.
- Next: real safe replay -> phase 1 case file/payload playground.

### 10.4 Case file + payload playground (2026-12-09)

- Spike: SQLite `cases`/`case_payloads`/`canary_hits`; `flows.case_id` untuk linking. `POST/GET/PATCH/DELETE /api/cases`, `/payloads`, `/matrix`, `/ping`, public `GET/POST/... /canary/{slug}`. `__CANARY__` diganti URL canary unik; matrix otomatis html/attribute/js/svg (7 payload); ping server-side; delete meng-unlink flow dan cascade payload/hit.
- Web UI: tab Cases, daftar case, detail (canary copy/ping/matrix/delete, payloads manual + matrix, hit tabel referer/UA/IP + link flow), playground create. Flow detail TUI/web menampilkan `case_id` + tombol buka case.
- Verification: `pytest` 15 passed (termasuk 3 uji case/canary/matrix/delete/scope); browser smoke: login -> Cases -> buat case -> 7 matrix -> ping -> hit row + "Buka flow" -> flow detail chip case + "Buka case".
- Known limits: hit harus ke case yang sudah ada (slug canary tidak auto-create case dari nol); matrix hanya generate, belum dieksekusi headless browser; canary publik tanpa rate limit; case di SQLite, belum export/import JSON; Phase 1 UI web, TUI belum punya command case (hanya menampilkan `case_id` di detail flow).
- Next: TUI command `cases`, auto-create/import-export case, headless browser run matrix dengan allowlist, rate limit/retention, dan kaitan ke report existing.

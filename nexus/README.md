# Nexus — attack surface hub

Nexus menghubungkan pipeline subdomain, JS/API miner, laporan, lab calibration, flow telemetry, dan rencana uji ke UI racoon. Tujuannya satu dataset attack surface yang rapi, bukan hasil yang tersebar.

## Akses

- UI: `nexus.php` (login wajib), tambahan menu **Nexus** di top nav.
- Bahasa: default `id`; buka `nexus.php?lang=en` untuk EN (atau `?lang=id`). Pilihan disimpan di cookie `racoon_lang` selama 1 tahun.
- Download file laporan: `nexus_download.php?file=/path/terhadap/Nexus`.
- Data: `/var/lib/racoon/nexus/`
  - `attack/<domain>.json` — node/edge hasil pipeline
  - `js/*.json` — hasil JS/API miner
  - `reports/*.md`, `reports/*.html` — laporan
  - `lab/calibration.json` — hasil calibration lab
  - `agent/plans.json` — rencana dan status approval
  - `snapshots/*.json` — snapshot/diff flow
- Skrip: `/opt/racoon/nexus/*.py`
- Data flow lab: `/var/lib/racoon/skyproxy-flows-lab.sqlite3`
- PTF: `~/ptf` (opsional, modul intelligence-gathering)
- venv opsional: `~/nexus-venv` (sublist3r/theHarvester)

## Alur utama

1. **Surface** — `nexus_pipeline.py --domain DOMAIN [--ptf]`
   - Sumber: crt.sh, Hackertarget, RapidDNS; OTX/DNSDB bila `OTX_API_KEY`/`DNSDB_API_KEY` tersedia.
   - Output: `nexus/attack/<domain>.json` dengan `nodes`, `edges`, `stats`, `sources`, `ptf`.
   - Deduplikasi, resolusi, HTTP status, dan pembeda `new` terhadap snapshot/basis.
2. **JS/API** — `js_api_miner.py URL [--out FILE]`
   - Menelusuri HTML/JS, mengekstrak endpoint, parameter, dan secret.
   - Secret disimpan ter-mask (bukan plaintext); output punya `stats`.
3. **Report** — `report_builder.py --input FINDINGS.json [--title ...] [--severity ...] [--affected ...]`
   - Input: `{"findings": [...]}` atau laporan skyX dengan `api_findings`/`header_issues`/`auth_findings`.
   - Output Markdown + HTML di `nexus/reports/`.
   - Temukan temuan lewat key `findings`, `vulnerabilities`, `issues`, `results`, atau kategori skyX.
4. **Lab** — `lab_calibrate.py`
   - Menjalankan skyX vuln terhadap `http://127.0.0.1:8097` (lab sengaja rentan).
   - Output `nexus/lab/calibration.json`; dengan skyX di `/opt/skyX`
     terpasang, hasil umumnya 4 temuan unik pada 4 jenis (SQLi, XSS,
     Open Redirect, Clickjacking). SSRF/Path Traversal/CMDi belum
     terdeteksi pada kombinasi lab/target ini; versi skyX lain bisa beda.
   - Hanya untuk lokal/pengembangan; jangan exposed.
5. **Telemetry** — `nexus_diff.py`
   - `snapshot --db ... --out ... [--since ...] [--until ...]` → snapshot host/path/endpoint/parameter.
   - `diff --old ... --new ... --out ...` → tambah/hapus host, path, endpoint, parameter.
   - `flows --db ... --limit N` → daftar flow terbaru.
   - UI tab Telemetry menampilkan flow, snapshot, dan diff; snapshot otomatis dibandingkan dengan snapshot sebelumnya bila ada.
6. **Agent** — `agent_plan.py plan|approve|reject|list`
   - `plan --attack ...` membuat rencana aksi (passive refresh, JS miner, scan, vuln) dengan status `pending`.
   - `approve <id>` / `reject <id>` mengubah status. **Tidak ada eksekusi otomatis**; rencana harus direview/disyaktan.
   - UI tab Agent menampilkan plan, aksi, dan tombol approve/reject.

## Tab UI

- `overview` — ringkasan surface, plan, report, lab, flow, snapshot.
- `surface` — form pipeline, statistik, graph SVG, tabel node.
- `js` — form miner, statistik, tabel endpoint/parameter/secret (masked), daftar JS file.
- `report` — form build report, daftar laporan, isi Markdown, unduh.
- `lab` — form calibration, statistik, tabel finding, tautan report lab.
- `telemetry` — tabel flow, form snapshot/diff, ringkasan snapshot/diff.
- `agent` — form plan, tabel plan, aksi, approve/reject.

Semua action POST memakai CSRF dan menjalankan skrip lokal dengan `proc_open`; path input wajib di bawah `/var/lib/racoon/nexus/`.

## Kunci/env

- `OTX_API_KEY`, `DNSDB_API_KEY` opsional. Tidak di-hardcode; bila kosong sumber corresponding di-skip.
- Jangan commit key. Untuk server, gunakan environment/.env yang tepat.
- PTF optional; `--ptf` memerlukan modul PTF yang tersedia.

## Keamanan

- Hanya target yang Anda berwenang untuk uji. Lab hanya `127.0.0.1`.
- Secret hasil miner diparse dan di-mask; plaintext tidak ditulis ke output.
- Laporan masih memuat payload/evidence; redact cookie, token, dan data pribadi sebelum submission.
- Agent plans bukan eksekusi otomatis; approval eksplisit diperlukan.

## Cek cepat

```bash
cd /opt/racoon/nexus
python3 -m py_compile *.py
python3 lab_calibrate.py                 # 4 findings, 4 types (tergantung versi skyX)
python3 report_builder.py \
  --input /var/lib/racoon/nexus/lab/calibration.json \
  --title "Lab Calibration Report" --severity Critical \
  --affected "http://127.0.0.1:8097" --author operator --program "Local Lab"
python3 nexus_diff.py flows \
  --db /var/lib/racoon/skyproxy-flows-lab.sqlite3 --limit 1
python3 agent_plan.py list
```

Data contoh: `nexus/js/sample-fixture.json` adalah output miner dari fixture lokal (3 endpoint, 2 parameter, 3 secret ter-mask, 1 JS file); gunakan sebagai uji UI, bukan hasil target nyata.
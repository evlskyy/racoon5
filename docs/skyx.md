# skyX — arsitektur kerja

skyX menjalankan perintah scanning/OSINT sebagai job antrean, lalu worker mengeksekusinya dan menulis status, log, dan laporan. Dashboard (`skyx.php`) hanya membuat/membaca job; pekerja nyata adalah `skyx_worker.py` yang dijalankan supervisor `skyx_queue.py`.

## Alur

1. **Buat job** — dashboard atau import JSON menulis `data/skyx/jobs/<id>.json` dengan status `queued`. Penulisan memakai `skyx_atomic.save_json_atomic` (temp + fsync + rename + lock), jadi pembaca tidak pernah melihat JSON setengah tertulis.
2. **Supervisi** — `skyx_queue.py` memanggil `run_once()` setiap beberapa detik. Ia memeriksa:
   - `settings.enabled` dan `proxy_up()` (skyProxy lab `:18080`);
   - job `queued` tanpa worker: dispatch setelah grace 20 detik;
   - job `running` yang worker-nya hilang: hentikan proses orphan, lalu retry;
   - job `failed` dengan error transien: retry sampai `max_attempts` (default 3);
   - file `<id>.stop`: batalkan job (termasuk proses orphan), jangan dispatch ulang.
3. **Worker** — `skyx_worker.py` memilih builder command (`build_command`) untuk `nettacker`, `scan`, `vuln`, `subdomains`, atau `terminal`. Command selalu list argv; input divalidasi (`validate_nettacker_inputs` untuk Nettacker).
4. **Eksekusi** — worker menulis job `running` + `pid`, log ke `data/skyx/logs/<id>.log`, dan laporan ke `data/skyx/reports/<id>/`. Terminal memakai PTY dan punya batas waktu (`terminal.timeout`, default 3600 detik, maksimum 8 jam); saat timeout, proses grup di-TERM lalu di-SIGKILL.
5. **Laporan** — parser Nettacker (`extract_nettacker_findings`) menyeragamkan ke `{module, severity, title, description, target, port}`; `skyx.php` membaca job/report dan menampilkan temuan. Job selesai menulis status `done` (atau `failed`) dan `finished`.

## File inti

- `skyx.php` — dashboard/API job, import/export, validasi input admin.
- `skyx_worker.py` — builder command, parser Nettacker, runner terminal/recon/CVE.
- `skyx_queue.py` — supervisor antrean: retry, timeout/orphan, `.stop`, atomic save.
- `skyx_atomic.py` — atomic JSON + lock (Python).
- `app/lib/store.php`, `app/lib/skyx_jobs.php` — store JSON PHP dan helper atomic job.
- `seccollection.py` — penemuan katalog SecCollection; `resolve()` menolak path di luar grup (termasuk symlink) dan menolak `../`/absolute.
- `skyx_report.py` — skema seragam `job-report.json` + ringkasan `job-report.md` untuk nettacker/recon/CVE/terminal.
- `tests/` — test parser, containment, atomic, queue, laporan, dan command.

## Aturan penting

- **Jangan** simpan command shell dari user; job memakai argumen terpisah.
- **Jangan** retry error permanen (`target invalid`, `modul tidak valid`, format salah). Hanya pola transien (`connection refused`, `timeout`, `unreachable`, `proxy`) di-retry.
- **`.stop`** adalah kill-switch: proses running harus dihentikan dulu sebelum job ditandai cancelled.
- **Atomic**: semua tulis JSON memakai temp name unik (termasuk thread/process) + `flock`/`rename`; jangan pakai nama tmp bersama per PID saja.
- **Secret**: `skyProxy-lab.local.json` dan backup berisi kredensial; mode 600, jangan commit ke repo publik.

## Laporan seragam

Setiap job selesai (done/failed/cancelled) menghasilkan `reports/<id>/job-report.json` dan `job-report.md`. Skema:
`racoon.job-report/v1` dengan `job`, `summary` (total/by_severity/by_source), dan `findings` baku `{id, source, tool, kind, title, severity, target, url, port, description, evidence}`.

Sumber temuan: Nettacker (`nettacker.findings.json`), recon/nuclei + fase patch (`recon.json`), CVE-2026-32746, atau job lain yang punya `findings`. Dedupe memakai hash `source|kind|target|title|evidence`.

Detail job punya tautan **Markdown** dan **JSON** (`skyx_download.php?type=report-md|report-json`), di samping laporan native lama.

Picker SecCollection sekarang punya:
- kolom pencarian nama/path/grup;
- daftar favorit (maks 50) dan terakhir dipakai (maks 10) di `localStorage` per browser;
- tombol ☆/★ untuk toggle favorit;
- hitung hasil pencarian (`X dari Y cocok`).
Pilihan utama tetap `seccollect_file`; favorit/recent hanya kenyamanan UI dan memicu `change` normal.

## Cek cepat

```bash
cd /opt/racoon
python3 tests/test_seccollection.py
python3 tests/test_nettacker_parser.py
python3 tests/test_skyx_worker.py
python3 tests/test_skyx_atomic.py
python3 tests/test_skyx_queue.py
python3 tests/test_skyx_report.py
php tests/test_store_atomic.php
bash bin/status.sh
```

`bin/status.sh` harus menampilkan `18 OK, 0 problem`. Lab :18080 memakai Basic auth `iamsky` dari `skyProxy-lab.local.json` (file 600); ping tanpa auth harus `401`.
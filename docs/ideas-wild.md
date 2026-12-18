# Ide liar: maturity, quarantine, dan architecture-as-map

Disave biar nggak hilang kalau laptop restart. Prinsip utama: **satu sumber kebenaran**
(manifest per modul). Badge kedewasaan, quarantine, dan peta arsitektur dibaca dari
manifest + struktur folder, bukan ditulis manual.

Catatan status: repo sekarang masih flat (`nexus.php`, `skyProxy.py`, `spike/`, dsb.).
Struktur `apps/`, `services/`, `modules/` masih rencana, bukan kondisi nyata.

## 1. Maturity badge + quarantine zone

Setiap modul punya `manifest.yaml`:

    modules/nexus/manifest.yaml
      name: nexus
      maturity: core          # core | lab-spike | experimental
      owner: racoon
      reviewed: 2026-12-11
      review_by: 2027-03-11
      tests: tests/test_nexus.py

Aturan:
- core: test wajib pass, review maksimal 90 hari, boleh di-deploy.
- lab-spike: boleh di non-prod, tidak boleh di-import oleh core tanpa allowlist eksplisit.
- experimental: default; tidak boleh dipakai production.
- file tanpa manifest = experimental, grace 14 hari, lalu masuk quarantine.
- kandidat quarantine: `*.bak-*`, `spike-*`, `*_old.*`, `*.tmp`, isi `spike/` yang kedaluwarsa.

Alur `ops/quarantine.py`:
1. default `--dry-run`: tampilkan file yang akan dipindah + alasannya.
2. `--apply`: pindah ke `_quarantine/<tanggal>/<path asli>`, tulis `_quarantine/index.yaml`
   (reason, sha256, original path, expiry, tanggal dipindah).
3. Jangan pernah hapus otomatis. Hapus manual setelah >= 30 hari dan dicek ulang.
4. `_quarantine` dikecualikan dari build/lint/test/import. CI gagal kalau ada import
   dari sana atau file aktif merujuk modul yang sudah quarantine.
5. `ops/quarantine.py --restore <id> --reason "..."` memindah balik; tetap butuh review.

Eksepsi: test fixture yang sengaja butuh nama lama masuk `exceptions.yaml` dengan expiry.

Untuk repo ini: ada banyak `*.bak-*` (config, skyProxy.py, skyproxy_lab.py). Mulai dari
dry-run. Peringatan: file backup bisa berisi secret/cookie, jadi jangan di-commit;
pindah ke quarantine lokal atau hapus setelah dicek.

## 2. Architecture-as-map generator

Input: struktur folder + manifest + graf import.
- Python: `ast`. PHP: `token_get_all` (regex cadangan). JS: eslint/madge kalau ada.
- Edge: import, route, queue produce/consume, http call, config.

Output:
- `docs/architecture/map.mmd` — Mermaid, di-commit, bisa direview di git.
- `docs/architecture/map.json` — data mentah untuk tool lain.
- `docs/architecture/map.html` — interaktif: bubble/force, grup per top-level dir,
  filter maturity, klik node → panel (path, maturity, owner, review, tests, edges),
  pencarian. Layout deterministik (seed + sort) supaya diff bersih.

Auto-update: pre-commit + CI `ops/gen_arch_map.py --check` (gagal kalau file
generated tidak sesuai). Regenerate saat push atau manual.

Jujur soal batas: dynamic import, config runtime, DB/queue tidak selalu terdeteksi.
Bedakan edge *declared* (solid, dari manifest) vs *inferred* (dashed, dari scan);
jangan klaim akurasi 100%. Jangan embed banner base64 di HTML — pakai asset luar,
file-nya jadi raksasa.

## 3. Rollout kecil (jangan sekaligus)

1. Simpan ide ini di docs.
2. `ops/quarantine.py --dry-run` di repo sekarang; apply setelah git commit/backup.
3. `ops/gen_arch_map.py` v1: tree + manifest, keluaran Mermaid dulu; HTML belakangan.
4. Baru migrasi ke `apps/collector-web`, `services/`, `modules/`. Migrenasi sekaligus
   akan memutus include path PHP — butuh rewrite path + test per tahap.

## 4. Tambahan: risiko endpoint publik & prioritas

- `beacon.php`/`p.php` menerima JSON (dom, ls, ss, cookies, ip, ua, url, referer).
  Kalau terbuka ke internet tanpa rate limit/filter/allowlist, jadi tempat
  penumpukan data sensitif + salah pakai. Koleksi harus punya tujuan, TTL, dan
  allowlist field; cookie jangan disimpan mentah kalau nggak benar-benar perlu.
- `skyProxy`/`skyx_queue`/`skyx_worker`/`nexus_pipeline`: kredensial lemah,
  binding terbuka, input tidak divalidasi = risiko host. Bind ke localhost/
  interface lab, token per-service, jangan jalan sebagai root, validasi input.
- Artefak campuran (`spike.db`, `.bak-*`, `.venv`, data/laporan) tanpa isolasi/
  enkripsi = bocor kalau host kompromi. Pindahkan data dari web root, permission
  ketat, backup terenkripsi, bersihkan artefak nggak dipakai. Cek git history;
  kalau sempat commit, anggap compromised dan rotasi, hapus saja tidak cukup.

Prioritas kalau cuma bisa satu: isolasi jaringan/binding dulu (hentikan paparan,
paling murah), lalu auth/akses, lalu pembersihan/data. Setelah itu uji dari
jaringan luar pastikan port lab tertutup.

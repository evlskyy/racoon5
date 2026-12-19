# Ide liar — direalisasikan bertahap

Dicatat 13-14 Des 2026. Yang ditandai SELESAI sudah hidup di lab;
sisanya adalah antrean yang disengaja agar tidak mengubah banyak hal
sekaligus di ekosistem yang sedang berjalan.

## Sudah diimplementasikan

- **Dashboard analytics pengganti Pro** (`racoonwan.php`): event detector,
  grouping action/risk/attack, path terbanyak, kejadian terbaru tersamar,
  status container, flows skyProxy, probe live lima hostname, dan
  agregasi event Cloudflare per-hostname bila token read-only tersedia.
- **Grafik detector per jam**: 24 bucket jam terakhir dari
  `mgt_detect_log_basic`, termasuk jam kosong bernilai nol.
- **Command palette Ctrl+K** di layout global: semua halaman dari menu
  atas bisa dicari dan dibuka dengan keyboard (↑↓, Enter, Esc).
- **Menu racoonWAF** di navigasi utama, di antara Alur dan Nexus.
- **Ecosystem health check** (`ops/ecosystem-health.sh`): satu laporan
  read-only untuk service, port, backup terakhir, restore drill, tunnel,
  status WAF, dan proses agent.
- **Backup/restore yang terbukti**: path unit yang basi diperbaiki,
  backup manual sukses, restore drill PASS ke staging temp.
- **WAF admin-only live**: tunnel `racoon.` → racoonwan :8443 →
  skyProxy :18080. Callback publik tetap bypass; port 80 instalasi asal tidak disentuh.

## Antrian berikutnya (urut dampak vs risiko)

1. **Peta arsitektur otomatis** (`ops/gen_arch_map.py` v1): inventaris
   file PHP/Python + manifest modul menjadi Mermaid yang bisa di-diff.
   HTML interaktif belakangan; akurasi edge dinyatakan jujur
   (declared vs inferred), tidak diklaim 100%.
2. **Timeline korelasi satu layar**: login gagal, beacon baru, event
   detector, dan job skyX dalam satu urutan waktu per hostname.
   Sumbernya sudah ada (audit.jsonl, detect_log, flows SQLite).
3. **Canary rantai publish**: satu payload lab internal yang memanggil
   beacon secara berkala; kegagalan di titik mana pun membuat health
   check merah sebelum pengguna menyadarinya.
4. **Detektor anomali beacon**: lonjakan per payload/origin/UA dibanding
   baseline 7 hari, dikirim lewat kanal alert yang sudah ada.
5. **Evidence vault bug bounty**: templat scope/ROE per program,
   redaksi otomatis untuk token/cookie/IP penuh, dan bundle hash-chain
   memakai pola `ops/evidence.py` yang sudah ada.
6. **Domain watch keluarga domainkamu.com**: probe yang sudah ada di racoonwan.php
   diperluas menjadi riwayat berkala (status, waktu, ukuran, kegagalan
   beruntun) untuk domainkamu.com, hybrid, express, xss, racoon, public.
7. **Pengelompokan navigasi**: menu atas yang panjang dipecah menjadi
   grup Pantau (Proxy/Alur/racoonWAF), Lab (Nexus/skyX/Tools), dan
   Admin (API/Admin/Audit) setelah palet perintah terbukti cukup.
8. **Migrasi penyimpanan bertahap**: reports dari JSON dipindah ke
   SQLite transaksional per domain data, dengan ekspor JSON tetap
   dipertahankan untuk backup. Jangan dilakukan sekaligus.

## Prinsip yang tidak dilanggar oleh ide mana pun di atas

- Tidak ada bypass lisensi Pro SafeLine; fitur di atas dibangun dari
  data lokal/cloud milik sendiri.
- Callback publik blind tidak diblokir WAF; permukaan admin yang dilindungi.
- Tidak ada rahasia, token, atau payload mentah yang dicetak ke halaman
  ringkasan; IP dan detail sensitif disamarkan.
- Setiap perubahan produksi dimatikan lewat satu verifikasi yang bisa
  diulang (health/outcome) sebelum dianggap selesai.

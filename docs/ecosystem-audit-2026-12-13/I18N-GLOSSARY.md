# Glossary bahasa untuk UI racoon

Catatan ini menetapkan satu pegangan istilah untuk teks antarmuka.
Sumber kebenarannya tetap sistem i18n yang sudah ada di proyek ini:
`lib/i18n.php` membaca `lib/i18n-data.php`, lalu menimpanya dengan
`lib/i18n-extra.php` dan `lib/i18n-builder.php`. Urutan fallback di
fungsi `t()` adalah bahasa aktif, lalu Bahasa Indonesia, lalu kunci
mentah. Karena itu kunci yang hilang tidak jatuh ke bahasa Inggris,
melainkan tampil apa adanya. Kunci baru wajib selalu datang berpasangan.

Soal repo yang Anda kirim: alamat `NVIDIA/auto-antology` membalas 404.
Repo NVIDIA yang relevan adalah `NVIDIA/auto-ontology`. Isinya skill
semantic layer dan text-to-SQL untuk Auto Ontology, bukan alat lokalisasi
UI. Yang saya pinjam adalah prinsipnya: satu glossary sebagai sumber
kebenaran istilah. Runtime, Helm, dan MCP-nya tidak dipasang ke lab ini.

## Istilah utama

| Indonesia | English | Catatan |
|---|---|---|
| Dasbor | Dashboard | Label menu utama |
| Payload | Payload | Tidak diterjemahkan |
| Sesi | Sessions | |
| Alur | Flows | Khusus skyProxy |
| Catatan | Notes | |
| Notifikasi | Alerts | |
| Masuk | Log in | Kata kerja tombol login |
| Keluar | Logout | |
| Nama pengguna | Username | |
| Sandi | Password | |
| Cari | Search | |
| Waktu | Time | Kepala kolom dan label waktu |
| Ukuran | Size | Kepala kolom ukuran respons |
| Jumlah | Count | Kepala kolom hitungan |
| Terbaru | Latest / recent | Ikuti konteks kalimat |
| Container sehat | Healthy containers | Khusus kartu status racoonwan |

## Nama yang tidak diterjemahkan

Nama berikut tetap sama di kedua bahasa:

- racoonwan⁵ untuk nama tampil, racoonWAF untuk label menu
- skyProxy, skyX, Nexus, Plugin, API, WAF
- Nama domain, nama file, nama perintah, dan nilai `action`/`risk` mentah
  dari detector tetap ditampilkan apa adanya bila itu data aslinya

## Aturan penulisan teks UI

1. Teks yang dilihat pengguna lewat `t('kunci')`. Jangan menambah teks
   hardcoded baru di halaman PHP.
2. Kunci baru dituliskan di Indonesia dan Inggris sekaligus di
   `lib/i18n-extra.php`, lalu paritasnya dicek dengan skrip hitung kunci.
3. Kalimatnya pendek dan langsung. Tanpa pembuka basa-basi, tanpa
   klaim yang belum terbukti, dan tanpa tanda pisah panjang di prosa.
4. Pengecualian yang memang data: hostname, path, nama file, perintah
   terminal, dan nilai mentah dari API atau database.

## Hasil audit 13 Desember 2026

Kamus sebelum perubahan hari ini sudah sejajar: 822 kunci Indonesia dan
822 kunci Inggris, tanpa kunci hilang di salah satu sisi. Ketidakkonsistenan
yang terlihat berasal dari halaman yang lebih baru dan masih menulis teks
langsung di PHP, bukan dari kamusnya. Halaman yang paling banyak teks
hardcoded-nya adalah `desktop.php`, `tools.php`, `terminal.php`,
`payloads.php`, dan `nexus.php`.

Perubahan pada audit ini:

- 40 kunci baru `waf.*` ditambahkan ke Indonesia dan Inggris sekaligus.
- Seluruh teks pada `racoonwan.php` dipindah memakai kunci tersebut.
- Halaman login ternyata sudah memakai `t()` untuk semua labelnya,
  jadi tidak diubah.

Tahap lanjutan pada 14 Desember 2026 menyelesaikan sisa teks hardcoded:

- `desktop.php` seluruhnya memakai `t()`, termasuk aria-label, isi
  jendela Tentang, taskbar, menu Start, dan modal terminal baru.
- `assets/desktop.js` dan `assets/terminal.js` membaca `DESKTOP_I18N`
  dan `TERMINAL_I18N` yang diinjeksi `desktop.php`, jadi badge berjalan,
  status koneksi, tombol Matikan/Bawah, dan pesan error ikut berganti
  bahasa. String fallback di JS hanya dipakai bila injeksi absen.
- `payloads.php` memakai kunci untuk label form, hint, opsi mode dan
  koleksi, catatan screenshot, chip filter, dan ringkasan daftar.
  Nama teknis seperti DOM, localStorage, dan Cookies tetap apa adanya.
- `nexus.php` memakai kamus `nexus/i18n-data.php` untuk flash, error,
  judul grafik, dan label yang tadinya hardcoded. Satu bug lama
  diperbaiki di situ: kode memanggil `nx('col.new')` padahal kuncinya
  `col_new`, sehingga badge baru sempat menampilkan teks kunci mentah.

Hasil akhir tahap ini: kamus utama 948 kunci per bahasa dan kamus
Nexus 220 kunci per bahasa, tanpa kunci hilang di sisi mana pun.
Sisa teks hardcoded yang tersisa hanya pengecualian yang disengaja:
nama properti teknis, path file, satuan `ms`, dan nilai data mentah.
Lint PHP dan JS bersih, dan keenam halaman yang disentuh membalas
401 tanpa login lewat WAF, sama seperti sebelum perubahan.

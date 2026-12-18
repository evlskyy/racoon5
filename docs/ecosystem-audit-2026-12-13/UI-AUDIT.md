# Audit UI racoon — 13 Desember 2026

Audit read-only terhadap struktur layout, CSS, dan halaman PHP.
Screenshot acuan: dasbor/racoonwan pada tema ezXSS.ui (lebar penuh, zoom 80%).

## Ringkasan

Fondasinya sebenarnya rapi: satu layout header/footer untuk semua halaman,
sistem tema (Dracula/Cobra/Ares/ezXSS.ui) lewat cookie, komponen bersama
(`card`, `kpi-row`, `tbl`, `page-head`), dan breakpoint responsif yang
sudah ada. Masalahnya bukan tampilan dasar — melainkan kepadatan navigasi,
inkonsistensi penulisan style per halaman, dan aksesibilitas dasar yang
belum menyeluruh.

## Temuan prioritas

### P1 — Navigasi atas terlalu padat

`lib/layout.php` me-render 17 tautan sekaligus dalam satu baris flex:
Dasbor, Payload, Sesi, Proxy, Alur, racoonWAF, Nexus, Plugin, skyX,
Desktop, Tools, Catatan, Notifikasi, API, Admin, Audit log — ditambah
pemilih tema, bahasa, dan menu profil.

Di `assets/style.css` baris itu tidak wrap di desktop dan baru wrap penuh
di `<=760px` (`assets/app.css`). Akibatnya di lebar laptop biasa tampilannya
sesak (terlihat dari screenshot: semua menu berhimpit dalam satu baris
tipis), dan di mobile menu turun menjadi beberapa baris penuh yang
mendorong konten ke bawah.

Perbaikan yang disarankan, bertahap:

1. Jadikan menu utama hanya aksi primer: Dasbor, Payload, Sesi, Proxy,
   racoonWAF, Nexus.
2. Kelompokkan sisanya memakai pola dropdown yang sudah ada
   (profile/lang memakai pola yang sama): Pantau (Alur, Proxy, racoonWAF),
   Lab (Nexus, skyX, Desktop, Tools, Plugin), Admin (Notifikasi, API,
   Admin, Audit log).
3. Di mobile tampilkan bottom bar 5 aksi utama + tombol Lainnya yang
   membuka command palette `Ctrl+K` yang sudah terpasang.

### P1 — Aksesibilitas dasar belum merata

Bukti dari audit file:

- Tidak ada skip-link dan tidak ada `:focus-visible` global. Yang ditemukan
  hanya focus style lokal di `desktop.css` dan `payload-builder.css`.
  Input form memang punya outline (`style.css`), tetapi tautan dan tombol
  navigasi bergantung pada default browser yang tidak konsisten antar tema.
- Tidak ditemukan `prefers-reduced-motion` di CSS mana pun.
- Halaman dengan tombol ikon terbanyak: `flows.php` (23 button),
  `desktop.php` (20), `skyx.php`, `nexus.php` — tombol ikon seperti ini
  wajib punya `aria-label`; belum diaudit satu per satu di sini.
- `flows.php` dan `note.php` masing-masing punya 2 `<h1>`; judul modal/
  panel sebaiknya diturunkan ke `<h2>` supaya hierarki halaman satu H1.

Sudah diperbaiki pada audit ini (aditif, tanpa mengubah tampilan tema):

- Skip-link “Lewati ke konten utama” di `lib/layout.php`
  (`<main id="main-content">`)
- `:focus-visible` global dan blok `prefers-reduced-motion` di akhir
  `assets/app.css`
- Navigasi dikelompokkan (Pantau/Lab/Admin) dengan ikon garis kecil
  satu set di menu dan grup; kartu KPI `racoonwan.php` memakai chip ikon,
  termasuk logo racoonwan asli pada kartu container/WAF

### P1 — Inline style terkonsentrasi di halaman kompleks

Jumlah `style=` terbanyak: `skyx.php` 31, `racoonwan.php` 13, `nexus.php` 11,
`pengaturan.php` 9, `proxy.php` 7. Inline style membuat kartu dan tabel
sulit diseragamkan antar tema, dan perubahan spacing harus dilakukan
per halaman.

Target perbaikan: pindahkan pola yang berulang ke kelas bersama di
`assets/app.css` — misalnya baris grafik (`waf-bar-row` sudah dipakai
`racoonwan.php` tapi masih inline), `kv` grid, dan utility teks mono —
lalu hapus inline-nya halaman per halaman saat disentuh, bukan refactor
sekaligus.

### P2 — Fragmentasi CSS

Ada 11 file CSS di `assets/` plus `assets/ezxss/app.css`. Tema ezXSS.ui
memiliki 26 breakpoint sendiri, jauh lebih banyak dari lapisan dasar.
Akibatnya perilaku responsif berbeda antar tema dan sulit diprediksi.

Arah perbaikan: satu lapisan token/variabel tema (`theme.css`) + satu
lapisan komponen (`app.css`/`style.css`), sisanya dinyatakan sebagai
tambahan per halaman melalui parameter `$styles` yang sudah ada di
`layout_header()`. Jangan menggabungkan file secara membabi buta —
urutan cascade saat ini adalah bagian dari perilaku tema.

### P2 — Tabel data panjang

Halaman flows, audit, sesi, dan laporan memakai tabel lebar. Sebagian
sudah dibungkus `overflow-x: auto`, tetapi belum konsisten dan header
tabel tidak sticky. Perbaikan kecil yang berdampak besar: bungkus semua
`.tbl` dalam `.table-wrap` dan buat `thead` sticky di dalam kontainer
scroll halaman yang memang panjang.

### P2 — Status ekosistem tidak terlihat dari header

Pengguna harus membuka halaman terpisah untuk tahu apakah app, kedua
skyProxy, WAF, dan backup terakhir sehat. Ide liar yang masuk akal:
strip status kecil di topbar (dot + label) yang dibaca dari file cache
hasil `ops/ecosystem-health.sh`, bukan menjalankan pemeriksaan berat
di setiap request. Cache ringkas yang diperbarui oleh timer bangun
pagi / setelah backup adalah pola yang aman.

## Yang sudah baik dan jangan diutak-atik

- Sistem tema 4 gaya dengan cookie + localStorage dan tanpa flash
  (script inline di `<head>`)
- Palet perintah Ctrl+K yang baru ditambahkan
- Halaman racoonwan memakai komponen yang sama (`kpi-row`, `card`, `tbl`)
  sehingga terasa menyatu dengan aplikasi
- Screenshot beban berat (nexus agent, flows) sudah memakai layout
  kartu yang konsisten secara visual

## Urutan pengerjaan yang disarankan

1. **Selesai pada audit ini:** skip-link, focus global, reduced motion.
2. **Berikutnya:** pengelompokan navigasi + bottom bar mobile (tampilan
   berubah, perlu screenshot review dari pemilik).
3. **Setelah itu:** sentralisasi inline style halaman per halaman
   mulai dari skyx.php, racoonwan.php, nexus.php.
4. **Terakhir:** status strip ekosistem dari cache health check dan
   perapihan hierarki h1 pada flows.php/note.php.

Tidak ada perubahan perilaku aplikasi, data, atau API dalam audit UI ini.

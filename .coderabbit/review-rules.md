# Aturan review racoon⁵

- Jangan terima perubahan yang menambah secret, token, password, cookie asli, data pengguna, atau laporan nyata.
- Pastikan auth, CSRF, rate limit, dan batas request tidak dilemahkan. Jangan menonaktifkan validasi tanpa alasan yang jelas dan test pengaman.
- Perubahan perilaku wajib ada test. PHP, JavaScript, dan Python harus lolos lint/check yang relevan.
- Dokumentasi memakai domainkamu.com atau domain contoh lain; jangan menulis domain, token, atau kredensial pribadi.
- Blind XSS dan rekon hanya untuk target milik sendiri atau yang punya izin tertulis. Jangan merekomendasikan abuse atau akses tanpa izin.
- Jelaskan dampak ke alur tunnel, proxy, WAF, dan Docker/bare metal. Jangan mengasumsikan satu deployment sama dengan yang lain.
- Jika PR menyentuh deploy, jangan mengasumsikan token di repo; token hanya di file lokal/secret manager.
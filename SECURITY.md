# Keamanan

Racoon⁵ adalah alat untuk pembelajaran, uji persisian, dan pemantauan pada sistem milik sendiri atau yang punya izin tertulis. Jangan menggunakannya untuk target milik orang lain.

## Laporkan masalah keamanan

Jangan buka issue publik untuk vulnerability, exploit, atau kebocoran kredensial. Kirim laporan privat lewat kanal GitHub yang tersedia atau hubungi maintainer. Sertakan:

- versi/rilis dan deployment (Docker/bare metal/tunnel),
- dampak dan asumsi,
- langkah reproduksi minimal tanpa payload eksploitasi lengkap,
- data sintetis/log tanpa secret.

Jangan tempel `TUNNEL_TOKEN`, `CF_API_TOKEN`, password, cookie, atau data pengguna di issue/PR. Kalau sudah terlanjur, rotasi dan hapusnya dari history/repositori.

## Batasan

- Uji hanya pada sistem yang Anda miliki atau beri izin tertulis.
- Blind XSS/JS injection memicu eksekusi di browser target; butuh etika dan legal.
- Token dan secret hanya di file lokal/secret manager; jangan di repo.
- `racoon-data/` tidak di-commit; laporan/sesi/pengguna tetap lokal.
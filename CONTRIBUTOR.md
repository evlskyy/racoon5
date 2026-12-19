# Berkontribusi pada racoon⁵

Terima kasih sudah tertarik. Baca bagian ini sebelum membuka pull request. Aturannya sama untuk bahasa Indonesia dan Inggris.

## Indonesia

### Cara berkontribusi

1. Fork repo dan buat branch khusus untuk perubahanmu, misalnya `git checkout -b perbaikan/form-validasi`.
2. Kerjakan perubahan, lalu commit dengan pesan yang menjelaskan apa yang berubah dan kenapa.
3. Jalankan pemeriksaan yang sesuai (lihat Aturan).
4. Buka pull request ke branch utama. Jelaskan perubahanmu, cara mengujinya, dan dampaknya.

Jangan push langsung ke branch utama atau ke repo orang lain. Sebelum merge, kamu butuh persetujuan dari maintainer. Kalau rencananya besar, pecah menjadi beberapa pull request kecil supaya mudah ditinjau.

### Aturan

- Paritas i18n: kalau kamu mengubah kunci yang tampil ke pengguna, tambahkan atau perbarui padanan ID dan EN. Kunci baru tanpa padanan di salah satu bahasa dianggap belum selesai.
- PHP: jalankan `php -l <file>` untuk setiap file PHP yang berubah.
- JavaScript: jalankan `node --check <file>` untuk setiap file JS yang berubah.
- Tes: jalankan test yang relevan di `tests/`. Perubahan perilaku wajib ikut dilindungi test.
- Jangan masukkan data pengguna, laporan nyata, atau token ke kode, komentar, atau fixture test.
- Jangan refactor luas di PR yang berisi perbaikan kecil. Pisahkan refaktor dan perbaikan kalau perlu.

### Kebijakan data

- `racoon-data/` tidak di-commit. Isinya laporan, sesi, pengguna, avatar, dan log.
- `.env` tidak di-commit. `TUNNEL_TOKEN`, `CF_API_TOKEN`, password, dan API key hanya boleh ada di file lokal atau secret manager.
- Kalau butuh contoh data, pakai data sintetis dan domain contoh seperti `example.com` atau `domainkamu.com`.
- Jangan mengunggah screenshot yang menampilkan data nyata.

### Gate CI dan guard

Semua PR lewat workflow `ci`, `pr-guard`, dan review. PR tanpa issue terhubung, judul Conventional Commit, atau file sensitif akan ditandai `needs-work` dan tidak lolos gate. Auto-merge dimatikan; merge hanya manual setelah review dan check hijau. Jangan mencoba menonaktifkan workflow dari PR.

### Lisensi

Kontribusi kamu diterbitkan di bawah MIT, sama dengan lisensi proyek (lihat LICENSE). Dengan mengirim pull request, kamu setuju bahwa kode dan kontribusinya bisa dipublikasikan di bawah lisensi tersebut.

## English

Thanks for your interest. Read this section before opening a pull request. The rules are the same for Indonesian and English.

### How to contribute

1. Fork the repository and create a branch for your change, for example `git checkout -b fix/form-validation`.
2. Make the change and commit with a message that explains what changed and why.
3. Run the checks that apply (see Rules).
4. Open a pull request against the main branch. Describe the change, how you tested it, and the impact.

Do not push directly to the main branch or to someone else's repository. You need maintainer approval before a pull request is merged. If the change is large, split it into several small pull requests so review is easier.

### Rules

- i18n parity: if you change a key shown to users, add or update both the Indonesian and English strings. A new key without a counterpart in one language is considered unfinished.
- PHP: run `php -l <file>` on every PHP file you change.
- JavaScript: run `node --check <file>` on every JS file you change.
- Tests: run the relevant tests under `tests/`. Behaviour changes must be covered by a test.
- Do not add real user data, real reports, or tokens to code, comments, or test fixtures.
- Keep unrelated refactors out of a small bug-fix pull request. Split refactoring and fixing when needed.

### Data policy

- Do not commit `racoon-data/`. It contains reports, sessions, users, avatars, and logs.
- Do not commit `.env`. `TUNNEL_TOKEN`, `CF_API_TOKEN`, passwords, and API keys belong in local files or a secret manager only.
- If you need sample data, use synthetic data and example domains such as `example.com` or `domainkamu.com`.
- Do not upload screenshots that show real data.

### CI dan guardrails

Every PR goes through the `ci`, `pr-guard`, and review workflows. A PR without a linked issue, a Conventional Commit title, or with sensitive files will be labelled `needs-work` and will not pass the gate. Auto-merge is disabled; merge is manual after review and green checks. Do not try to disable workflows from a PR.

### License

Contributions are released under the MIT license, the same as the project (see LICENSE). By opening a pull request, you agree that your code and contribution can be published under that license.
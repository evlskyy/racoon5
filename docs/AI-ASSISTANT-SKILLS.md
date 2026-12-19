# Catatan: adopsi skill cybersecurity ke asisten AI racoon

Ditandai: 2026-12-18 (arahan pemilik proyek).

## Sumber

- Library: `mukul975/Anthropic-Cybersecurity-Skills` (818 skill, Apache-2.0).
- Salinan lokal: `~/.agents/cybersecurity-skills`, subset aktif: `~/.agents/cybersecurity-skills-active`.

## Arah yang diputuskan

- Skill adalah playbook agen AI (YAML frontmatter + prosedur Markdown), bukan modul
  executable. Jangan dimasukkan ke engine skyX sebagai fitur runtime.
- Untuk adopsi ke produk, bagian yang paling bernilai adalah isi prosedurnya:
  1. Checklist XSS/CSP -> payload builder (analisis CSP) dan fase `skyxss_patch`.
  2. Source -> sink DOM -> langkah analisis JS (`analyze_js_files`) di `skyx_worker.py`.
  3. Pola log WAF (SQLi) -> tampilan/aturan log WAF racoon.
- Setiap adaptasi wajib atribusi Apache-2.0 (sebutkan sumber dan lisensi library).

## Aturan kerja

- Implementasi ke racoon hanya setelah disepakati; jangan commit tanpa persetujuan.

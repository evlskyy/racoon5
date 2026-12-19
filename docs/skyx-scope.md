# skyX scope controller

`skyx_scope.py` adalah gate default-deny untuk aksi tool/network skyX. Target,
tool, dan action harus semua ada di policy; deny rule dan hard-deny action
menang. Aksi yang butuh approval harus diberi `approved` eksplisit.

## Policy

Contoh: `skyx_scope.example.json`. Salin ke
`racoon-data/skyx/scope.json`, lalu isi:

- `authorization.reference` / `owner`: rujukan scope/contract dan pemilik target.
- `targets.domains` / `ip_cidrs`: target yang diizinkan. `allow_subdomains`
  hanya true jika subdomain memang termasuk scope.
- `tools.allow`: nama tool yang boleh dipakai (`http_get`, `http_post`, `none`,
  dll). Tool tidak ada di daftar ini ditolak.
- `actions.allow`: aksi yang boleh (`network_read`, `network_write`,
  `skill_no_tools`, `command_run`, `tool_use`, dll).
- `approval.required`: action yang butuh persetujuan manusia.
- `limits`: batas request/waktu.
- `audit.path`: log keputusan; path relatif mengikuti lokasi policy.

Audit mencatat decision, target, tool, action, dan nama parameter — bukan nilai
parameter, agar secret tidak ikut terlog.

## Integrasi worker

`scope_policy` dibaca dari `settings.json` saja. Job tidak boleh memilih policy
sendiri; kalau job membawa `scope_policy` sementara settings kosong, job ditolak
(`scope policy must come from settings, not job payload`). Kalau settings tanpa
policy dan job tidak `scope_required`, job ditandai eksplisit sebagai `legacy`
(`scope_enforced=false`, `scope_mode=legacy`) — bukan dianggap berizin.

Kalau policy terpasang, target/tool/action dicek sebelum worker menjalankan apa
pun. Kalau gagal, job failed dengan `scope: <reason>` dan tidak ada side effect.
Approval tidak boleh diisi dari job payload; sekarang selalu `false` di preflight,
jadi action butuh approval akan ditolak sampai ada mekanisme approval terpisah
yang server-side. Audit gagal membuat action ditolak (`audit_unavailable`).

Action yang dipakai worker sekarang:

- skill tanpa tools: `skill_no_tools`, tool `none`, target tidak diperlukan.
- skill dengan tools: `tool_use`, tool pertama, target job.
- command lain: `command_run`, tool = command, target job.

Untuk agent loop tool-call, panggil `evaluate_action()`/`assert_allowed()` pada
setiap tool call, bukan sekali di awal. Controller ini belum menjalankan tool;
ia hanya gate-nya.

## Uji

```bash
cd /opt/racoon
python3 -m unittest tests.test_skyx_scope -v
python3 skyx-engine/skyx_scope.py --policy skyx-engine/skyx_scope.example.json --tool http_get --action network_read
```

CLI keluar 0 untuk allow, 3 untuk deny, 4 untuk error policy.

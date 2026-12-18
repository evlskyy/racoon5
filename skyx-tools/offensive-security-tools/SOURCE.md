# offensive-security-tools — integration note

Upstream: https://github.com/geeknik/offensive-security-tools
(CC0-1.0 per upstream LICENSE, vendored here verbatim: README.md, LICENSE.)

## What was matched and embedded

The upstream repository currently contains a single LLM-generated script
(`CVE-2026-32746.py`): a telnet worm/dropper sketch with rootkit and EFI
persistence functions. It does **not** implement the actual CVE-2026-32746
trigger (no LINEMODE SLC suboption is ever crafted), so executing it would
not test the vulnerability — it would only run an unrelated worm.

Instead, racoon embeds the *capability* as a safe detector in the skyX
engine (`run_cve_2026_32746_job` in `skyx_worker.py`), implemented from the
public GNU inetutils advisory for CVE-2026-32746 (out-of-bounds write in
the LINEMODE SLC handler `add_slc`, inetutils through 2.7, CVSS 9.8):
connect to TCP/23, send a benign SLC suboption as baseline, then a probe
SLC suboption with many out-of-range triplets on a fresh connection, and
classify the target from the differential connection outcome. No worm,
rootkit, persistence, or payload delivery is performed.

The upstream worm script is deliberately **not** vendored or executed.

# Contributing to racoon⁵

Thanks for your interest in improving racoon⁵. For the detailed guide (Indonesian + English), see [CONTRIBUTOR.md](./CONTRIBUTOR.md).

## Quick start

- Read the [README](./README.md) and [INSTALL.md](./INSTALL.md).
- Use racoon⁵ only on systems you own or have explicit written permission to test.
- For security vulnerabilities in racoon⁵ itself, do **not** open a public issue. See [SECURITY.md](./SECURITY.md).

## Pull requests

1. Fork the repo and create a branch for your change.
2. Make focused changes and commit with a clear message.
3. Run checks relevant to your change:

```bash
python3 -m py_compile ops/page_monitor.py tests/test_page_monitor.py
python3 tests/test_page_monitor.py
php -l app/waf.php
php tests/test_page_monitor_ui.php
```

4. Open a pull request describing the problem, the change, and how you verified it.

Do not commit secrets, private targets, or captured data.

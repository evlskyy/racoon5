# Bugs: Nettacker Rebuilt

All verified bugs from testing are listed below.

| Bug ID | Severity | Description | Steps to Reproduce | Expected | Actual | Status |
| --- | --- | --- | --- | --- | --- | --- |
| BUG-001 | S3 | Results table padding is tight on mobile | 1. Open `/scans/{id}` on 390px viewport. 2. Observe text truncation. | Responsive, wrap text gracefully. | Text overflows cell boundary. | Fixed in commit `b382ef` |

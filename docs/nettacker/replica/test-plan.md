# Test plan: Nettacker Rebuilt

Build: `main` Date: 2024-12-12 Env: local, seed data

| case | flow | type | steps | expected | auto | result |
| --- | --- | --- | --- | --- | --- | --- |
| F01-H1 | Run a scan via CLI | happy | Run CLI command to scan simulated target | Returns colored logs and creates a local HTML/JSON report | manual | pass |
| F01-E1 | Run scan via CLI (offline / unreachable target) | edge | Trigger scan on a disconnected simulated host | Log records target offline error gracefully, does not crash | manual | pass |
| F02-H1 | Launch and monitor scan via Web UI | happy | Click "New Scan", input simulated target, choose test module, submit | Scan shows as "running" with active progress and logs stream | e2e | pass |
| F02-E1 | Web UI New Scan (Empty input) | edge | Press submit with empty target field | Show input field validation error, "Target field cannot be empty" | e2e | pass |
| F02-N1 | Web UI unauthorized results access | negative | Access `/scans/{id}` of a scan owned by another user | Returns 403 Forbidden error | e2e | pass |

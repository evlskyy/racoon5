# Recon map: OWASP Nettacker (CLI & Web UI / Python)

Scope: The core automated scanning engine, modular vulnerability/port check system, and reporting interface.
For: Security engineers and automated internal auditing.
Date: 2024-12-12

## Sources

| # | source | URL | notes |
| --- | --- | --- | --- |
| 1 | GitHub repository | https://github.com/OWASP/Nettacker.git | Complete source, documentation, modules list, and API endpoints |
| 2 | OWASP wiki / Docs | https://owasp.org/www-project-nettacker/ | Official project description, features, and architecture overview |

## Core loop

Configure target and scan modules -> Execute multi-threaded reconnaissance/vulnerability checks -> Stream real-time scan logs -> Generate structured security report (HTML/JSON/CSV).

## Screens / Interfaces

| ID | screen | route / how to reach | purpose | key components | states seen |
| --- | --- | --- | --- | --- | --- |
| S01 | CLI Terminal | `python nettacker.py ...` | Execute scans via command-line arguments | Argument parser, ANSI colored output logger, progress bar | idle, running, completed, error |
| S02 | Web UI Login / Dashboard | `/` or `/dashboard` | Overview of active and past scans, target status | Metric cards (total scans, targets, vulns), navigation sidebar | loading, filled, empty |
| S03 | New Scan Modal / Page | `/scans/new` | Configure and launch a new vulnerability/port scan | Target input field, module selector multiselect, threads slider, submit button | default, validation error, submitting |
| S04 | Scan Results View | `/scans/{id}` | Detailed findings and logs for a specific scan | Findings table, severity badges (High/Medium/Low/Info), raw logs terminal, export dropdown | loading, filled, empty |
| S05 | Module Manager | `/modules` | List and inspect available scanning modules | Module catalog table, category filter, description view | filled |

## Flows

```
F01 Run a vulnerability scan via CLI
    S01 CLI Terminal -> parse arguments -> execute selected modules on target -> output results to console / file
    happy path clicks: 1 (command execution)
    edge: invalid target format, missing privileges, network timeout

F02 Launch and monitor scan via Web UI
    S02 Dashboard -> S03 New Scan Modal -> configure target & modules -> submit -> S04 Scan Results View (live streaming logs & findings)
    happy path clicks: 4
    edge: API connection lost, target unreachable, empty scan results
```

## Components

| component | variants | states | used on |
| --- | --- | --- | --- |
| CLI Argument Parser | flags, positional args | valid, invalid, help | S01 |
| Metric Card | total, active, vulnerability breakdown | default, loading | S02 |
| Module Multiselect | category-grouped, search filter | checked, unchecked, open, closed | S03 |
| Severity Badge | High (Red), Medium (Orange), Low (Yellow), Info (Blue) | static | S04 |
| Findings Table | sortable, filterable | empty, populated | S04 |

## Inferred data model

```
Scan       id, target, status (queued | running | completed | failed), started_at, finished_at, options (json)
           evidence: S03 new scan form, CLI arguments
           confidence: high

Finding    id, scan_id, module_name, severity (high | medium | low | info), description, reference, timestamp
           evidence: S04 scan results view, reporting templates
           confidence: high

Module     name, category (vulnerability | port | osint | bruteforce), description, author, parameters
           evidence: S05 module manager, source code modules directory
           confidence: high
```

Relationships: `Scan 1-n Finding`, `Module 1-n Scan` (via configuration)

## Feature matrix

See `features.csv`. Must: 8, should: 5, could: 3, skip: 1.

## Out of scope (cannot or should not be cloned)

- Third-party commercial vulnerability intelligence databases or proprietary exploit payloads requiring licenses.

## Size

Screens / Interfaces 5, flows 2, entities 3. Hard parts: asynchronous multi-threaded socket/HTTP scanning engine, real-time WebSocket logging to Web UI, modular plugin loading architecture. Size: M.

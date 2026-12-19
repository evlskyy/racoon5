#!/usr/bin/env python3
"""Build a bug-bounty report (Markdown + HTML) from normalized findings."""
import argparse
import html
import json
import re
import sys
import time
from pathlib import Path

_ROOT = Path(__file__).resolve().parents[1]
DATA = _ROOT.parent / "racoon-data" / "nexus" / "reports"


def now():
    return time.strftime("%Y-%m-%dT%H:%M:%S%z")


def load_findings(path: str):
    data = json.loads(Path(path).read_text())
    if isinstance(data, list):
        return data
    if isinstance(data, dict) and isinstance(data.get("findings"), list):
        return data["findings"]
    # Accept a skyX job/report object with common finding collections.
    candidates = []
    for key in ("findings", "vulnerabilities", "issues", "results"):
        value = data.get(key)
        if isinstance(value, list):
            candidates = value
            break
    if candidates:
        return candidates
    # A raw skyX JSON report often has top-level finding categories.
    ignored = {
        "schema", "domain", "generated_at", "start_time", "scan_id", "target",
        "subdomains", "fingerprint", "nodes", "edges", "stats", "ptf", "sources",
    }
    priority = ("findings", "vulnerabilities", "issues", "results", "api_findings", "header_issues", "auth_findings")
    for key in priority:
        value = data.get(key)
        if isinstance(value, list) and value:
            return value
    found = []
    for key, value in data.items():
        if key in ignored or not isinstance(value, list):
            continue
        for item in value:
            if isinstance(item, dict):
                found.append({**item, "_category": key})
    if found:
        return found
    raise ValueError("no findings array found; expected {\"findings\": [...]} or a skyX report with findings")


def normalize(item, index):
    if isinstance(item, str):
        return {
            "title": f"Finding {index + 1}",
            "severity": "Info",
            "url": "-",
            "param": "-",
            "payload": "-",
            "detail": item,
            "evidence": "-",
            "impact": "-",
            "remediation": "-",
        }
    return {
        "title": str(item.get("title") or item.get("type") or item.get("category") or f"Finding {index + 1}"),
        "severity": str(item.get("severity") or item.get("confidence") or "Info"),
        "url": str(item.get("url") or item.get("affected") or "-"),
        "param": str(item.get("param") or item.get("parameter") or "-"),
        "payload": str(item.get("payload") or item.get("evidence_payload") or "-"),
        "detail": str(item.get("detail") or item.get("description") or item.get("message") or "-"),
        "evidence": str(item.get("evidence") or "-"),
        "impact": str(item.get("impact") or "-"),
        "remediation": str(item.get("remediation") or "-"),
    }


def inline_code(value: str) -> str:
    """Code span Markdown yang aman walau isinya mengandung backtick."""
    value = str(value)
    longest = max((len(run) for run in re.findall(r"`+", value)), default=0)
    fence = "`" * (longest + 1)
    pad = " " if value.startswith("`") or value.endswith("`") else ""
    return f"{fence}{pad}{value}{pad}{fence}"


def markdown(title, severity, affected, findings, author, program):
    esc = html.escape
    lines = [
        f"# {esc(str(title))}",
        "",
        f"- **Severity:** {esc(str(severity))}",
        f"- **Affected:** {esc(str(affected))}",
        f"- **Program:** {esc(str(program or '-'))}",
        f"- **Author:** {esc(str(author or '-'))}",
        f"- **Generated:** {now()}",
        "",
        "> Scope/Authorization: only test systems you are authorized to test. Keep evidence within the program's rules.",
        "",
        "## Summary",
        "",
        f"This report contains {len(findings)} finding(s). Review each item and remove anything outside scope before submission.",
        "",
        "## Findings",
        "",
    ]
    for index, item in enumerate(findings, 1):
        lines.extend([
            f"### {index}. {esc(str(item['title']))}",
            "",
            f"- **Severity:** {esc(str(item['severity']))}",
            f"- **URL:** {esc(str(item['url']))}",
            f"- **Parameter:** {esc(str(item['param']))}",
            f"- **Payload:** {inline_code(item['payload'])}",
            "",
            f"**Detail:** {esc(str(item['detail']))}",
            "",
            f"**Evidence:** {esc(str(item['evidence']))}",
            "",
            f"**Impact:** {esc(str(item['impact']))}",
            "",
            f"**Remediation:** {esc(str(item['remediation']))}",
            "",
        ])
    lines.extend([
        "## Reproduction",
        "",
        "1. Navigate to the affected URL.",
        "2. Submit the payload/parameter listed above.",
        "3. Capture the response/evidence shown in each finding.",
        "",
        "## Notes",
        "",
        "Redact cookies, authorization tokens, and personal data before submission.",
        "",
    ])
    return "\n".join(lines)


def html_page(title, severity, affected, findings, author, program):
    esc = html.escape
    cards = []
    for index, item in enumerate(findings, 1):
        cards.append(f"""
        <section class="finding">
          <h3>{index}. {esc(item['title'])}</h3>
          <p><strong>Severity:</strong> {esc(item['severity'])}<br>
          <strong>URL:</strong> {esc(item['url'])}<br>
          <strong>Parameter:</strong> {esc(item['param'])}</p>
          <p><strong>Payload:</strong> <code>{esc(item['payload'])}</code></p>
          <p><strong>Detail:</strong> {esc(item['detail'])}</p>
          <p><strong>Evidence:</strong> {esc(item['evidence'])}</p>
          <p><strong>Impact:</strong> {esc(item['impact'])}</p>
          <p><strong>Remediation:</strong> {esc(item['remediation'])}</p>
        </section>""")
    return f"""<!doctype html>
<html lang="id"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{esc(title)}</title>
<style>
body{{font-family:system-ui,Segoe UI,Arial,sans-serif;max-width:960px;margin:32px auto;padding:0 18px;line-height:1.55;color:#18202a;background:#f7f9fc}}
h1{{margin-bottom:4px}} .meta{{color:#526070;margin:0 0 20px}} .finding{{background:#fff;border:1px solid #d8e0ea;border-radius:12px;padding:16px 18px;margin:16px 0}}
code{{background:#eef2f7;padding:2px 5px;border-radius:4px}} @media print{{body{{margin:0}} .finding{{break-inside:avoid}}}}
</style></head><body>
<h1>{esc(title)}</h1>
<p class="meta"><strong>Severity:</strong> {esc(severity)} · <strong>Affected:</strong> {esc(affected)} · <strong>Program:</strong> {esc(program or '-')} · <strong>Author:</strong> {esc(author or '-')}<br>
<span class="meta">Generated {now()}</span></p>
<p class="meta"><small>Scope/Authorization: only test systems you are authorized to test. Redact secrets and personal data before submission.</small></p>
{''.join(cards)}
</body></html>"""


def main():
    parser = argparse.ArgumentParser(description="Build a bug-bounty report")
    parser.add_argument("--input", required=True, help="JSON with findings or a skyX job/report")
    parser.add_argument("--title", default="SkyX/PTF finding report")
    parser.add_argument("--severity", default="High")
    parser.add_argument("--affected", default="-")
    parser.add_argument("--author", default="")
    parser.add_argument("--program", default="")
    parser.add_argument("--out-dir", default=str(DATA))
    parser.add_argument("--format", default="md,html")
    args = parser.parse_args()

    try:
        raw = load_findings(args.input)
        findings = [normalize(item, i) for i, item in enumerate(raw)]
    except Exception as exc:
        print(json.dumps({"ok": False, "error": str(exc)}))
        return 2

    out_dir = Path(args.out_dir)
    out_dir.mkdir(parents=True, exist_ok=True)
    stamp = time.strftime("%Y%m%d-%H%M%S")
    safe_title = "".join(c if c.isalnum() or c in "-_" else "-" for c in args.title[:60]).strip("-") or "report"
    outputs = []
    formats = [f.strip().lower() for f in args.format.split(",") if f.strip()]
    if "md" in formats or not formats:
        path = out_dir / f"{safe_title}-{stamp}.md"
        path.write_text(markdown(args.title, args.severity, args.affected, findings, args.author, args.program))
        outputs.append(str(path))
    if "html" in formats or not formats:
        path = out_dir / f"{safe_title}-{stamp}.html"
        path.write_text(html_page(args.title, args.severity, args.affected, findings, args.author, args.program))
        outputs.append(str(path))
    print(json.dumps({"ok": True, "count": len(findings), "outputs": outputs}, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main())
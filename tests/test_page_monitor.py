#!/usr/bin/env python3
"""Tests for ops/page_monitor.py.

Run: python3 tests/test_page_monitor.py

Covers normalization of per-request Cloudflare noise, similarity, change
detection, SQLite history/pruning, and the alert path with stubbed fetches.
No external network and no writes to the real data directory.
"""

import io
import json
import tempfile
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "ops"))

import page_monitor as pm  # noqa: E402


def test_normalize_removes_cloudflare_noise():
    html = """
    <html><body>
      <p>Hello</p>
      <a href="/cdn-cgi/l/email-protection#adc5ccc1c1c2dec6d4eddeddccde9c83c0d483c4c9">Bantuan</a>
      <script>window.__CF$cv$params={r:'a6f482d659f2fd96',t:'MTc5ODE2Njc0MQ=='};</script>
      <script src="/cdn-cgi/challenge-platform/scripts/jsd/main.js?ray=a6f482d659f2fd96"></script>
      <script type="module" src="https://static.cloudflareinsights.com/beacon.min.js/vce701823e78c4301a35b7e07294d87301792088814092" integrity="sha512-abc" data-cf-beacon="{}"></script>
    </body></html>
    """
    norm = pm.normalize(html)
    assert "/cdn-cgi/l/email-protection#EMAIL" in norm
    assert "ray=RAY" in norm
    assert "{r:'RAY',t:'TS'}" in norm
    assert "static.cloudflareinsights.com" not in norm


def test_normalize_is_stable_for_noise_only_changes():
    decode = '<script src="/cdn-cgi/scripts/5c5dd728/cloudflare-static/email-decode.min.js"></script>'
    base = "<html><body><p>Same</p>" + decode + "</body></html>"
    noisy = base.replace(
        "Same",
        "Same"
        '<script type="module" '
        'src="https://static.cloudflareinsights.com/beacon.min.js?ray=abcdef123456"></script>',
    ).replace("5c5dd728", "ffffffff")
    assert pm.normalize(base) == pm.normalize(noisy)


def test_similarity_and_change_detection():
    old = "line1\nline2\nline3\n"
    new = "line1\nline2 changed\nline3\n"
    assert pm.similarity(old, new) < 1.0
    assert pm.similarity(old, old) == 1.0
    diff = pm.diff_summary(old, new)
    assert diff["mode"] == "line"
    assert diff["added"] >= 1 and diff["removed"] >= 1


def test_diff_summary_minified():
    old = "<html><body>abcdef</body></html>"
    new = "<html><body>abcXYef</body></html>"
    diff = pm.diff_summary(old, new)
    assert diff["mode"] == "char"
    assert diff["added"] >= 1 and diff["removed"] >= 1


def test_is_challenge():
    assert pm.is_challenge(403, "<html>Just a moment...</html>")
    assert pm.is_challenge(503, "cf-challenge")
    assert not pm.is_challenge(200, "<html><body>ok</body></html>")


def test_store_history_prune_and_similarity_flow():
    tmp = Path(tempfile.mkdtemp(prefix="pm-test-"))
    store = pm.Store(tmp / "db.sqlite3")
    cfg = {
        "similarity_threshold": 0.995,
        "history_per_target": 3,
        "alert_min_interval_seconds": 0,
    }
    url = "https://example.test/page"

    original_fetch = pm.fetch
    state = {"n": 0}

    def fake_fetch(u, c):
        state["n"] += 1
        if state["n"] == 1:
            norm = "line1\nline2\nline3\n"
        else:
            norm = "line1\nline2 changed\nline3\n"
        return pm.FetchResult(
            url=u, status=200, final_url=u, title="Same", raw_bytes=len(norm),
            norm=norm, error=None, challenge=False, elapsed_ms=1,
        )

    pm.fetch = fake_fetch
    try:
        r1 = pm.check_target(url, cfg, store, init=True)
        assert r1["channel"] == "baseline"
        assert r1["similarity"] is None

        r2 = pm.check_target(url, cfg, store)
        assert r2["changed"] is True  # second fetch is the "changed" body in this stub
        assert r2["similarity"] < 1.0

        # back to original body -> should be a change from the changed one
        state["n"] += 1
        pm.fetch = lambda u, c: pm.FetchResult(
            url=u, status=200, final_url=u, title="Same", raw_bytes=14,
            norm="line1\nline2\nline3\n", error=None, challenge=False, elapsed_ms=1,
        )
        r3 = pm.check_target(url, cfg, store)
        assert r3["changed"] is True
        assert r3["similarity"] < 1.0

        # repeated original body: stable, similarity 1.0, no change
        r4 = pm.check_target(url, cfg, store)
        assert r4["changed"] is False
        assert r4["similarity"] == 1.0
    finally:
        pm.fetch = original_fetch

    # history retains only the last N
    assert len(store.history(url, 100)) <= 3
    store.close()


def test_alert_rate_limit():
    tmp = Path(tempfile.mkdtemp(prefix="pm-alert-"))
    store = pm.Store(tmp / "db.sqlite3")
    cfg = {"alert_min_interval_seconds": 3600}
    row = {
        "url": "https://example.test/x",
        "ts": pm.now_iso(),
        "status": 200,
        "final_url": "https://example.test/x",
        "title": "t",
        "diff": {"added": 1, "removed": 0, "added_samples": ["a"], "removed_samples": []},
    }
    log_path = tmp / "alerts.log"
    first = pm.notify(pm.build_alert(row, 0.9, row["diff"]), store, row["url"], cfg, log_path)
    second = pm.notify(pm.build_alert(row, 0.9, row["diff"]), store, row["url"], cfg, log_path)
    assert first == "log"
    assert second == "rate-limited"
    assert "PERUBAHAN" in log_path.read_text()
    store.close()


def test_alert_budget_per_run():
    tmp = Path(tempfile.mkdtemp(prefix="pm-budget-"))
    store = pm.Store(tmp / "db.sqlite3")
    cfg = {
        "targets": ["https://example.test/a", "https://example.test/b"],
        "similarity_threshold": 0.995,
        "history_per_target": 10,
        "alert_min_interval_seconds": 0,
        "max_alerts_per_run": 1,
    }
    original_fetch = pm.fetch

    def fake_fetch(u, c):
        norm = "line1\nline2 changed\nline3\n"
        return pm.FetchResult(
            url=u, status=200, final_url=u, title="Same", raw_bytes=len(norm),
            norm=norm, error=None, challenge=False, elapsed_ms=1,
        )

    pm.fetch = fake_fetch
    try:
        # seed baselines for both targets with the stable body
        pm.fetch = lambda u, c: pm.FetchResult(
            url=u, status=200, final_url=u, title="Same", raw_bytes=14,
            norm="line1\nline2\nline3\n", error=None, challenge=False, elapsed_ms=1,
        )
        pm.check_target("https://example.test/a", cfg, store, init=True)
        pm.check_target("https://example.test/b", cfg, store, init=True)

        pm.fetch = fake_fetch
        payload = pm.run_cycle(cfg, store, init=False)
        channels = [r.get("channel") for r in payload["results"]]
        # one alert allowed, the other suppressed by the per-run budget
        assert channels.count("log") == 1, channels
        assert "suppressed" in channels, channels
        assert payload["alerts"] == 1, payload["alerts"]
    finally:
        pm.fetch = original_fetch
        store.close()


def test_stats_and_list(tmp=None):
    import json

    tmp = Path(tempfile.mkdtemp(prefix="pm-stats-"))
    store = pm.Store(tmp / "db.sqlite3")
    cfg = {"targets": ["https://example.test/a"], "history_per_target": 5}
    pm.check_target("https://example.test/a", cfg, store, init=True)
    stats = store.stats()
    assert stats["targets"] == 1
    assert stats["snapshots"] == 1
    assert json.loads(json.dumps(stats))["bytes"] >= 0
    store.close()


class _FakeResponse:
    def __init__(self, payload: dict):
        self._payload = payload

    def read(self) -> bytes:
        return json.dumps(self._payload).encode()

    def __enter__(self):
        return self

    def __exit__(self, *exc):
        return False


def _fake_whatsapp_creds(**overrides):
    creds = {
        "access_token": "SECRET",
        "phone_number_id": "123456",
        "to": "6281234567890",
        "api_version": "21.0",
        "template": None,
    }
    creds.update(overrides)
    return creds


def test_normalize_wa_number():
    assert pm.normalize_wa_number("081234567890") == "6281234567890"
    assert pm.normalize_wa_number("+6281234567890") == "6281234567890"
    assert pm.normalize_wa_number("6281234567890") == "6281234567890"
    assert pm.normalize_wa_number("0812-3456-7890") == "6281234567890"
    assert pm.normalize_wa_number("") == ""
    assert pm.normalize_wa_number("123") == ""


def test_whatsapp_text_payload():
    captured: dict = {}
    real_urlopen = pm.urllib.request.urlopen
    real_creds = pm.read_whatsapp

    def fake_urlopen(request, timeout=None):
        captured["url"] = request.full_url
        captured["body"] = json.loads(request.data.decode("utf-8"))
        captured["headers"] = {k.lower(): v for k, v in request.headers.items()}
        return _FakeResponse({"messages": [{"id": "wamid.TEST"}]})

    pm.urllib.request.urlopen = fake_urlopen
    pm.read_whatsapp = lambda: _fake_whatsapp_creds()
    try:
        ok, channel = pm.whatsapp_send("hello *world*")
    finally:
        pm.urllib.request.urlopen = real_urlopen
        pm.read_whatsapp = real_creds
    assert ok and channel == "whatsapp"
    assert captured["url"] == "https://graph.facebook.com/21.0/123456/messages"
    assert captured["body"]["to"] == "6281234567890"
    assert captured["body"]["type"] == "text"
    assert captured["body"]["text"]["body"] == "hello *world*"
    assert captured["headers"]["authorization"] == "Bearer SECRET"


def test_whatsapp_template_payload():
    captured: dict = {}
    real_urlopen = pm.urllib.request.urlopen
    real_creds = pm.read_whatsapp

    def fake_urlopen(request, timeout=None):
        captured["body"] = json.loads(request.data.decode("utf-8"))
        return _FakeResponse({"messages": [{"id": "wamid.TEST"}]})

    pm.urllib.request.urlopen = fake_urlopen
    pm.read_whatsapp = lambda: _fake_whatsapp_creds(
        template={"name": "racoon_alert", "language": "en"}
    )
    try:
        ok, channel = pm.whatsapp_send("template body")
    finally:
        pm.urllib.request.urlopen = real_urlopen
        pm.read_whatsapp = real_creds
    assert ok and channel == "whatsapp"
    assert captured["body"]["type"] == "template"
    assert captured["body"]["template"]["name"] == "racoon_alert"
    assert captured["body"]["template"]["components"][0]["parameters"][0]["text"] == "template body"


def test_whatsapp_error_is_captured():
    real_urlopen = pm.urllib.request.urlopen
    real_creds = pm.read_whatsapp

    def fake_urlopen(request, timeout=None):
        raise pm.urllib.error.HTTPError(
            request.full_url,
            401,
            "Unauthorized",
            None,
            io.BytesIO(json.dumps({"error": {"message": "invalid token"}}).encode()),
        )

    pm.urllib.request.urlopen = fake_urlopen
    pm.read_whatsapp = lambda: _fake_whatsapp_creds()
    try:
        ok, code = pm.whatsapp_send("hello")
    finally:
        pm.urllib.request.urlopen = real_urlopen
        pm.read_whatsapp = real_creds
    assert not ok
    assert "invalid token" in code


def test_notify_prefers_whatsapp_after_telegram_failure():
    tmp = Path(tempfile.mkdtemp(prefix="pm-wa-"))
    store = pm.Store(tmp / "db.sqlite3")
    cfg = {"alert_channels": ["telegram", "whatsapp", "log"], "alert_min_interval_seconds": 0}
    row = {
        "url": "https://example.test/wa",
        "ts": pm.now_iso(),
        "status": 200,
        "final_url": "https://example.test/wa",
        "title": "t",
        "diff": {"added": 1, "removed": 0, "added_samples": ["a"], "removed_samples": []},
    }
    real_telegram = pm.telegram_send
    real_whatsapp = pm.whatsapp_send
    pm.telegram_send = lambda text: (False, "no-telegram-credentials")
    pm.whatsapp_send = lambda text: (True, "whatsapp")
    try:
        channel = pm.notify(
            pm.build_alert(row, 0.9, row["diff"]), store, row["url"], cfg, tmp / "alerts.log"
        )
    finally:
        pm.telegram_send = real_telegram
        pm.whatsapp_send = real_whatsapp
        store.close()
    assert channel == "whatsapp"


def test_test_alert_uses_temp_log_not_live_log():
    tmp = Path(tempfile.mkdtemp(prefix="pm-testalert-"))
    store = pm.Store(tmp / "db.sqlite3")
    live = pm.DATA_DIR / "page_monitor_alerts.log"
    before = live.read_text(encoding="utf-8") if live.exists() else ""
    real_telegram = pm.telegram_send
    real_creds = pm.read_whatsapp
    pm.telegram_send = lambda text: (False, "no-telegram-credentials")
    pm.read_whatsapp = lambda: None
    try:
        rc = pm.cmd_test_alert(None, {"alert_channels": ["telegram", "whatsapp", "log"]}, store)
    finally:
        pm.telegram_send = real_telegram
        pm.read_whatsapp = real_creds
        store.close()
    after = live.read_text(encoding="utf-8") if live.exists() else ""
    assert rc == 0
    assert before == after
    assert "tes alert" not in after


def test_cli_clear_remove_target_commits():
    import argparse

    with tempfile.TemporaryDirectory() as tmp:
        db = Path(tmp) / "page_monitor.sqlite3"
        cfg_path = Path(tmp) / "cfg.json"
        cfg = {"targets": ["https://a.example", "https://b.example"], "history_per_target": 100}
        cfg_path.write_text(json.dumps(cfg), encoding="utf-8")
        store = pm.Store(db)
        store.ensure_targets(["https://a.example", "https://b.example"])
        store.insert(
            {"url": "https://a.example", "ts": pm.now_iso(), "status": 200,
             "final_url": "https://a.example", "title": "", "raw_bytes": 4,
             "norm_bytes": 4, "norm_sha256": "x", "changed": 0,
             "challenge": 0, "error": "", "similarity": 1.0, "diff": {}},
            "same",
        )
        store.conn.execute("INSERT INTO alert_state(url, last_alert_ts) VALUES('https://a.example', 0)")
        store.conn.commit()
        args = argparse.Namespace(url="https://a.example", all=False, remove_target=True, config=str(cfg_path))
        pm.cmd_clear(args, cfg, store)
        store.close()
        check = pm.Store(db)
        assert check.stats()["targets"] == 1, "targets table not committed"
        remaining = [r[0] for r in check.conn.execute("SELECT url FROM targets")]
        assert remaining == ["https://b.example"], remaining
        assert json.loads(cfg_path.read_text(encoding="utf-8"))["targets"] == ["https://b.example"]
        assert check.conn.execute("SELECT COUNT(*) c FROM alert_state").fetchone()["c"] == 0
        check.close()


def test_run_cycle_orphan_cleanup_respects_config():
    real_check = pm.check_target
    pm.check_target = lambda *a, **k: {"url": a[0], "status": 200, "changed": False, "alert": False, "channel": "none"}
    try:
        with tempfile.TemporaryDirectory() as tmp:
            db = Path(tmp) / "page_monitor.sqlite3"
            store = pm.Store(db)
            store.ensure_targets(["https://keep.example", "https://gone.example"])
            for url in ("https://keep.example", "https://gone.example"):
                store.insert(
                    {"url": url, "ts": pm.now_iso(), "status": 200,
                     "final_url": url, "title": "", "raw_bytes": 1,
                     "norm_bytes": 1, "norm_sha256": "x", "changed": 0,
                     "challenge": 0, "error": "", "similarity": 1.0, "diff": {}},
                    "same",
                )
            store.close()

            # Non-empty config: orphan target rows/snapshots are cleaned.
            cfg_nonempty = {"targets": ["https://keep.example"], "history_per_target": 100}
            pm.run_cycle(cfg_nonempty, pm.Store(db), init=False)
            check = pm.Store(db)
            urls = [r[0] for r in check.conn.execute("SELECT url FROM snapshots ORDER BY url")]
            assert urls == ["https://keep.example"], urls
            check.close()

            # Empty config must not wipe history.
            db2 = Path(tmp) / "page_monitor2.sqlite3"
            store2 = pm.Store(db2)
            store2.ensure_targets(["https://keep.example"])
            store2.insert(
                {"url": "https://keep.example", "ts": pm.now_iso(), "status": 200,
                 "final_url": "https://keep.example", "title": "", "raw_bytes": 1,
                 "norm_bytes": 1, "norm_sha256": "x", "changed": 0,
                 "challenge": 0, "error": "", "similarity": 1.0, "diff": {}},
                "same",
            )
            store2.close()
            cfg_empty = {"targets": [], "history_per_target": 100}
            pm.run_cycle(cfg_empty, pm.Store(db2), init=False)
            check2 = pm.Store(db2)
            assert check2.conn.execute("SELECT COUNT(*) c FROM snapshots").fetchone()["c"] == 1
            check2.close()
    finally:
        pm.check_target = real_check


def main() -> int:
    failures = 0
    tests = [
        (name, obj)
        for name, obj in sorted(globals().items())
        if name.startswith("test_") and callable(obj)
    ]
    for name, fn in tests:
        try:
            fn()
        except Exception as exc:
            failures += 1
            print(f"FAIL {name}: {type(exc).__name__}: {exc}")
        else:
            print(f"ok   {name}")
    print(f"\n{len(tests) - failures}/{len(tests)} passed")
    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main())
#!/usr/bin/env python3
"""racoon_skyProxy launcher: dedicated reverse proxy for the racoon blind
collector lane (snippet delivery + beacon intake on :18081).

It reuses skyproxy_lab's serve-local implementation (routing, middleware,
flows) and only supplies this instance's defaults. The racoonwan-waf
inspection plugin is deliberately NOT loaded here
(``plugins.enabled: false`` in skyProxy_racoon.json): callback traffic
belonging to victims/targets must never be inspected or blocked. That flag
disables only the plugin engine — the proxy itself keeps routing
``/p.php`` and ``/beacon.php`` to the racoon origin.
"""
import argparse
import logging
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from skyproxy_lab import cmd_serve_local  # noqa: E402


def main(argv=None):
    parser = argparse.ArgumentParser(prog="racoon_skyProxy")
    parser.add_argument("command", nargs="?", default="serve-local")
    parser.add_argument(
        "--config",
        default=str(Path(__file__).resolve().parent / "skyProxy_racoon.json"),
    )
    parser.add_argument("--host", default=None)
    parser.add_argument("--port", type=int, default=None)
    parser.add_argument("--use-login", action="store_true")
    parser.add_argument("--user", dest="username", default="")
    parser.add_argument("--password", default="")
    parser.add_argument("--cache", action="store_true")
    parser.add_argument("--no-cache", action="store_true")
    parser.add_argument("--log-level", default="WARNING")
    cfg = parser.parse_args(argv)
    if cfg.command != "serve-local":
        parser.error("only the serve-local command is supported")
    logging.basicConfig(
        level=getattr(logging, str(cfg.log_level).upper(), logging.WARNING),
        format="%(asctime)s %(levelname)s %(name)s: %(message)s",
    )
    cmd_serve_local(cfg)
    return 0


if __name__ == "__main__":
    sys.exit(main())

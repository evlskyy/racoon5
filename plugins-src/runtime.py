#!/usr/bin/env python3
"""Plugin runtime for the racoon⁵ clone.

The runtime keeps plugins outside the PHP docroot.  A plugin is a directory with
a ``plugin.manifest.json`` and a Python entry point.  The manifest declares the
hooks the plugin wants; the host calls those hooks at explicit points in its own
code.  A broken plugin is logged and skipped, never allowed to crash the proxy.

This module is intentionally dependency-free (stdlib only) so it can run in the
same Python process as skyProxy/skyproxy_lab and from the CLI.
"""
from __future__ import annotations

import argparse
import importlib.util
import inspect
import json
import logging
import os
import re
import sys
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Callable, Iterable, Mapping, Sequence

DEFAULT_PLUGIN_DIR = Path(
    os.environ.get("RACOON_PLUGIN_DIR") or Path(__file__).resolve().parent
)
API_VERSION = "1.0"
SCHEMA_VERSION = "1.0"
HOSTS = frozenset(("skyx", "skyproxy", "nexus", "payloads"))
PERMISSIONS = frozenset((
    "network",
    "filesystem:read",
    "filesystem:write",
    "database",
    "subprocess",
    "raw_socket",
))
PLUGIN_ID_RE = re.compile(r"\A[a-z0-9][a-z0-9._-]{2,127}\Z")
VERSION_RE = re.compile(r"\A\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?\Z")
HOOK_RE = re.compile(r"\A[a-z][a-z0-9_.:-]{2,127}\Z")
METHOD_RE = re.compile(r"\A[a-zA-Z_][a-zA-Z0-9_]{0,127}\Z")
MANIFEST_NAME = "plugin.manifest.json"
LOG_DIR_NAME = "logs"
DATA_DIR_NAME = "data"


class PluginError(Exception):
    """Base class for plugin runtime errors."""


class ManifestError(PluginError):
    """A plugin manifest is missing a field or has an invalid value."""


@dataclass
class PluginContext:
    plugin_id: str
    name: str
    version: str
    host: str
    config: dict[str, Any]
    data_dir: Path
    logger: logging.Logger
    permissions: list[str]
    api_version: str = API_VERSION
    host_version: str = "racoon/phase1"


class PluginBase:
    """Base class for racoon plugins.

    Hook methods receive the hook payload and may return a replacement payload.
    Returning ``None`` keeps the original payload.  Hook method names are
    declared in the manifest, so a plugin does not need to override a fixed set
    of base-class methods.
    """

    def __init__(self, context: PluginContext):
        self.context = context
        self.logger = context.logger

    def init(self) -> None:
        """Called once after the plugin is loaded."""

    def shutdown(self) -> None:
        """Called when the host shuts down or the plugin is reloaded."""

    def health_check(self) -> dict[str, Any]:
        return {"status": "ok", "plugin_id": self.context.plugin_id}

    def get_metadata(self) -> dict[str, Any]:
        return {
            "id": self.context.plugin_id,
            "version": self.context.version,
            "status": "active",
        }


@dataclass
class Plugin:
    manifest: dict[str, Any]
    directory: Path
    enabled: bool = False
    instance: Any = None
    module: Any = None
    logger: logging.Logger | None = None
    config: dict[str, Any] = field(default_factory=dict)
    load_error: str | None = None

    @property
    def id(self) -> str:
        return str(self.manifest.get("id", ""))

    @property
    def host(self) -> str:
        return str(self.manifest.get("host", ""))

    @property
    def hooks(self) -> dict[str, str]:
        hooks = self.manifest.get("hooks")
        return hooks if isinstance(hooks, dict) else {}

    @property
    def data_dir(self) -> Path:
        return self.directory / DATA_DIR_NAME / self.id


def _atomic_write_json(path: Path, data: Mapping[str, Any]) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_name(f"{path.name}.tmp.{os.getpid()}")
    tmp.write_text(
        json.dumps(data, indent=2, ensure_ascii=False) + "\n",
        encoding="utf-8",
    )
    tmp.replace(path)


def _read_json(path: Path) -> Any:
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except FileNotFoundError:
        return None
    except (OSError, json.JSONDecodeError) as exc:
        raise PluginError(f"cannot read {path}: {exc}") from exc


def _safe_plugin_path(plugin_dir: Path, entry_point: str) -> Path:
    if not entry_point or os.path.isabs(entry_point) or ".." in Path(entry_point).parts:
        raise ManifestError("entry_point must be a relative path without '..'")
    if not entry_point.endswith(".py"):
        raise ManifestError("entry_point must be a .py file for this runtime")
    path = (plugin_dir / entry_point).resolve()
    try:
        path.relative_to(plugin_dir.resolve())
    except ValueError as exc:
        raise ManifestError("entry_point escapes the plugin directory") from exc
    if not path.is_file():
        raise ManifestError(f"entry_point not found: {entry_point}")
    return path


def validate_manifest(manifest: Mapping[str, Any], plugin_dir: Path | None = None) -> list[str]:
    """Return a list of manifest problems.  Empty means valid."""
    errors: list[str] = []
    if not isinstance(manifest, dict):
        return ["manifest root must be a JSON object"]

    schema_version = manifest.get("schema_version", SCHEMA_VERSION)
    if schema_version != SCHEMA_VERSION:
        errors.append(f"schema_version must be {SCHEMA_VERSION}")

    plugin_id = manifest.get("id")
    if not isinstance(plugin_id, str) or not PLUGIN_ID_RE.match(plugin_id):
        errors.append("id must match " + PLUGIN_ID_RE.pattern)

    for key in ("name", "version", "host"):
        if not manifest.get(key):
            errors.append(f"{key} is required")

    version = manifest.get("version")
    if isinstance(version, str) and not VERSION_RE.match(version):
        errors.append("version must be semver (e.g. 1.0.0)")

    host = manifest.get("host")
    if host not in HOSTS:
        errors.append("host must be one of: " + ", ".join(sorted(HOSTS)))

    entry_point = manifest.get("entry_point")
    if not isinstance(entry_point, str) or not entry_point:
        errors.append("entry_point is required")
    elif plugin_dir is not None:
        try:
            _safe_plugin_path(plugin_dir, entry_point)
        except ManifestError as exc:
            errors.append(str(exc))

    hooks = manifest.get("hooks")
    if not isinstance(hooks, dict) or not hooks:
        errors.append("hooks must be a non-empty object mapping hook -> method")
    else:
        if len(hooks) > 100:
            errors.append("hooks contains too many entries (max 100)")
        for hook, method in hooks.items():
            if not isinstance(hook, str) or not HOOK_RE.match(hook):
                errors.append(f"invalid hook name: {hook!r}")
            if not isinstance(method, str) or not METHOD_RE.match(method):
                errors.append(f"invalid method for hook {hook!r}: {method!r}")

    permissions = manifest.get("permissions", [])
    if not isinstance(permissions, list) or not all(isinstance(p, str) for p in permissions):
        errors.append("permissions must be an array of strings")
    else:
        unknown = sorted(set(permissions) - PERMISSIONS)
        if unknown:
            errors.append("unknown permissions: " + ", ".join(unknown))

    settings = manifest.get("settings")
    config = manifest.get("config")
    if settings is not None and not isinstance(settings, dict):
        errors.append("settings must be an object")
    if config is not None and not isinstance(config, dict):
        errors.append("config must be an object (JSON schema or default settings)")
    if settings is None and isinstance(config, dict) and "type" not in config:
        # Backwards-compatible: a plain object under "config" is treated as
        # default settings.  A schema has "type"/"properties".
        pass

    api_version = manifest.get("api_version", API_VERSION)
    if api_version != API_VERSION:
        errors.append(f"api_version must be {API_VERSION}")

    return errors


def _load_settings(plugin_dir: Path, manifest: Mapping[str, Any]) -> dict[str, Any]:
    """Load actual plugin settings from config.json or manifest.settings."""
    settings_path = plugin_dir / "config.json"
    if settings_path.is_file():
        raw = _read_json(settings_path)
        if not isinstance(raw, dict):
            raise PluginError(f"{settings_path} must contain a JSON object")
        return raw
    settings = manifest.get("settings")
    if isinstance(settings, dict):
        return dict(settings)
    config = manifest.get("config")
    if isinstance(config, dict) and "type" not in config:
        return dict(config)
    return {}


def _make_logger(plugin: Plugin, log_dir: Path) -> logging.Logger:
    log_dir.mkdir(parents=True, exist_ok=True)
    logger = logging.getLogger(f"racoon.plugin.{plugin.id}")
    logger.setLevel(logging.INFO)
    logger.propagate = False
    for handler in list(logger.handlers):
        logger.removeHandler(handler)
        try:
            handler.close()
        except Exception:
            pass
    handler = logging.FileHandler(log_dir / f"{plugin.id}.log", encoding="utf-8")
    handler.setFormatter(
        logging.Formatter("%(asctime)s %(levelname)s %(name)s: %(message)s")
    )
    logger.addHandler(handler)
    return logger


def _find_plugin_class(module: Any) -> type:
    classes: list[type] = []
    for _, obj in inspect.getmembers(module, inspect.isclass):
        if obj.__module__ != module.__name__:
            continue
        if issubclass(obj, PluginBase):
            classes.insert(0, obj)
        elif hasattr(obj, "init") and hasattr(obj, "__init__"):
            classes.append(obj)
    if not classes:
        raise PluginError("no PluginBase subclass or init() class found in entry point")
    return classes[0]


def plugin_host_from_config(config: Mapping[str, Any], default_dir: str | Path | None = None) -> "PluginHost | None":
    """Build a PluginHost from a ``plugins`` config block (shared by hosts)."""
    cfg = config.get("plugins") if isinstance(config, Mapping) else None
    if cfg is None:
        return None
    if isinstance(cfg, bool):
        enabled, options = cfg, {}
    elif isinstance(cfg, dict):
        enabled = bool(cfg.get("enabled", False))
        options = cfg
    else:
        return None
    if not enabled:
        return None
    directory = (
        options.get("dir")
        or os.environ.get("RACOON_PLUGIN_DIR")
        or str(default_dir or DEFAULT_PLUGIN_DIR)
    )
    try:
        return PluginHost(directory, load=True)
    except Exception as exc:  # noqa: BLE001 - a plugin failure must not crash the host
        logging.getLogger("racoon.plugins").warning("plugin load failed: %s", exc)
        return None


class PluginHost:
    """Discover, load and fire plugins.

    Discovery does not import plugin code.  ``reload()`` imports enabled plugins
    that have no manifest errors.  Hooks are fail-safe: an exception is logged
    and the original payload is kept.
    """

    def __init__(
        self,
        plugin_dir: str | Path | None = None,
        state_path: str | Path | None = None,
        load: bool = True,
    ):
        self.plugin_dir = Path(plugin_dir or DEFAULT_PLUGIN_DIR)
        self.state_path = Path(state_path or (self.plugin_dir / "registry.json"))
        self.plugins: dict[str, Plugin] = {}
        self.state = self._read_state()
        self.discover()
        if load:
            self._load_enabled()

    # ------------------------------------------------------------------ state
    def _read_state(self) -> dict[str, Any]:
        raw = _read_json(self.state_path)
        if raw is None:
            return {"version": 1, "enabled": [], "plugins": {}}
        if not isinstance(raw, dict):
            raise PluginError(f"{self.state_path} must contain a JSON object")
        enabled = raw.get("enabled", [])
        if not isinstance(enabled, list):
            raise PluginError(f"{self.state_path}: enabled must be an array")
        return {
            "version": 1,
            "enabled": sorted({str(x) for x in enabled}),
            "plugins": raw.get("plugins") if isinstance(raw.get("plugins"), dict) else {},
        }

    def _write_state(self) -> None:
        _atomic_write_json(self.state_path, self.state)

    def _set_enabled(self, plugin_id: str, enabled: bool) -> None:
        ids = set(self.state.get("enabled", []))
        if enabled:
            ids.add(plugin_id)
        else:
            ids.discard(plugin_id)
        self.state["enabled"] = sorted(ids)
        records = self.state.setdefault("plugins", {})
        if not isinstance(records, dict):
            records = {}
            self.state["plugins"] = records
        record = dict(records.get(plugin_id) or {})
        record["enabled"] = enabled
        record["updated_at"] = _now()
        records[plugin_id] = record
        self._write_state()

    # ---------------------------------------------------------------- discovery
    def discover(self) -> list[Plugin]:
        self.plugins = {}
        if not self.plugin_dir.is_dir():
            return []

        candidates: list[tuple[Path, str]] = []
        for child in sorted(self.plugin_dir.iterdir()):
            if not child.is_dir():
                continue
            direct = child / MANIFEST_NAME
            if direct.is_file():
                candidates.append((child, child.name))
                continue
            for host_dir in sorted(child.iterdir()):
                if not host_dir.is_dir():
                    continue
                manifest = host_dir / MANIFEST_NAME
                if manifest.is_file():
                    candidates.append((host_dir, host_dir.name))

        seen: set[str] = set()
        for directory, _ in candidates:
            manifest_path = directory / MANIFEST_NAME
            try:
                raw = _read_json(manifest_path)
                manifest = raw if isinstance(raw, dict) else {}
            except PluginError as exc:
                plugin = Plugin({"id": directory.name, "name": directory.name}, directory)
                plugin.load_error = str(exc)
                self.plugins[plugin.id] = plugin
                continue

            errors = validate_manifest(manifest, directory)
            plugin = Plugin(manifest, directory, enabled=manifest.get("id") in self.state["enabled"])
            if errors:
                plugin.load_error = "; ".join(errors)
            elif plugin.id in seen:
                plugin.load_error = f"duplicate plugin id: {plugin.id}"
            else:
                seen.add(plugin.id)
            self.plugins[plugin.id] = plugin

        return [self.plugins[key] for key in sorted(self.plugins)]

    def reload(self) -> None:
        self.discover()
        self._load_enabled()

    def _load_enabled(self) -> None:
        for plugin in self.plugins.values():
            if not plugin.enabled or plugin.load_error is not None:
                continue
            try:
                self._load_plugin(plugin)
            except Exception as exc:  # noqa: BLE001 - one bad plugin must not stop others
                plugin.load_error = f"{type(exc).__name__}: {exc}"

    def _load_plugin(self, plugin: Plugin) -> None:
        plugin.config = _load_settings(plugin.directory, plugin.manifest)
        plugin.data_dir.mkdir(parents=True, exist_ok=True)
        plugin.logger = _make_logger(plugin, self.plugin_dir / LOG_DIR_NAME)
        entry = _safe_plugin_path(plugin.directory, str(plugin.manifest["entry_point"]))
        spec = importlib.util.spec_from_file_location(
            f"racoon_plugin_{re.sub(r'[^A-Za-z0-9_]', '_', plugin.id)}",
            entry,
        )
        if spec is None or spec.loader is None:
            raise PluginError("cannot create import spec for entry point")
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        plugin.module = module
        plugin_class = _find_plugin_class(module)
        context = PluginContext(
            plugin_id=plugin.id,
            name=str(plugin.manifest.get("name", plugin.id)),
            version=str(plugin.manifest.get("version", "0.0.0")),
            host=plugin.host,
            config=dict(plugin.config),
            data_dir=plugin.data_dir,
            logger=plugin.logger,
            permissions=list(plugin.manifest.get("permissions", [])),
        )
        instance = plugin_class(context)
        init = getattr(instance, "init", None)
        if callable(init):
            result = init()
            if inspect.isawaitable(result):
                raise PluginError("init() must be synchronous; use async setup inside a hook")
        plugin.instance = instance
        plugin.load_error = None

    # -------------------------------------------------------------------- hooks
    def _plugin_for_hook(self, hook_name: str, host: str | None = None) -> Iterable[Plugin]:
        for plugin in self.plugins.values():
            if not plugin.enabled or plugin.load_error is not None:
                continue
            if host is not None and plugin.host != host:
                continue
            if hook_name in plugin.hooks:
                yield plugin

    async def fire(self, hook_name: str, data: Any = None, host: str | None = None) -> Any:
        """Run all plugins registered for ``hook_name`` in priority/id order.

        The return value of a non-None plugin result replaces the payload.  A
        throwing plugin is logged and the current payload continues.
        """
        payload = data if data is not None else {}
        for plugin in self._plugin_for_hook(hook_name, host=host):
            method_name = plugin.hooks.get(hook_name)
            method = getattr(plugin.instance, method_name, None) if plugin.instance else None
            if not callable(method):
                plugin.logger.error("Hook method %s is missing for %s", method_name, plugin.id)
                continue
            try:
                result = method(payload)
                if inspect.isawaitable(result):
                    result = await result
                if result is not None:
                    payload = result
            except Exception:  # noqa: BLE001 - plugin isolation is the point
                plugin.logger.exception("Hook %s failed for plugin %s", hook_name, plugin.id)
        return payload

    def fire_sync(self, hook_name: str, data: Any = None, host: str | None = None) -> Any:
        """Synchronous variant of ``fire`` for stdlib worker processes."""
        payload = data if data is not None else {}
        for plugin in self._plugin_for_hook(hook_name, host=host):
            method_name = plugin.hooks.get(hook_name)
            method = getattr(plugin.instance, method_name, None) if plugin.instance else None
            if not callable(method):
                plugin.logger.error("Hook method %s is missing for %s", method_name, plugin.id)
                continue
            try:
                result = method(payload)
                if result is not None:
                    payload = result
            except Exception:  # noqa: BLE001 - plugin isolation is the point
                plugin.logger.exception("Hook %s failed for plugin %s", hook_name, plugin.id)
        return payload

    async def fire_filter(self, hook_name: str, data: Any = None) -> bool:
        """Run filter hooks; False if any plugin rejects.  Errors allow by default."""
        payload = data if data is not None else {}
        for plugin in self._plugin_for_hook(hook_name):
            method_name = plugin.hooks.get(hook_name)
            method = getattr(plugin.instance, method_name, None) if plugin.instance else None
            if not callable(method):
                continue
            try:
                result = method(payload)
                if inspect.isawaitable(result):
                    result = await result
                if result is False:
                    return False
            except Exception:  # noqa: BLE001
                plugin.logger.exception("Filter hook %s failed for plugin %s", hook_name, plugin.id)
        return True

    async def shutdown(self) -> None:
        for plugin in self.plugins.values():
            if not plugin.enabled or plugin.instance is None:
                continue
            shutdown = getattr(plugin.instance, "shutdown", None)
            if not callable(shutdown):
                continue
            try:
                result = shutdown()
                if inspect.isawaitable(result):
                    await result
            except Exception:  # noqa: BLE001
                plugin.logger.exception("shutdown() failed for plugin %s", plugin.id)

    # ------------------------------------------------------------------- lookup
    def get(self, plugin_id: str) -> Plugin | None:
        return self.plugins.get(plugin_id)

    def list(self, host: str | None = None) -> list[Plugin]:
        plugins = list(self.plugins.values())
        if host:
            plugins = [p for p in plugins if p.host == host]
        return sorted(plugins, key=lambda p: (p.host, p.id))


def _now() -> str:
    import datetime

    return datetime.datetime.now(datetime.timezone.utc).astimezone().isoformat(timespec="seconds")


def _format_table(plugins: Sequence[Plugin]) -> str:
    if not plugins:
        return "No plugins found."
    headers = ("HOST", "ID", "VERSION", "STATE", "HOOKS", "ERROR")
    lines = ["  ".join(f"{h:>10}" for h in headers)]
    for plugin in plugins:
        lines.append("  ".join((
            f"{plugin.host:>10}",
            f"{plugin.id[:24]:>24}",
            f"{str(plugin.manifest.get('version', '-'))[:10]:>10}",
            f"{'enabled' if plugin.enabled else 'disabled':>10}",
            f"{len(plugin.hooks):>5}",
            f"{(plugin.load_error or '')[:40]:>40}",
        )))
    return "\n".join(lines)


def _cli_list(args: argparse.Namespace) -> int:
    host = PluginHost(args.plugin_dir, load=False)
    plugins = host.list(args.host)
    if args.json:
        print(json.dumps([{
            "id": p.id,
            "name": p.manifest.get("name"),
            "version": p.manifest.get("version"),
            "host": p.host,
            "enabled": p.enabled,
            "hooks": sorted(p.hooks),
            "load_error": p.load_error,
        } for p in plugins], indent=2, ensure_ascii=False))
        return 0
    print(_format_table(plugins))
    return 0


def _cli_validate(args: argparse.Namespace) -> int:
    host = PluginHost(args.plugin_dir, load=False)
    plugins = host.list()
    results = []
    invalid = 0
    for plugin in plugins:
        errors = validate_manifest(plugin.manifest, plugin.directory)
        if plugin.load_error:
            errors.append(plugin.load_error)
        results.append({
            "id": plugin.id,
            "host": plugin.host,
            "valid": not errors,
            "errors": errors,
        })
        if errors:
            invalid += 1
    if args.json:
        print(json.dumps({"valid": invalid == 0, "plugins": results}, indent=2, ensure_ascii=False))
    else:
        for result in results:
            state = "OK" if result["valid"] else "INVALID"
            print(f"{result['host']:>10}  {result['id']:<40} {state}")
            for error in result["errors"]:
                print(f"             - {error}")
        print(f"\n{len(plugins)} plugin(s), {invalid} invalid")
    return 0 if invalid == 0 else 1


def _cli_info(args: argparse.Namespace) -> int:
    host = PluginHost(args.plugin_dir, load=True)
    plugin = host.get(args.plugin_id)
    if plugin is None:
        print(f"plugin not found: {args.plugin_id}", file=sys.stderr)
        return 2
    if plugin.load_error:
        print(f"load error: {plugin.load_error}", file=sys.stderr)
    print(json.dumps({
        "id": plugin.id,
        "name": plugin.manifest.get("name"),
        "version": plugin.manifest.get("version"),
        "host": plugin.host,
        "enabled": plugin.enabled,
        "description": plugin.manifest.get("description"),
        "license": plugin.manifest.get("license"),
        "permissions": plugin.manifest.get("permissions", []),
        "hooks": plugin.hooks,
        "settings": plugin.config,
        "directory": str(plugin.directory),
        "data_dir": str(plugin.data_dir),
        "load_error": plugin.load_error,
    }, indent=2, ensure_ascii=False))
    return 0


def _cli_set_enabled(args: argparse.Namespace) -> int:
    host = PluginHost(args.plugin_dir, load=False)
    plugin = host.get(args.plugin_id)
    if plugin is None:
        print(f"plugin not found: {args.plugin_id}", file=sys.stderr)
        return 2
    if plugin.load_error:
        print(f"cannot enable: {plugin.load_error}", file=sys.stderr)
        return 2
    host._set_enabled(plugin.id, args.enable)
    print(f"{'enabled' if args.enable else 'disabled'}: {plugin.id}")
    return 0


def _cli_logs(args: argparse.Namespace) -> int:
    log_path = Path(args.plugin_dir) / LOG_DIR_NAME / f"{args.plugin_id}.log"
    if not log_path.is_file():
        print(f"log not found: {log_path}", file=sys.stderr)
        return 1
    lines = log_path.read_text(encoding="utf-8", errors="replace").splitlines()
    for line in lines[-args.limit:]:
        print(line)
    return 0


def _cli_run(args: argparse.Namespace) -> int:
    import asyncio

    host = PluginHost(args.plugin_dir, load=True)
    plugin = host.get(args.plugin_id)
    if plugin is None or plugin.load_error:
        print(f"plugin unavailable: {args.plugin_id}", file=sys.stderr)
        return 2
    if args.input == "-":
        raw = sys.stdin.read()
    else:
        raw = Path(args.input).read_text(encoding="utf-8")
    try:
        data = json.loads(raw)
    except json.JSONDecodeError as exc:
        print(f"invalid JSON input: {exc}", file=sys.stderr)
        return 2
    if not isinstance(data, dict):
        print("input JSON must be an object", file=sys.stderr)
        return 2
    result = asyncio.run(host.fire(args.hook, data))
    output = json.dumps(result, indent=2, ensure_ascii=False, default=str)
    if args.out:
        Path(args.out).write_text(output + "\n", encoding="utf-8")
    print(output)
    return 0


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(description="racoon plugin runtime")
    parser.add_argument("--plugin-dir", default=str(DEFAULT_PLUGIN_DIR))
    sub = parser.add_subparsers(dest="command", required=True)

    p_list = sub.add_parser("list", help="List discovered plugins")
    p_list.add_argument("--host", choices=sorted(HOSTS))
    p_list.add_argument("--json", action="store_true")
    p_list.set_defaults(func=_cli_list)

    p_validate = sub.add_parser("validate", help="Validate all plugin manifests")
    p_validate.add_argument("--json", action="store_true")
    p_validate.set_defaults(func=_cli_validate)

    p_info = sub.add_parser("info", help="Show one plugin manifest and state")
    p_info.add_argument("plugin_id")
    p_info.set_defaults(func=_cli_info)

    p_enable = sub.add_parser("enable", help="Enable a plugin")
    p_enable.add_argument("plugin_id")
    p_enable.set_defaults(func=_cli_set_enabled, enable=True)

    p_disable = sub.add_parser("disable", help="Disable a plugin")
    p_disable.add_argument("plugin_id")
    p_disable.set_defaults(func=_cli_set_enabled, enable=False)

    p_logs = sub.add_parser("logs", help="Show a plugin log")
    p_logs.add_argument("plugin_id")
    p_logs.add_argument("--limit", type=int, default=100)
    p_logs.set_defaults(func=_cli_logs)

    p_run = sub.add_parser("run", help="Run one hook with JSON input (debugging)")
    p_run.add_argument("plugin_id")
    p_run.add_argument("--hook", required=True)
    p_run.add_argument("--input", default="-", help="JSON file or - for stdin")
    p_run.add_argument("--out", help="Write the result JSON to this path")
    p_run.set_defaults(func=_cli_run)
    return parser


def main(argv: Sequence[str] | None = None) -> int:
    args = build_parser().parse_args(argv)
    return int(args.func(args))


if __name__ == "__main__":
    sys.exit(main())
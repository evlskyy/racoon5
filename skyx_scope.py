#!/usr/bin/env python3
"""Default-deny scope controller for skyX tool/network actions.

The policy is explicit: a target, tool and action must all be allowlisted.
Deny rules win. Approval-required actions need an explicit approval flag.
Audit records decisions without recording parameter values (which may contain
secrets). This module is intentionally small and dependency-free so it can be
imported by the worker and tested without running any target.
"""

from __future__ import annotations

import ipaddress
import json
import os
import sys
import time
from dataclasses import dataclass
from datetime import datetime, timezone
from pathlib import Path
from typing import Any
from urllib.parse import urlsplit

_DATA_HOME = Path(__file__).resolve().parent.parent / "racoon-data"
DEFAULT_AUDIT = Path(os.environ.get("SKYX_DATA") or _DATA_HOME / "skyx") / "scope-audit.jsonl"

# Actions that must never be allowed by a skill scope policy, regardless of
# what the policy file says. Add new dangerous categories here rather than
# relying on users to remember the deny list.
HARD_DENY_ACTIONS = {
    "credential_harvest",
    "credential_recovery",
    "credential_stuffing",
    "brute_force",
    "lateral_movement",
    "data_exfiltration",
    "destructive",
    "persistence",
    "privilege_escalation",
}

NO_TARGET_ACTIONS = {"skill_no_tools"}


class ScopeViolation(Exception):
    def __init__(self, reason: str, decision: dict | None = None):
        super().__init__(reason)
        self.reason = reason
        self.decision = decision or {}


@dataclass
class Decision:
    allowed: bool
    reason: str
    policy: str = ""
    action: str = ""
    tool: str = ""
    target: str = ""

    def as_dict(self) -> dict:
        return {
            "allowed": self.allowed,
            "reason": self.reason,
            "policy": self.policy,
            "action": self.action,
            "tool": self.tool,
            "target": self.target,
        }


def _as_list(value: Any) -> list[str]:
    if value is None:
        return []
    if isinstance(value, str):
        return [value] if value.strip() else []
    if isinstance(value, list):
        return [str(item).strip() for item in value if str(item).strip()]
    raise ValueError("expected list or string")


def _parse_time(value: Any) -> datetime | None:
    if not value:
        return None
    if isinstance(value, datetime):
        dt = value
    else:
        text = str(value).strip()
        if text.endswith("Z"):
            text = text[:-1] + "+00:00"
        try:
            dt = datetime.fromisoformat(text)
        except ValueError as exc:
            raise ValueError(f"invalid expires_at: {value}") from exc
    if dt.tzinfo is None:
        dt = dt.replace(tzinfo=timezone.utc)
    return dt.astimezone(timezone.utc)


class ScopePolicy:
    def __init__(self, data: dict, path: str | Path):
        if not isinstance(data, dict):
            raise ValueError("scope policy must be a JSON object")
        self.data = data
        self.path = str(path)
        self.authorization = data.get("authorization") or {}
        self.targets = data.get("targets") or {}
        self.tools = data.get("tools") or {}
        self.actions = data.get("actions") or {}
        self.limits = data.get("limits") or {}
        self.approval = data.get("approval") or {}
        audit = data.get("audit") or {}
        audit_path = Path(audit.get("path") or DEFAULT_AUDIT)
        if not audit_path.is_absolute():
            audit_path = Path(self.path).resolve().parent / audit_path
        self.audit_path = audit_path
        self.expires_at = _parse_time(self.authorization.get("expires_at"))
        self._validate()

    @classmethod
    def load(cls, path: str | Path) -> "ScopePolicy":
        return cls(json.loads(Path(path).read_text(encoding="utf-8")), path)

    def _validate(self) -> None:
        for key in ("targets", "tools", "actions", "limits", "approval"):
            if not isinstance(getattr(self, key), dict):
                raise ValueError(f"{key} must be an object")
        if not isinstance(self.authorization.get("reference"), str) or not self.authorization["reference"].strip():
            raise ValueError("authorization.reference is required")
        if not isinstance(self.authorization.get("owner"), str) or not self.authorization["owner"].strip():
            raise ValueError("authorization.owner is required")
        if self.expires_at and self.expires_at <= datetime.now(timezone.utc):
            raise ValueError("authorization has expired")

    def _expired(self) -> bool:
        return bool(self.expires_at and self.expires_at <= datetime.now(timezone.utc))

    def _target_allowed(self, target: str, action: str) -> tuple[bool, str]:
        if action in NO_TARGET_ACTIONS:
            return True, "target_not_required"
        if not target or not str(target).strip():
            return False, "target_required"
        text = str(target).strip()
        if "://" not in text:
            text = "https://" + text
        try:
            parsed = urlsplit(text)
            host = (parsed.hostname or "").lower().rstrip(".")
        except ValueError:
            return False, "target_invalid"
        if not host:
            return False, "target_invalid"

        try:
            ip = ipaddress.ip_address(host)
        except ValueError:
            ip = None

        if ip is not None:
            for raw_cidr in _as_list(self.targets.get("ip_cidrs")):
                try:
                    network = ipaddress.ip_network(raw_cidr, strict=False)
                except ValueError:
                    continue
                if ip.version == network.version and ip in network:
                    return True, "target_cidr"
            return False, "target_not_allowed"

        allow_subdomains = bool(self.targets.get("allow_subdomains"))
        for raw_domain in _as_list(self.targets.get("domains")):
            domain = raw_domain.lower().rstrip(".")
            if not domain:
                continue
            if host == domain:
                return True, "target_domain"
            if allow_subdomains and host.endswith("." + domain):
                return True, "target_subdomain"
        return False, "target_not_allowed"

    def _tool_allowed(self, tool: str) -> tuple[bool, str]:
        name = str(tool or "")
        if name in _as_list(self.tools.get("deny")):
            return False, "tool_denied"
        allowed = _as_list(self.tools.get("allow"))
        if not allowed or name not in allowed:
            return False, "tool_not_allowed"
        return True, "tool_allowed"

    def _action_allowed(self, action: str, approved: bool) -> tuple[bool, str]:
        name = str(action or "")
        if name in HARD_DENY_ACTIONS:
            return False, "action_denied_hard"
        if name in _as_list(self.actions.get("deny")):
            return False, "action_denied"
        allowed = _as_list(self.actions.get("allow"))
        if not allowed or name not in allowed:
            return False, "action_not_allowed"
        if name in _as_list(self.approval.get("required")) and not approved:
            return False, "approval_required"
        return True, "action_allowed"

    def _audit(self, decision: Decision, job_id: str, params: Any) -> None:
        try:
            self.audit_path.parent.mkdir(parents=True, exist_ok=True)
            param_keys = sorted((params or {}).keys()) if isinstance(params, dict) else []
            record = {
                "ts": datetime.now(timezone.utc).isoformat(timespec="seconds"),
                "job_id": str(job_id),
                "policy": self.path,
                "action": decision.action,
                "tool": decision.tool,
                "target": decision.target,
                "allowed": decision.allowed,
                "reason": decision.reason,
                "param_keys": param_keys,
            }
            with self.audit_path.open("a", encoding="utf-8") as fh:
                fh.write(json.dumps(record, ensure_ascii=False) + "\n")
        except OSError:
            # Audit failures must not silently disappear; the caller still has
            # the decision, but this is a hard operational problem.
            print(f"[skyx-scope] audit write failed: {self.audit_path}", file=sys.stderr)
            return False
        return True


def _finish(policy: ScopePolicy, decision: Decision, job_id: str, params: Any) -> dict:
    if not policy._audit(decision, job_id, params):
        return Decision(
            False,
            "audit_unavailable",
            policy.path,
            decision.action,
            decision.tool,
            decision.target,
        ).as_dict()
    return decision.as_dict()


def evaluate_action(
    policy: ScopePolicy,
    *,
    job_id: str,
    target: str,
    tool: str,
    action: str,
    params: dict | None = None,
    approved: bool = False,
    request_count: int = 0,
    runtime_sec: int = 0,
) -> dict:
    """Evaluate one action against the policy and append an audit record."""
    if policy._expired():
        decision = Decision(False, "authorization_expired", policy.path, action, tool, target)
        return _finish(policy, decision, job_id, params)

    ok, reason = policy._target_allowed(target, action)
    if not ok:
        decision = Decision(False, reason, policy.path, action, tool, target)
        return _finish(policy, decision, job_id, params)

    ok, reason = policy._tool_allowed(tool)
    if not ok:
        decision = Decision(False, reason, policy.path, action, tool, target)
        return _finish(policy, decision, job_id, params)

    ok, reason = policy._action_allowed(action, approved)
    if not ok:
        decision = Decision(False, reason, policy.path, action, tool, target)
        return _finish(policy, decision, job_id, params)

    max_requests = int(policy.limits.get("max_requests") or 0)
    max_runtime = int(policy.limits.get("max_runtime_sec") or 0)
    if max_requests and request_count >= max_requests:
        decision = Decision(False, "request_limit", policy.path, action, tool, target)
        return _finish(policy, decision, job_id, params)
    if max_runtime and runtime_sec >= max_runtime:
        decision = Decision(False, "runtime_limit", policy.path, action, tool, target)
        return _finish(policy, decision, job_id, params)

    decision = Decision(True, "allowed", policy.path, action, tool, target)
    return _finish(policy, decision, job_id, params)


def assert_allowed(
    policy: ScopePolicy,
    *,
    job_id: str,
    target: str,
    tool: str,
    action: str,
    params: dict | None = None,
    approved: bool = False,
    request_count: int = 0,
    runtime_sec: int = 0,
) -> dict:
    decision = evaluate_action(
        policy,
        job_id=job_id,
        target=target,
        tool=tool,
        action=action,
        params=params,
        approved=approved,
        request_count=request_count,
        runtime_sec=runtime_sec,
    )
    if not decision["allowed"]:
        raise ScopeViolation(decision["reason"], decision)
    return decision


def main(argv: list[str] | None = None) -> int:
    import argparse

    parser = argparse.ArgumentParser(description="Evaluate one skyX scope action")
    parser.add_argument("--policy", required=True)
    parser.add_argument("--target", default="")
    parser.add_argument("--tool", required=True)
    parser.add_argument("--action", required=True)
    parser.add_argument("--approved", action="store_true")
    parser.add_argument("--job-id", default="cli")
    args = parser.parse_args(argv)

    try:
        policy = ScopePolicy.load(args.policy)
        decision = evaluate_action(
            policy,
            job_id=args.job_id,
            target=args.target,
            tool=args.tool,
            action=args.action,
            approved=args.approved,
        )
    except Exception as exc:
        print(json.dumps({"allowed": False, "reason": f"policy_error: {exc}"}, indent=2))
        return 4
    print(json.dumps(decision, indent=2, ensure_ascii=False))
    return 0 if decision["allowed"] else 3


if __name__ == "__main__":
    raise SystemExit(main())

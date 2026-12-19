import json
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "skyx-engine"))

import skyx_scope
import skyx_worker
from skyx_scope import ScopeViolation


def make_policy(directory, name="scope.json", **overrides):
    policy = {
        "version": 1,
        "authorization": {
            "reference": "test-scope",
            "owner": "test-owner",
            "expires_at": "",
        },
        "targets": {
            "mode": "allowlist",
            "domains": ["lab.local"],
            "ip_cidrs": ["127.0.0.0/8"],
            "allow_subdomains": True,
        },
        "tools": {
            "mode": "allowlist",
            "allow": ["http_get", "http_post", "none"],
            "deny": ["shell", "run_command"],
        },
        "actions": {
            "mode": "allowlist",
            "allow": ["network_read", "network_write", "skill_no_tools"],
            "deny": ["credential_harvest"],
        },
        "limits": {"max_requests": 100, "max_runtime_sec": 300, "max_parallel": 1},
        "approval": {"required": ["network_write"], "mode": "human"},
        "audit": {"path": str(Path(directory) / "audit.jsonl")},
    }
    policy.update(overrides)
    path = Path(directory) / name
    path.write_text(json.dumps(policy, indent=2), encoding="utf-8")
    return skyx_scope.ScopePolicy.load(path)


class ScopePolicyTests(unittest.TestCase):
    def test_allow_loopback_http_get(self):
        with tempfile.TemporaryDirectory() as tmp:
            policy = make_policy(tmp)
            decision = skyx_scope.evaluate_action(
                policy,
                job_id="job-1",
                target="http://127.0.0.1:8000/",
                tool="http_get",
                action="network_read",
            )
            self.assertTrue(decision["allowed"], decision)
            self.assertEqual(decision["reason"], "allowed")

    def test_deny_external_target(self):
        with tempfile.TemporaryDirectory() as tmp:
            policy = make_policy(tmp)
            decision = skyx_scope.evaluate_action(
                policy,
                job_id="job-2",
                target="https://example.com/",
                tool="http_get",
                action="network_read",
            )
            self.assertFalse(decision["allowed"])
            self.assertEqual(decision["reason"], "target_not_allowed")

    def test_deny_subdomain_when_not_allowed(self):
        with tempfile.TemporaryDirectory() as tmp:
            policy = make_policy(tmp, targets={"mode": "allowlist", "domains": ["lab.local"], "ip_cidrs": [], "allow_subdomains": False})
            decision = skyx_scope.evaluate_action(
                policy,
                job_id="job-3",
                target="https://evil.lab.local/",
                tool="http_get",
                action="network_read",
            )
            self.assertFalse(decision["allowed"])
            self.assertEqual(decision["reason"], "target_not_allowed")

    def test_allow_cidr_and_deny_outside_cidr(self):
        with tempfile.TemporaryDirectory() as tmp:
            policy = make_policy(tmp, targets={"mode": "allowlist", "domains": [], "ip_cidrs": ["10.0.0.0/8"], "allow_subdomains": False})
            allowed = skyx_scope.evaluate_action(
                policy,
                job_id="job-4",
                target="http://10.1.2.3/",
                tool="http_get",
                action="network_read",
            )
            denied = skyx_scope.evaluate_action(
                policy,
                job_id="job-5",
                target="http://11.1.2.3/",
                tool="http_get",
                action="network_read",
            )
            self.assertTrue(allowed["allowed"], allowed)
            self.assertFalse(denied["allowed"], denied)
            self.assertEqual(denied["reason"], "target_not_allowed")

    def test_deny_tool(self):
        with tempfile.TemporaryDirectory() as tmp:
            policy = make_policy(tmp)
            decision = skyx_scope.evaluate_action(
                policy,
                job_id="job-6",
                target="http://127.0.0.1:8000/",
                tool="shell",
                action="network_read",
            )
            self.assertFalse(decision["allowed"])
            self.assertEqual(decision["reason"], "tool_denied")

    def test_approval_required(self):
        with tempfile.TemporaryDirectory() as tmp:
            policy = make_policy(tmp)
            denied = skyx_scope.evaluate_action(
                policy,
                job_id="job-7",
                target="http://127.0.0.1:8000/",
                tool="http_post",
                action="network_write",
            )
            allowed = skyx_scope.evaluate_action(
                policy,
                job_id="job-8",
                target="http://127.0.0.1:8000/",
                tool="http_post",
                action="network_write",
                approved=True,
            )
            self.assertFalse(denied["allowed"])
            self.assertEqual(denied["reason"], "approval_required")
            self.assertTrue(allowed["allowed"], allowed)

    def test_skill_no_tools_needs_no_network_target(self):
        with tempfile.TemporaryDirectory() as tmp:
            policy = make_policy(tmp)
            decision = skyx_scope.evaluate_action(
                policy,
                job_id="job-9",
                target="",
                tool="none",
                action="skill_no_tools",
            )
            self.assertTrue(decision["allowed"], decision)

    def test_hard_deny_action(self):
        with tempfile.TemporaryDirectory() as tmp:
            policy = make_policy(tmp, actions={"mode": "allowlist", "allow": ["credential_harvest"], "deny": []})
            decision = skyx_scope.evaluate_action(
                policy,
                job_id="job-10",
                target="http://127.0.0.1:8000/",
                tool="http_get",
                action="credential_harvest",
            )
            self.assertFalse(decision["allowed"])
            self.assertEqual(decision["reason"], "action_denied_hard")

    def test_audit_records_decision_without_param_values(self):
        with tempfile.TemporaryDirectory() as tmp:
            policy = make_policy(tmp)
            skyx_scope.evaluate_action(
                policy,
                job_id="job-11",
                target="http://127.0.0.1:8000/",
                tool="http_get",
                action="network_read",
                params={"password": "supersecret", "username": "alice"},
            )
            text = Path(policy.audit_path).read_text(encoding="utf-8")
            self.assertIn('"allowed": true', text)
            self.assertNotIn("supersecret", text)
            self.assertIn('"username"', text)
            self.assertNotIn("alice", text)

    def test_enforce_job_scope_allow_and_deny(self):
        with tempfile.TemporaryDirectory() as tmp:
            allow = make_policy(
                tmp,
                name="allow.json",
                tools={"mode": "allowlist", "allow": ["none"], "deny": []},
                actions={"mode": "allowlist", "allow": ["skill_no_tools"], "deny": []},
            )
            deny = make_policy(
                tmp,
                name="deny.json",
                tools={"mode": "allowlist", "allow": ["none"], "deny": []},
                actions={"mode": "allowlist", "allow": ["network_read"], "deny": []},
            )
            base_job = {
                "id": "scope-allow",
                "command": "skill",
                "target": "skill: test",
                "skill": {"tools": []},
            }
            with mock.patch.object(skyx_worker, "SETTINGS", {"scope_policy": allow.path}):
                decision = skyx_worker.enforce_job_scope(base_job)
                self.assertTrue(decision["allowed"], decision)
            with mock.patch.object(skyx_worker, "SETTINGS", {"scope_policy": deny.path}):
                with self.assertRaises(ScopeViolation):
                    skyx_worker.enforce_job_scope(base_job)

    def test_enforce_job_scope_rejects_job_defined_policy(self):
        with tempfile.TemporaryDirectory() as tmp:
            policy = make_policy(tmp, name="allow.json")
            job = {
                "id": "scope-self",
                "command": "skill",
                "target": "skill: test",
                "skill": {"tools": []},
                "scope_policy": policy.path,
            }
            with mock.patch.object(skyx_worker, "SETTINGS", {}):
                with self.assertRaises(ScopeViolation):
                    skyx_worker.enforce_job_scope(job)

    def test_enforce_job_scope_without_policy_is_legacy(self):
        job = {"id": "scope-legacy", "command": "skill", "target": "skill: test", "skill": {"tools": []}}
        with mock.patch.object(skyx_worker, "SETTINGS", {}):
            self.assertIsNone(skyx_worker.enforce_job_scope(job))

    def test_enforce_job_scope_requires_policy_when_requested(self):
        with tempfile.TemporaryDirectory() as tmp:
            job = {"id": "scope-missing", "command": "skill", "target": "skill: test", "skill": {"tools": []}, "scope_required": True}
            with mock.patch.object(skyx_worker, "SETTINGS", {}):
                with self.assertRaises(ScopeViolation):
                    skyx_worker.enforce_job_scope(job)

    def test_audit_failure_denies(self):
        with tempfile.TemporaryDirectory() as tmp:
            not_a_dir = Path(tmp) / "not_a_dir"
            not_a_dir.write_text("x", encoding="utf-8")
            policy = make_policy(
                tmp,
                name="no-audit.json",
                audit={"path": str(not_a_dir / "audit.jsonl")},
            )
            decision = skyx_scope.evaluate_action(
                policy,
                job_id="job-audit",
                target="http://127.0.0.1:8000/",
                tool="http_get",
                action="network_read",
            )
            self.assertFalse(decision["allowed"])
            self.assertEqual(decision["reason"], "audit_unavailable")

    def test_expired_policy_rejected_at_load(self):
        with tempfile.TemporaryDirectory() as tmp:
            with self.assertRaises(ValueError):
                make_policy(tmp, authorization={"reference": "old", "owner": "me", "expires_at": "2020-01-01T00:00:00Z"})


if __name__ == "__main__":
    unittest.main()

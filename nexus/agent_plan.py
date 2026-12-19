#!/usr/bin/env python3
"""Generate/approve/reject Nexus test plans. Active work requires approval."""
import argparse
import contextlib
import fcntl
import json
import os
import subprocess
import sys
import time
import uuid
from pathlib import Path

_ROOT = Path(__file__).resolve().parents[1]
_DATA_HOME = _ROOT.parent / "racoon-data"
DATA = _DATA_HOME / "nexus" / "agent"
PLANS = DATA / "plans.json"
CLONE_ROOT = _ROOT
SKYX_JOBS = _DATA_HOME / "skyx" / "jobs"
WORKER = CLONE_ROOT / "skyx-engine" / "skyx_worker.py"


def now():
    return time.strftime("%Y-%m-%dT%H:%M:%S%z")


def load():
    DATA.mkdir(parents=True, exist_ok=True)
    try:
        data = json.loads(PLANS.read_text())
        return data if isinstance(data, list) else []
    except Exception:
        return []


def save(plans):
    DATA.mkdir(parents=True, exist_ok=True)
    tmp = PLANS.with_suffix(".json.tmp")
    tmp.write_text(json.dumps(plans, indent=2, ensure_ascii=False))
    tmp.replace(PLANS)


@contextlib.contextmanager
def plans_lock():
    """Lock eksklusif untuk setiap read-modify-write plans.json."""
    DATA.mkdir(parents=True, exist_ok=True)
    with open(PLANS.with_suffix(".json.lock"), "a+") as fh:
        fcntl.flock(fh, fcntl.LOCK_EX)
        try:
            yield
        finally:
            fcntl.flock(fh, fcntl.LOCK_UN)


def transition(plan_id, allowed, new_status):
    """Ubah status hanya bila status saat ini ada di allowed, di bawah lock.

    Mengembalikan (plan, error): plan None + error bila plan tidak ada atau
    statusnya tidak mengizinkan transisi.
    """
    with plans_lock():
        plans = load()
        plan = next((pp for pp in plans if pp.get("id") == plan_id), None)
        if plan is None:
            return None, "plan not found"
        if plan.get("status") not in allowed:
            return None, f"plan status is {plan.get('status')}, expected {' or '.join(allowed)}"
        plan["status"] = new_status
        stamp = {"approved": "approved_at", "rejected": "rejected_at", "executing": "executing_at"}.get(new_status)
        if stamp:
            plan[stamp] = now()
        save(plans)
        return plan, None


def save_plan(plan):
    """Simpan satu plan hasil eksekusi tanpa menimpa plan lain."""
    with plans_lock():
        plans = load()
        for i, pp in enumerate(plans):
            if pp.get("id") == plan.get("id"):
                plans[i] = plan
                break
        else:
            plans.insert(0, plan)
        save(plans)


def make_plan(attack_path, note=""):
    attack = json.loads(Path(attack_path).read_text())
    domain = attack.get("domain") or attack.get("stats", {}).get("domain") or "unknown"
    nodes = attack.get("nodes", [])
    actions = []

    def add(action, target, priority, reason):
        actions.append({
            "type": action,
            "target": target,
            "priority": priority,
            "reason": reason,
            "requires_approval": True,
        })

    add("passive-subdomain-refresh", domain, "medium", "Refresh passive sources and diff against the current attack surface.")
    resolved = [n for n in nodes if n.get("ip") not in ("-", "", "No DNS")]
    for node in resolved[:10]:
        add("js-api-miner", node["subdomain"], "medium", "Mine JavaScript/HTML for hidden endpoints and parameters.")
    for node in resolved[:5]:
        add("scan", node["subdomain"], "high" if node.get("new") else "medium", "Run a scoped scan; new hosts get high priority.")
    for node in resolved[:3]:
        add("vuln", node["subdomain"], "high", "Run scoped vulnerability checks after explicit approval.")

    plan = {
        "id": uuid.uuid4().hex[:12],
        "domain": domain,
        "created_at": now(),
        "status": "pending",
        "requires_approval": True,
        "note": note,
        "attack": str(attack_path),
        "actions": actions,
    }
    with plans_lock():
        plans = load()
        plans.insert(0, plan)
        save(plans)
    return plan


def get(plan_id):
    for plan in load():
        if plan.get("id") == plan_id:
            return plan
    return None


def _tail(text, limit=600):
    return (text or "")[-limit:]


def _run_capture(cmd, timeout):
    try:
        proc = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout)
        return proc.returncode, (proc.stdout or "") + (proc.stderr or "")
    except subprocess.TimeoutExpired:
        return 124, "timeout"
    except Exception as exc:
        return 1, str(exc)


def spawn_recon_job(target, plan_id, action_type):
    job_id = "sk" + time.strftime("%Y%m%d%H%M%S", time.gmtime()) + uuid.uuid4().hex[:8]
    SKYX_JOBS.mkdir(parents=True, exist_ok=True)
    try:
        os.chmod(SKYX_JOBS, 0o700)
    except Exception:
        pass
    job = {
        "id": job_id, "command": "recon", "target": target,
        "threads": 10, "format": "json", "modules": "", "whatsapp_endpoint": "",
        "hermes": {}, "opencode": {}, "terminal": {}, "wordlist": "",
        "spec": "", "verbose": False, "skip": "", "proxy": False,
        "status": "queued", "pid": None, "started": None, "finished": None,
        "exit": None, "report": None, "log": None, "error": None,
        "created": now(), "plan_id": plan_id, "plan_action": action_type,
    }
    path = SKYX_JOBS / (job_id + ".json")
    tmp = path.with_suffix(".json.tmp")
    tmp.write_text(json.dumps(job, indent=2, ensure_ascii=False))
    tmp.replace(path)
    subprocess.Popen(
        ["setsid", "/usr/bin/python3", str(WORKER), job_id],
        stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, stdin=subprocess.DEVNULL,
        start_new_session=True,
    )
    return job_id


def execute_plan(plan_id, spawn_detached=True):
    allowed = ("approved",) if spawn_detached else ("approved", "executing")
    plan, error = transition(plan_id, allowed, "executing")
    if plan is None:
        return {"ok": False, "error": error}
    if spawn_detached:
        DATA.mkdir(parents=True, exist_ok=True)
        with open(DATA / f"run-{plan_id}.log", "ab") as logfh:
            subprocess.Popen(
                ["setsid", sys.executable, str(Path(__file__).resolve()), "run", plan_id],
                stdout=logfh, stderr=subprocess.STDOUT, stdin=subprocess.DEVNULL,
                start_new_session=True,
            )
        return {"ok": True, "plan": plan}
    results = []
    recon_jobs = {}
    for action in plan.get("actions") or []:
        atype = action.get("type")
        target = action.get("target") or plan.get("domain") or ""
        res = {"type": atype, "target": target, "priority": action.get("priority"), "started_at": now()}
        try:
            if atype == "passive-subdomain-refresh":
                rc, out = _run_capture([sys.executable, str(CLONE_ROOT / "nexus" / "nexus_pipeline.py"), "--domain", target], 600)
                res.update(status="done" if rc == 0 else "failed", exit=rc, detail=_tail(out))
            elif atype == "js-api-miner":
                rc, out = _run_capture([sys.executable, str(CLONE_ROOT / "nexus" / "js_api_miner.py"), "https://" + target], 300)
                res.update(status="done" if rc == 0 else "failed", exit=rc, detail=_tail(out))
            elif atype in ("scan", "vuln"):
                if target in recon_jobs:
                    res.update(status="done", detail=f"covered by recon job {recon_jobs[target]} (nuclei step in chain)")
                else:
                    jid = spawn_recon_job(target, plan_id, atype)
                    recon_jobs[target] = jid
                    res.update(status="spawned", job_id=jid, detail="skyX recon job queued (includes nuclei step)")
            else:
                res.update(status="skipped", detail="unknown action type")
        except Exception as exc:
            res.update(status="failed", detail=str(exc)[:300])
        res["finished_at"] = now()
        results.append(res)
        plan["results"] = results
        save_plan(plan)
    failed = any(r.get("status") == "failed" for r in results)
    plan["status"] = "failed" if failed else "executed"
    plan["executed_at"] = now()
    plan["recon_jobs"] = recon_jobs
    save_plan(plan)
    return {"ok": not failed, "plan": plan}


def main():
    parser = argparse.ArgumentParser(description="Nexus agent plan/approval")
    sub = parser.add_subparsers(dest="command", required=True)

    plan = sub.add_parser("plan")
    plan.add_argument("--attack", required=True)
    plan.add_argument("--note", default="")

    approve = sub.add_parser("approve")
    approve.add_argument("id")

    reject = sub.add_parser("reject")
    reject.add_argument("id")

    execute = sub.add_parser("execute")
    execute.add_argument("id")

    run = sub.add_parser("run")
    run.add_argument("id")

    sub.add_parser("list")

    args = parser.parse_args()
    try:
        if args.command == "plan":
            plan = make_plan(args.attack, args.note)
            print(json.dumps({"ok": True, "plan": plan}, ensure_ascii=False))
            return 0
        if args.command == "execute":
            result = execute_plan(args.id, spawn_detached=True)
            print(json.dumps(result, ensure_ascii=False))
            return 0 if result.get("ok") else 2
        if args.command == "run":
            result = execute_plan(args.id, spawn_detached=False)
            print(json.dumps(result, ensure_ascii=False))
            return 0 if result.get("ok") else 1
        if args.command == "approve":
            plan, error = transition(args.id, ("pending",), "approved")
            if plan is None:
                print(json.dumps({"ok": False, "error": error}))
                return 2
            print(json.dumps({"ok": True, "plan": plan}, ensure_ascii=False))
            return 0
        if args.command == "reject":
            plan, error = transition(args.id, ("pending", "approved"), "rejected")
            if plan is None:
                print(json.dumps({"ok": False, "error": error}))
                return 2
            print(json.dumps({"ok": True, "plan": plan}, ensure_ascii=False))
            return 0
        print(json.dumps({"ok": True, "plans": load()}, ensure_ascii=False))
        return 0
    except Exception as exc:
        print(json.dumps({"ok": False, "error": str(exc)}))
        return 1


if __name__ == "__main__":
    sys.exit(main())
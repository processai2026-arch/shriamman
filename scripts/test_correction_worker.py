#!/usr/bin/env python3
"""Unit tests for correction_worker.py and db_scenarios.py (H32, H33, H34)."""

import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parent))
import correction_worker as cw  # noqa: E402
import db_scenarios as ds  # noqa: E402


def git(cwd, *args):
    return subprocess.run(
        ("git", "-c", "core.hooksPath=/dev/null", "-c", "commit.gpgSign=false",
         "-c", "user.name=Test", "-c", "user.email=test@localhost", *args),
        cwd=cwd, check=True, capture_output=True, text=True,
    ).stdout.strip()


class CorrectionWorkerTests(unittest.TestCase):
    def make_repo_and_history(self, tmp):
        tmp_path = Path(tmp)
        repo = tmp_path / "app"
        repo.mkdir()
        git(repo, "init", "-b", "main")
        (repo / "backend/src").mkdir(parents=True)
        (repo / "backend/tests").mkdir(parents=True)
        (repo / "frontend").mkdir(parents=True)
        (repo / "backend/src/app.php").write_text("<?php\nfunction ok_val() { return 42; }\n", encoding="utf-8")
        (repo / "backend/tests/Sample_scenarios.php").write_text(
            "<?php\nrequire __DIR__ . '/../src/app.php';\necho (ok_val() === 42 ? 'PASS 1. Strict invariant' : 'FAIL 1. Strict invariant') . \"\\n\";\n",
            encoding="utf-8",
        )
        (repo / "frontend/package.json").write_text('{"name":"test","scripts":{"build":"true"}}', encoding="utf-8")
        git(repo, "add", "-A")
        git(repo, "commit", "-m", "Base commit")
        base_sha = git(repo, "rev-parse", "HEAD")

        state_root = tmp_path / "state"
        state_root.mkdir(mode=0o700)
        stage_cmd = tmp_path / "deploy-stage.sh"
        stage_cmd.write_text("#!/usr/bin/env bash\nexit 0\n", encoding="utf-8")
        stage_cmd.chmod(0o755)
        cfg = SimpleNamespace(
            repo=repo,
            base="HEAD",
            api_url="https://erp.example.test",
            stage_url="https://stage.example.test",
            stage_command=[str(stage_cmd)],
            verify_command=None,
            test_support=ds.DEFAULT_SUPPORT,
            codex_command=["codex"],
            context_session="00000000-0000-4000-8000-000000000001",
            terminal_fd=None,
            app_branch="main",
            app_worktree=None,
            no_deploy=False,
        )
        history = cw.initialize_history(cfg, state_root)
        return tmp_path, repo, state_root, history, cfg, base_sha

    # ── H32: Candidate ref vs staged ref, --no-deploy, expected prior SHA ────
    def test_h32_no_deploy_never_advances_staging_ref(self):
        with tempfile.TemporaryDirectory() as tmp:
            _, repo, state_root, history, cfg, base_sha = self.make_repo_and_history(tmp)
            cfg.no_deploy = True
            report = {"id": 101, "lease_token": "11111111-1111-4111-8111-111111111111", "kind": "fix"}

            def fake_draft(_cfg, _folder, checkout, _report, _spec, **_kw):
                (checkout / "backend/src/app.php").write_text("<?php\nfunction ok_val() { return 42; }\n// candidate edit\n", encoding="utf-8")
                return {"status": "fixed", "summary": "Fixed locally", "question": None}

            fake_suite = {"ok": True, "passed": 1, "failed": 0, "files": {"Sample_scenarios.php": {"passed": 1, "scenarios": ["1. Strict invariant"], "failures": [], "exit": 0}}}
            calls = []

            def fake_call(_cfg, path, payload):
                calls.append((path, payload))
                return {"ok": True}

            def run_git_only(args, **kwargs):
                if args[0] == "git":
                    return subprocess.run(args, cwd=kwargs["cwd"], check=True, text=True, capture_output=True)
                return SimpleNamespace(returncode=0, stdout="")

            with patch.object(cw, "require_terminal", return_value=None), \
                 patch.object(cw, "staging_health", return_value=({"db": True, "release": base_sha[:7]}, base_sha[:7])), \
                 patch.object(cw, "database_tests", return_value=fake_suite), \
                 patch.object(cw, "draft", side_effect=fake_draft), \
                 patch.object(cw, "run", side_effect=run_git_only), \
                 patch.object(cw, "call", side_effect=fake_call):
                cw.handle(cfg, state_root, history, report, "spec", heartbeat_interval=60)

            staged_after = git(history, "rev-parse", cw.STAGED_REF)
            candidate_sha = git(history, "rev-parse", cw.candidate_ref(101))
            self.assertEqual(staged_after, base_sha, "STAGED_REF must NOT advance in --no-deploy mode")
            self.assertNotEqual(candidate_sha, base_sha, "Candidate ref should hold the new local commit")
            finish_calls = [p for path, p in calls if path == "101/finish"]
            self.assertEqual(len(finish_calls), 1)
            self.assertEqual(finish_calls[0]["status"], "needs_input")

            # A subsequent job clones corrections-staging (base_sha), NOT job 101's undeployed candidate!
            cloned_heads = []
            report2 = {"id": 102, "lease_token": "11111111-1111-4111-8111-111111111112", "kind": "fix"}

            def capture_base(_cfg, _folder, checkout, _report, _spec, **_kw):
                cloned_heads.append(git(checkout, "rev-parse", "HEAD"))
                return {"status": "cannot_fix", "summary": "Stop after checking base", "question": None}

            with patch.object(cw, "require_terminal", return_value=None), \
                 patch.object(cw, "staging_health", return_value=({"db": True, "release": base_sha[:7]}, base_sha[:7])), \
                 patch.object(cw, "database_tests", return_value=fake_suite), \
                 patch.object(cw, "draft", side_effect=capture_base), \
                 patch.object(cw, "call", side_effect=fake_call):
                cw.handle(cfg, state_root, history, report2, "spec", heartbeat_interval=60)
            self.assertEqual(cloned_heads, [base_sha], "Subsequent job must clone deployed base_sha, not undeployed candidate")

    def test_h32_sync_base_does_not_advance_staged_ref_for_undeployed_app_branch(self):
        with tempfile.TemporaryDirectory() as tmp:
            _, repo, _, history, cfg, base_sha = self.make_repo_and_history(tmp)
            (repo / "backend/src/extra.php").write_text("<?php\n", encoding="utf-8")
            git(repo, "add", "-A")
            git(repo, "commit", "-m", "Undeployed app commit")
            app_head = git(repo, "rev-parse", "HEAD")

            # Staging still reports base_sha -> sync_base must NOT move STAGED_REF to app_head
            with patch.object(cw, "staging_health", return_value=({"db": True, "release": base_sha[:7]}, base_sha[:7])):
                cw.sync_base(cfg, history)
            self.assertEqual(git(history, "rev-parse", cw.STAGED_REF), base_sha)

            # Once staging confirms app_head is live, sync_base updates STAGED_REF to app_head
            with patch.object(cw, "staging_health", return_value=({"db": True, "release": app_head[:7]}, app_head[:7])):
                cw.sync_base(cfg, history)
            self.assertEqual(git(history, "rev-parse", cw.STAGED_REF), app_head)

    def test_h32_stage_aborts_on_staging_sha_mismatch_and_passes_expected_prior(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_path, _, state_root, history, cfg, base_sha = self.make_repo_and_history(tmp)
            folder = state_root / "202-lease"
            folder.mkdir()
            checkout = folder / "checkout"
            git(folder, "clone", "--no-local", "--single-branch", "--branch", "corrections-staging", str(history), str(checkout))
            (checkout / "backend/src/fix.php").write_text("<?php\n", encoding="utf-8")
            git(checkout, "add", "-A")
            git(checkout, "commit", "-m", "Candidate fix")
            release_sha = git(checkout, "rev-parse", "HEAD")

            lease = {"lease_token": "22222222-2222-4222-8222-222222222222"}
            outcome = {"status": "staged", "summary": "Fixed", "staging_url": cfg.stage_url, "release_id": release_sha}

            # Staging diverged to an unexpected SHA -> must abort BEFORE running stage_command or saving stage.json
            deployed_cmds = []

            def track_stage_run(args, **kwargs):
                if args[0] == "git":
                    return subprocess.run(args, cwd=kwargs["cwd"], check=True, text=True, capture_output=True)
                deployed_cmds.append(args)
                return SimpleNamespace(returncode=0, stdout="")

            with patch.object(cw, "staging_health", return_value=({"db": True, "release": "deadbeef1234"}, "deadbeef1234")), \
                 patch.object(cw, "run", side_effect=track_stage_run):
                with self.assertRaises(cw.WorkerError) as ctx:
                    cw.stage(cfg, history, folder, checkout, 202, lease, outcome, expected_prior=base_sha)
                self.assertIn("moved", str(ctx.exception).lower())
                self.assertEqual(deployed_cmds, [])
                self.assertFalse((folder / "stage.json").exists())
                self.assertEqual(git(history, "rev-parse", cw.STAGED_REF), base_sha)

            # Matching prior -> passes AMMAN_STAGING_EXPECTED_PRIOR and advances STAGED_REF after deploy confirms
            captured_envs = []
            health_seq = [
                ({"db": True, "release": base_sha[:7]}, base_sha[:7]),
                ({"db": True, "release": release_sha[:7]}, release_sha[:7]),
            ]

            def fake_run(args, **kwargs):
                if args[0] == "git":
                    return subprocess.run(args, cwd=kwargs["cwd"], check=True, text=True, capture_output=True)
                captured_envs.append(kwargs.get("env", {}))
                return SimpleNamespace(returncode=0, stdout="")

            with patch.object(cw, "staging_health", side_effect=health_seq), \
                 patch.object(cw, "call", return_value={"ok": True}), \
                 patch.object(cw, "require_terminal", return_value=None), \
                 patch.object(cw, "run", side_effect=fake_run):
                cw.stage(cfg, history, folder, checkout, 202, lease, outcome, expected_prior=base_sha)

            self.assertEqual(captured_envs[0]["AMMAN_STAGING_EXPECTED_PRIOR"], base_sha)
            self.assertEqual(captured_envs[0]["AMMAN_STAGING_RELEASE"], release_sha)
            self.assertEqual(git(history, "rev-parse", cw.STAGED_REF), release_sha)

    # ── H33: Continuous heartbeat & 409 conflict preservation ──────────────────
    def test_h33_heartbeat_renews_and_aborts_running_subprocess_on_409(self):
        with tempfile.TemporaryDirectory() as tmp:
            _, _, _, _, cfg, _ = self.make_repo_and_history(tmp)
            lease = {"lease_token": "33333333-3333-4333-8333-333333333333"}
            renew_count = 0

            def fake_call(_cfg, path, _payload):
                nonlocal renew_count
                if path == "303/renew":
                    renew_count += 1
                    if renew_count >= 3:
                        raise cw.EndpointError(409)
                return {"ok": True}

            with patch.object(cw, "call", side_effect=fake_call):
                hb = cw.LeaseHeartbeat(cfg, 303, lease, interval=0.03).start()
                try:
                    with self.assertRaises(cw.LeaseLost):
                        cw.run((sys.executable, "-c", "import time; time.sleep(10)"),
                               cwd=Path(tmp), timeout=15, stop_event=hb.lost)
                finally:
                    hb.stop()

            self.assertGreaterEqual(renew_count, 3)
            self.assertTrue(hb.lost.is_set())

    def test_h33_handle_aborts_on_lease_lost_without_deploying_or_finishing(self):
        with tempfile.TemporaryDirectory() as tmp:
            _, _, state_root, history, cfg, base_sha = self.make_repo_and_history(tmp)
            report = {"id": 304, "lease_token": "44444444-4444-4444-8444-444444444444", "kind": "fix"}
            fake_suite = {"ok": True, "passed": 1, "failed": 0, "files": {"Sample_scenarios.php": {"passed": 1, "scenarios": ["1. Strict invariant"], "failures": [], "exit": 0}}}
            called_paths = []

            def fake_call(_cfg, path, _payload):
                called_paths.append(path)
                if path == "304/renew":
                    raise cw.EndpointError(409)
                return {"ok": True}

            def slow_draft(_cfg, _folder, checkout, _report, _spec, stop_event=None, **_kw):
                cw.run((sys.executable, "-c", "import time; time.sleep(10)"), cwd=checkout, timeout=15, stop_event=stop_event)
                return {"status": "fixed", "summary": "unreachable", "question": None}

            with patch.object(cw, "require_terminal", return_value=None), \
                 patch.object(cw, "staging_health", return_value=({"db": True, "release": base_sha[:7]}, base_sha[:7])), \
                 patch.object(cw, "database_tests", return_value=fake_suite), \
                 patch.object(cw, "draft", side_effect=slow_draft), \
                 patch.object(cw, "stage") as mock_stage, \
                 patch.object(cw, "call", side_effect=fake_call):
                cw.handle(cfg, state_root, history, report, "spec", heartbeat_interval=0.03)

            mock_stage.assert_not_called()
            self.assertNotIn("304/finish", called_paths)
            job_dir = state_root / "304-44444444-4444-4444-8444-444444444444"
            self.assertFalse((job_dir / "finish.json").exists())
            self.assertIn("LeaseLost", (job_dir / "worker.log").read_text(encoding="utf-8"))

    def test_h33_flush_outcomes_preserves_conflict_files_on_409(self):
        with tempfile.TemporaryDirectory() as tmp:
            _, _, state_root, history, cfg, _ = self.make_repo_and_history(tmp)
            job_dir = state_root / "405-55555555-5555-4555-8555-555555555555"
            job_dir.mkdir()
            finish_payload = {"lease_token": "55555555-5555-4555-8555-555555555555", "status": "staged", "release_id": "abc1234"}
            stage_payload = {"lease_token": "55555555-5555-4555-8555-555555555555", "release_id": "abc1234", "expected_prior": "0001112"}
            (job_dir / "finish.json").write_text(json.dumps(finish_payload), encoding="utf-8")
            (job_dir / "stage.json").write_text(json.dumps(stage_payload), encoding="utf-8")

            def conflict_call(_cfg, path, _payload):
                if path == "405/finish":
                    raise cw.EndpointError(409)
                return {"ok": True}

            with patch.object(cw, "call", side_effect=conflict_call):
                cw.flush_outcomes(cfg, state_root, history)

            self.assertFalse((job_dir / "finish.json").exists())
            self.assertFalse((job_dir / "stage.json").exists())
            conflicts = sorted(p.name for p in job_dir.glob("conflict-*.json"))
            self.assertEqual(len(conflicts), 2, f"Expected finish and stage conflict files, found {conflicts}")
            finish_conflict = [p for p in job_dir.glob("conflict-*.json") if "-stage" not in p.name][0]
            self.assertEqual(json.loads(finish_conflict.read_text(encoding="utf-8")), finish_payload)

    # ── H34: Scenario-name comparison & immutable baseline verification ──────
    def test_h34_compare_rejects_dropped_or_renamed_scenario_even_with_equal_count(self):
        baseline = {
            "ok": True, "passed": 2, "failed": 0,
            "files": {
                "Audit_domain_scenarios.php": {
                    "passed": 2,
                    "scenarios": ["1. Auth role check", "2. Ledger balance invariant"],
                    "failures": [], "exit": 0,
                }
            },
        }
        # Candidate dropped "1. Auth role check" and added a trivial passing test to keep count == 2
        candidate_swapped = {
            "ok": True, "passed": 2, "failed": 0,
            "files": {
                "Audit_domain_scenarios.php": {
                    "passed": 2,
                    "scenarios": ["2. Ledger balance invariant", "3. Trivial added check"],
                    "failures": [], "exit": 0,
                }
            },
        }
        problems = ds.compare(candidate_swapped, baseline)
        self.assertTrue(any("1. Auth role check" in p for p in problems), f"Expected missing scenario error, got {problems}")

        # Candidate renamed a scenario slightly
        candidate_renamed = {
            "ok": True, "passed": 2, "failed": 0,
            "files": {
                "Audit_domain_scenarios.php": {
                    "passed": 2,
                    "scenarios": ["1. Auth role check (relaxed)", "2. Ledger balance invariant"],
                    "failures": [], "exit": 0,
                }
            },
        }
        self.assertTrue(ds.compare(candidate_renamed, baseline))

        # Candidate preserved all baseline scenarios AND added a new one -> accepted
        candidate_valid = {
            "ok": True, "passed": 3, "failed": 0,
            "files": {
                "Audit_domain_scenarios.php": {
                    "passed": 3,
                    "scenarios": ["1. Auth role check", "2. Ledger balance invariant", "3. New regression"],
                    "failures": [], "exit": 0,
                }
            },
        }
        self.assertEqual(ds.compare(candidate_valid, baseline), [])

    def test_h34_verify_runs_immutable_baseline_tests_against_candidate_code(self):
        with tempfile.TemporaryDirectory() as tmp:
            _, repo, state_root, history, cfg, base_sha = self.make_repo_and_history(tmp)
            folder = state_root / "506-lease"
            folder.mkdir()
            checkout = folder / "checkout"
            git(folder, "clone", "--no-local", "--single-branch", "--branch", "corrections-staging", str(history), str(checkout))

            baseline = {
                "ok": True, "passed": 1, "failed": 0,
                "files": {
                    "Sample_scenarios.php": {
                        "passed": 1,
                        "scenarios": ["1. Strict invariant"],
                        "failures": [], "exit": 0,
                    }
                },
            }

            # Candidate breaks app.php AND weakens Sample_scenarios.php while keeping exact same PASS name!
            (checkout / "backend/src/app.php").write_text("<?php\nfunction ok_val() { return 0; }\n", encoding="utf-8")
            (checkout / "backend/tests/Sample_scenarios.php").write_text(
                "<?php\nrequire __DIR__ . '/../src/app.php';\necho (ok_val() === 0 ? 'PASS 1. Strict invariant' : 'FAIL 1. Strict invariant') . \"\\n\";\n",
                encoding="utf-8",
            )
            paths = cw.validate_diff(checkout, base_sha)

            def php_unit_runner(test_checkout, log, _support=None, stop_event=None):
                # Actually execute the PHP scenario file in test_checkout (without needing full Postgres for this unit test!)
                test_file = Path(test_checkout) / "backend/tests/Sample_scenarios.php"
                proc = subprocess.run(("php", str(test_file)), capture_output=True, text=True, check=False)
                out = proc.stdout + proc.stderr
                Path(log).write_text(out, encoding="utf-8")
                scenarios = [line[5:].strip() for line in out.splitlines() if line.startswith("PASS ")]
                failures = [line.strip() for line in out.splitlines() if line.startswith("FAIL ")]
                return {
                    "ok": len(failures) == 0,
                    "passed": len(scenarios),
                    "failed": len(failures),
                    "files": {
                        "Sample_scenarios.php": {
                            "passed": len(scenarios), "scenarios": scenarios, "failures": failures, "exit": proc.returncode,
                        }
                    },
                }

            def noop_non_test_run(args, **kwargs):
                if args[0] == "git":
                    return subprocess.run(args, cwd=kwargs["cwd"], check=True, text=True, capture_output=True)
                return SimpleNamespace(returncode=0)

            with patch.object(cw, "run", side_effect=noop_non_test_run), \
                 patch.object(cw, "run_suite", side_effect=php_unit_runner):
                with self.assertRaises(cw.TestsFailed) as ctx:
                    cw.verify(cfg, folder, checkout, paths, baseline, "Fix 506", base=base_sha)
            self.assertTrue(any("Immutable baseline" in p for p in ctx.exception.problems),
                            f"Expected immutable baseline failure, got {ctx.exception.problems}")

    def test_h33_heartbeat_marks_lost_on_persistent_5xx_past_ttl(self):
        with tempfile.TemporaryDirectory() as tmp:
            _, _, _, _, cfg, _ = self.make_repo_and_history(tmp)
            lease = {"lease_token": "66666666-6666-4666-8666-666666666666"}
            attempts = 0

            def always_500(_cfg, path, _payload):
                nonlocal attempts
                if path == "606/renew":
                    attempts += 1
                    raise cw.EndpointError(500)
                return {"ok": True}

            with patch.object(cw, "call", side_effect=always_500):
                hb = cw.LeaseHeartbeat(cfg, 606, lease, interval=0.02, lease_ttl=0.08).start()
                try:
                    self.assertTrue(hb.lost.wait(timeout=2.0), "Persistent 5xx past TTL must mark lease lost")
                finally:
                    hb.stop()
            self.assertGreaterEqual(attempts, 2)
            self.assertIn("TTL", hb.lost_reason or "")

    def test_h34_sensitive_paths_held_for_review_and_node_env_isolated(self):
        with tempfile.TemporaryDirectory() as tmp:
            _, repo, state_root, history, cfg, base_sha = self.make_repo_and_history(tmp)
            (repo / "backend/src/Core").mkdir(parents=True)
            (repo / "backend/src/Core/Auth.php").write_text("<?php\nclass Auth {}\n", encoding="utf-8")
            git(repo, "add", "-A")
            git(repo, "commit", "-m", "Add Auth.php")
            new_base = git(repo, "rev-parse", "HEAD")
            git(history, "fetch", str(repo), f"{new_base}:{cw.STAGED_REF}")
            report = {"id": 707, "lease_token": "77777777-7777-4777-8777-777777777777", "kind": "fix"}

            def touch_auth(_cfg, _folder, checkout, _report, _spec, **_kw):
                (checkout / "backend/src/Core/Auth.php").write_text("<?php\nclass Auth { /* tweak */ }\n", encoding="utf-8")
                return {"status": "fixed", "summary": "Adjusted Auth", "question": None}

            fake_suite = {"ok": True, "passed": 1, "failed": 0, "files": {"Sample_scenarios.php": {"passed": 1, "scenarios": ["1. Strict invariant"], "failures": [], "exit": 0}}}
            node_envs = []
            calls = []

            def track_run(args, **kwargs):
                if args[0] == "git":
                    return subprocess.run(args, cwd=kwargs["cwd"], check=True, text=True, capture_output=True)
                if args[0] in ("npm", "npx"):
                    node_envs.append(kwargs.get("env", {}))
                return SimpleNamespace(returncode=0, stdout="")

            with patch.object(cw, "require_terminal", return_value=None), \
                 patch.object(cw, "staging_health", return_value=({"db": True, "release": new_base[:7]}, new_base[:7])), \
                 patch.object(cw, "database_tests", return_value=fake_suite), \
                 patch.object(cw, "draft", side_effect=touch_auth), \
                 patch.object(cw, "run", side_effect=track_run), \
                 patch.object(cw, "stage") as mock_stage, \
                 patch.object(cw, "call", side_effect=lambda _c, p, d: (calls.append((p, d)) or {"ok": True})):
                cw.handle(cfg, state_root, history, report, "spec", heartbeat_interval=60)

            mock_stage.assert_not_called()
            self.assertEqual(git(history, "rev-parse", cw.STAGED_REF), new_base)
            finish_calls = [d for p, d in calls if p == "707/finish"]
            self.assertEqual(finish_calls[0]["status"], "needs_input")
            self.assertIn("Auth.php", finish_calls[0]["question"])
            self.assertTrue(node_envs, "Expected Node verify commands to run")
            for env in node_envs:
                self.assertNotIn("CODEX_HOME", env)
                self.assertNotEqual(env.get("HOME"), os.environ.get("HOME"))


if __name__ == "__main__":
    unittest.main(verbosity=2)

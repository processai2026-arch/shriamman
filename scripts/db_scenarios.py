#!/usr/bin/env python3
"""Run every backend scenario script against a fresh, throwaway PostgreSQL cluster.

The correction worker calls this before any candidate reaches staging. It can also be run by hand:
    python3 scripts/db_scenarios.py /path/to/checkout
"""

import argparse
import base64
import glob
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import subprocess
import tempfile
import time

DEFAULT_SUPPORT = Path.home() / ".local/share/shriamman-test-php"
SCENARIO_TIMEOUT = 300
FAILURE_LINE = re.compile(r"^(FAIL\b|PHP (Fatal|Parse) error|Fatal error|Parse error|Uncaught\b)", re.MULTILINE)
AUTOLOAD_MARKER = "shriamman-test-autoload"


class SuiteError(RuntimeError):
    """The test database or a setup step could not run. Nothing was tested."""


def pg_bin():
    found = sorted(glob.glob("/usr/lib/postgresql/*/bin/initdb"), key=lambda p: int(Path(p).parts[4]))
    if found:
        return Path(found[-1]).parent
    initdb = shutil.which("initdb")
    if initdb:
        return Path(initdb).parent
    raise SuiteError("PostgreSQL server programs (initdb, pg_ctl) are not installed on this computer.")


def php_flags(support):
    def loaded(extension):
        probe = subprocess.run(("php", "-r", f"echo extension_loaded('{extension}') ? 1 : 0;"),
                               capture_output=True, text=True, timeout=15, env=base_env())
        return probe.stdout.strip() == "1"

    flags = []
    if not loaded("SimpleXML"):
        extension = support / "ext/simplexml.so"
        if not extension.is_file():
            raise SuiteError("PHP has no SimpleXML. Install php8.3-xml or put simplexml.so in " + str(support / "ext"))
        flags += ["-d", "extension=" + str(extension)]
    polyfill = None
    if not loaded("mbstring"):
        polyfill = support / "polyfill-mbstring"
        if not (polyfill / "bootstrap.php").is_file():
            raise SuiteError("PHP has no mbstring. Install php8.3-mbstring or put the Symfony mbstring polyfill in "
                             + str(polyfill))
    return flags, polyfill


def ensure_autoload(backend, polyfill):
    """Composer's vendor/ is not in Git, so a fresh checkout gets a small App\\ autoloader."""
    autoload = backend / "vendor/autoload.php"
    if autoload.exists() and AUTOLOAD_MARKER not in autoload.read_text(encoding="utf-8", errors="replace"):
        return
    autoload.parent.mkdir(exist_ok=True)
    lines = ["<?php", f"// {AUTOLOAD_MARKER}: written by scripts/db_scenarios.py for local tests only."]
    if polyfill is not None:
        lines += [f"require_once {json.dumps(str(polyfill / 'Mbstring.php'))};",
                  f"require_once {json.dumps(str(polyfill / 'bootstrap.php'))};"]
    lines += ["spl_autoload_register(static function (string $class): void {",
              "    if (!str_starts_with($class, 'App\\\\')) return;",
              "    $file = dirname(__DIR__) . '/src/' . str_replace('\\\\', '/', substr($class, 4)) . '.php';",
              "    if (is_file($file)) require $file;",
              "});", ""]
    autoload.write_text("\n".join(lines), encoding="utf-8")


def base_env():
    keep = {"HOME", "PATH", "USER", "LOGNAME", "TERM"}
    return {name: value for name, value in os.environ.items() if name in keep} | {"LANG": "C.UTF-8"}


def step(args, *, cwd, env, log, timeout=120, what):
    with log.open("a", encoding="utf-8") as handle:
        handle.write(f"\n$ {what}\n")
        handle.flush()
        try:
            done = subprocess.run(args, cwd=cwd, env=env, stdout=handle, stderr=subprocess.STDOUT,
                                  text=True, timeout=timeout)
        except subprocess.TimeoutExpired as error:
            raise SuiteError(f"{what} did not finish in {timeout} seconds.") from error
    if done.returncode:
        raise SuiteError(f"{what} failed. See {log}.")


def scenario_files(checkout):
    return sorted((checkout / "backend/tests").glob("*_scenarios.php"))


def run_suite(checkout, log, support=DEFAULT_SUPPORT, stop_event=None):
    """Return {"ok", "passed", "failed", "files": {name: {"passed", "scenarios", "failures", "exit"}}}. Raises SuiteError."""
    checkout = Path(checkout).resolve()
    backend = checkout / "backend"
    files = scenario_files(checkout)
    if not files:
        raise SuiteError("The checkout has no backend scenario tests.")
    bin_dir = pg_bin()
    flags, polyfill = php_flags(Path(support))
    ensure_autoload(backend, polyfill)
    log = Path(log)
    log.write_text("", encoding="utf-8")
    # A short private path keeps the socket under the 107-byte Unix limit.
    work = Path(tempfile.mkdtemp(prefix="amman-db-"))
    data, socket_dir, storage, isolated_home = work / "pg", work / "s", work / "storage", work / "home"
    socket_dir.mkdir()
    storage.mkdir()
    isolated_home.mkdir(mode=0o700)
    started = False
    pg_env = base_env()
    try:
        step((str(bin_dir / "initdb"), "-A", "trust", "-U", "amman", "-D", str(data), "--no-locale",
              "--encoding=UTF8", "--no-sync"), cwd=work, env=pg_env, log=log, what="initdb")
        # No TCP listener: only this user's private socket directory can reach the throwaway server.
        step((str(bin_dir / "pg_ctl"), "-D", str(data), "-l", str(work / "postgres.log"), "-w", "-t", "60", "-o",
              f"-k {socket_dir} -h '' -c fsync=off -c synchronous_commit=off -c full_page_writes=off", "start"),
             cwd=work, env=pg_env, log=log, what="start PostgreSQL")
        started = True
        step((str(bin_dir / "createdb"), "-h", str(socket_dir), "-U", "amman", "amman_test"),
             cwd=work, env=pg_env, log=log, what="create database")
        step((str(bin_dir / "psql"), "-h", str(socket_dir), "-U", "amman", "-d", "amman_test", "-v", "ON_ERROR_STOP=1",
              "-qc", "CREATE ROLE amman_ai_ro LOGIN"), cwd=work, env=pg_env, log=log, what="create read-only role")
        env = base_env() | {
            "HOME": str(isolated_home),
            "APP_ENV": "development", "DB_HOST": str(socket_dir), "DB_PORT": "5432", "DB_NAME": "amman_test",
            "DB_USER": "amman", "DB_PASSWORD": "", "DB_AI_RO_USER": "amman_ai_ro", "DB_AI_RO_PASSWORD": "",
            "STORAGE_DIR": str(storage), "JWT_SECRET": secrets.token_hex(32),
            "APP_ENC_KEY": base64.b64encode(secrets.token_bytes(32)).decode(),
        }
        php = ("php", *flags)
        step((*php, "scripts/migrate.php"), cwd=backend, env=env, log=log, what="apply migrations")
        step((*php, "scripts/seed_dev.php"), cwd=backend, env=env, log=log, what="seed test logins")
        results = {}
        for path in files:
            if stop_event is not None and stop_event.is_set():
                raise SuiteError("Test suite aborted after lease loss.")
            with log.open("a", encoding="utf-8") as handle:
                handle.write(f"\n$ {path.name}\n")
            try:
                if stop_event is None:
                    done = subprocess.run((*php, str(path)), cwd=backend, env=env, capture_output=True, text=True,
                                          timeout=SCENARIO_TIMEOUT)
                    output, code = done.stdout + done.stderr, done.returncode
                else:
                    proc = subprocess.Popen((*php, str(path)), cwd=backend, env=env,
                                            stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
                    deadline = time.monotonic() + SCENARIO_TIMEOUT
                    while True:
                        if stop_event.is_set():
                            proc.terminate()
                            try:
                                proc.wait(timeout=5)
                            except subprocess.TimeoutExpired:
                                proc.kill()
                                proc.wait()
                            raise SuiteError("Test suite aborted after lease loss.")
                        remaining = deadline - time.monotonic()
                        if remaining <= 0:
                            proc.terminate()
                            try:
                                proc.wait(timeout=5)
                            except subprocess.TimeoutExpired:
                                proc.kill()
                                proc.wait()
                            partial = proc.stdout.read() if proc.stdout else ""
                            raise subprocess.TimeoutExpired((*php, str(path)), SCENARIO_TIMEOUT, output=partial)
                        try:
                            code = proc.wait(timeout=min(0.25, remaining))
                            output = proc.stdout.read() if proc.stdout else ""
                            break
                        except subprocess.TimeoutExpired:
                            continue
            except subprocess.TimeoutExpired as error:
                output = ((error.stdout or b"").decode(errors="replace") if isinstance(error.stdout, bytes)
                          else (error.stdout or ""))
                output += f"\nFAIL {path.name} did not finish in {SCENARIO_TIMEOUT} seconds\n"
                code = -1
            with log.open("a", encoding="utf-8") as handle:
                handle.write(output)
            scenarios = []
            for raw_line in output.splitlines():
                match = re.match(r"^PASS(?:\s+(.*))?$", raw_line.strip())
                if match:
                    scenario_name = (match.group(1) or "").strip()
                    scenarios.append(scenario_name if scenario_name else f"<unnamed #{len(scenarios) + 1}>")
            passed = len(scenarios)
            failures = [line.strip() for line in output.splitlines() if FAILURE_LINE.match(line.strip())]
            if code and not failures:
                tail = [line.strip() for line in output.strip().splitlines()[-3:] if line.strip()]
                failures = [f"{path.name} exited with code {code}"] + tail
            if not passed and not failures:
                failures = [f"{path.name} reported no passing scenario"]
            results[path.name] = {"passed": passed, "scenarios": scenarios, "failures": failures, "exit": code}
        passed = sum(r["passed"] for r in results.values())
        failed = sum(1 for r in results.values() if r["failures"])
        return {"ok": failed == 0, "passed": passed, "failed": failed, "files": results}
    finally:
        if started:
            subprocess.run((str(bin_dir / "pg_ctl"), "-D", str(data), "-m", "immediate", "-w", "stop"),
                           env=pg_env, capture_output=True, timeout=60)
        shutil.rmtree(work, ignore_errors=True)


def compare(result, baseline):
    """Problems that make a candidate unacceptable, given the suite result and an optional baseline."""
    problems = []
    for name, entry in result["files"].items():
        for line in entry["failures"][:6]:
            problems.append(f"{name}: {line}")
    if baseline:
        for name, entry in baseline["files"].items():
            mine = result["files"].get(name)
            if mine is None:
                problems.append(f"{name} was removed; the base release had {entry['passed']} passing scenarios.")
                continue
            base_scenarios = entry.get("scenarios")
            if base_scenarios is not None:
                remaining = list(mine.get("scenarios") or [])
                missing = []
                for sc in base_scenarios:
                    if sc in remaining:
                        remaining.remove(sc)
                    else:
                        missing.append(sc)
                if missing:
                    preview = ", ".join(missing[:3]) + (f" (+{len(missing) - 3} more)" if len(missing) > 3 else "")
                    problems.append(f"{name} dropped, renamed, or skipped baseline scenarios: {preview}.")
            if mine["passed"] < entry["passed"]:
                problems.append(f"{name} ran {mine['passed']} passing scenarios; the base release had {entry['passed']}.")
    return problems


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("checkout", type=Path, help="Project checkout with backend/ and database/")
    parser.add_argument("--log", type=Path, help="Full output log (default: a file in the system temp folder)")
    parser.add_argument("--support", type=Path, default=DEFAULT_SUPPORT, help="Folder with PHP test fallbacks")
    cfg = parser.parse_args()
    log = cfg.log or Path(tempfile.mkstemp(prefix="amman-scenarios-", suffix=".log")[1])
    try:
        result = run_suite(cfg.checkout, log, cfg.support)
    except SuiteError as error:
        raise SystemExit(f"Database tests could not run: {error}")
    for name, entry in result["files"].items():
        print(f"{'ok  ' if not entry['failures'] else 'FAIL'} {name}: {entry['passed']} passed")
        for line in entry["failures"]:
            print("     " + line)
    print(f"\n{result['passed']} scenarios passed, {result['failed']} files failed. Log: {log}")
    return 0 if result["ok"] else 1


if __name__ == "__main__":
    raise SystemExit(main())

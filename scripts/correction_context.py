"""Carry one explicitly selected Codex conversation through sequential account switches."""

import hashlib
import json
import os
from pathlib import Path
import tempfile
import time


class ContextError(RuntimeError):
    pass


def rollout_path(home, session, relative=None):
    sessions = home / "sessions"
    matches = list(sessions.glob(f"*/*/*/rollout-*-{session}.jsonl"))
    if len(matches) > 1:
        raise ContextError(f"Multiple saved files exist for this conversation in {home.name}.")
    if matches:
        path = matches[0]
        if not path.is_file() or path.resolve() != path:
            raise ContextError(f"The conversation file in {home.name} must be a regular local file.")
        return path
    if relative is not None:
        path = sessions / relative
        if path.resolve() != path:
            raise ContextError(f"The conversation path in {home.name} must be local.")
        return path
    raise ContextError(f"The saved project conversation is missing in {home.name}.")


def read_rollout(path, session):
    for _ in range(3):
        before = path.stat()
        content = path.read_bytes()
        after = path.stat()
        if (before.st_ino, before.st_size, before.st_mtime_ns) == (
                after.st_ino, after.st_size, after.st_mtime_ns) and content.endswith(b"\n"):
            metadata = json.loads(content.split(b"\n", 1)[0])
            if metadata.get("type") != "session_meta" or metadata.get("payload", {}).get("id") != session:
                raise ContextError(f"The saved file does not match conversation {session}.")
            return content
        time.sleep(0.1)
    raise ContextError("The conversation is still being saved. Close its other window before switching accounts.")


def write_private(path, content):
    path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
    fd, name = tempfile.mkstemp(dir=path.parent, prefix=f".{path.name}.")
    temporary = Path(name)
    try:
        with os.fdopen(fd, "wb") as handle:
            handle.write(content)
            handle.flush()
            os.fsync(handle.fileno())
        temporary.replace(path)
    finally:
        temporary.unlink(missing_ok=True)


def prepare_context(root, session, selected_home, initial_home):
    state_path = root / f"conversation-{session}.json"
    state = json.loads(state_path.read_text(encoding="utf-8")) if state_path.exists() else {
        "active_home": str(initial_home), "previous_versions": {},
    }
    active_home = Path(state["active_home"])
    source = rollout_path(active_home, session)
    if selected_home == active_home:
        return

    source_bytes = read_rollout(source, session)
    relative = source.relative_to(active_home / "sessions")
    target = rollout_path(selected_home, session, relative)
    versions = state["previous_versions"]
    if target.exists():
        target_bytes = read_rollout(target, session)
        target_version = hashlib.sha256(target_bytes).hexdigest()
        if target_bytes != source_bytes:
            if str(selected_home) in versions and target_version != versions[str(selected_home)]:
                raise ContextError(
                    f"The conversation in {selected_home.name} changed outside the correction launcher. "
                    "Both histories are saved. Continue in the last launcher account before reconciling them."
                )
            if not source_bytes.startswith(target_bytes):
                backup = root / "conversation-backups" / f"{session}-{target_version}.jsonl"
                if not backup.exists():
                    write_private(backup, target_bytes)

    write_private(target, source_bytes)
    versions[str(active_home)] = hashlib.sha256(source_bytes).hexdigest()
    state["active_home"] = str(selected_home)
    write_private(state_path, json.dumps(state).encode())

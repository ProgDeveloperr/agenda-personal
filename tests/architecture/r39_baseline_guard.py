#!/usr/bin/env python3
"""Guardián temporal: impide cambios de runtime en fase R39-D."""
from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
BASE = "0ea82b7283b5d2a19c34391a6985d2c57f158a2f"
BRANCH = "refactor/r39-architecture"

def git(*args):
    result = subprocess.run(
        ["git", "-C", str(ROOT), *args],
        capture_output=True,
        text=True,
        timeout=20,
        check=True
    )
    return result.stdout.strip()

def fail(reason):
    print("R39_BASELINE_GUARD=FAIL")
    print("REASON=" + reason)
    sys.exit(1)

if git("branch", "--show-current") != BRANCH:
    fail("WRONG_BRANCH")

if git("cat-file", "-t", BASE) != "commit":
    fail("BASE_COMMIT_MISSING")

ancestor = subprocess.run(
    ["git", "-C", str(ROOT),
     "merge-base", "--is-ancestor", BASE, "HEAD"],
    capture_output=True
)

if ancestor.returncode != 0:
    fail("BASE_NOT_ANCESTOR")

directories = ("app", "public", "database")

changed = git(
    "diff", "--name-only", BASE, "--", *directories
)

untracked = git(
    "ls-files", "--others", "--exclude-standard",
    "--", *directories
)

if changed:
    fail("RUNTIME_TRACKED_FILES_CHANGED")

if untracked:
    fail("RUNTIME_UNTRACKED_FILES_PRESENT")

print("R39_BASELINE_BRANCH=PASS")
print("R39_BASELINE_ANCESTOR=PASS")
print("APP_RUNTIME_CHANGES=0")
print("PUBLIC_RUNTIME_CHANGES=0")
print("DATABASE_RUNTIME_CHANGES=0")
print("R39_BASELINE_GUARD=PASS_RUNTIME_UNCHANGED")

#!/usr/bin/env python3
"""R39 guard: unchanged runtime or exact Materias pilot extraction."""
from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
BASE = "0ea82b7283b5d2a19c34391a6985d2c57f158a2f"
BRANCH = "refactor/r39-architecture"

OLD = "app/materias_repository.php"
MODULE = "app/Modules/Materias/Repository.php"

ALLOWED = {OLD, MODULE}

def run(*args):
    result = subprocess.run(
        ["git", "-C", str(ROOT), *args],
        capture_output=True,
        check=True
    )
    return result.stdout

def fail(reason):
    print("R39_BASELINE_GUARD=FAIL")
    print("REASON=" + reason)
    sys.exit(1)

try:
    branch = run("branch", "--show-current").decode().strip()

    if branch != BRANCH:
        fail("WRONG_BRANCH")

    if run("cat-file", "-t", BASE).strip() != b"commit":
        fail("BASE_COMMIT_MISSING")

    ancestor = subprocess.run(
        ["git", "-C", str(ROOT),
         "merge-base", "--is-ancestor", BASE, "HEAD"],
        capture_output=True
    )

    if ancestor.returncode != 0:
        fail("BASE_NOT_ANCESTOR")

    changed = set(
        run(
            "diff", "--no-renames", "--name-only",
            BASE, "--", "app", "public", "database"
        ).decode().splitlines()
    )

    untracked = set(
        run(
            "ls-files", "--others", "--exclude-standard",
            "--", "app", "public", "database"
        ).decode().splitlines()
    )

    paths = changed | untracked

    if not paths:
        print("R39_BASELINE_BRANCH=PASS")
        print("R39_BASELINE_ANCESTOR=PASS")
        print("RUNTIME_CHANGED_FILES=0")
        print("R39_BASELINE_GUARD=PASS_RUNTIME_UNCHANGED")
        sys.exit(0)

    if paths != ALLOWED:
        fail("UNAPPROVED_RUNTIME_PATHS")

    old_file = ROOT / OLD
    module_file = ROOT / MODULE

    if (
        not old_file.is_file()
        or not module_file.is_file()
        or old_file.is_symlink()
        or module_file.is_symlink()
        or module_file.parent.is_symlink()
    ):
        fail("INVALID_MODULE_PATHS")

    original = run("show", BASE + ":" + OLD)

    old_import = (
        b"require_once __DIR__ . '/database.php';"
    )

    new_import = (
        b"require_once dirname(__DIR__, 2)"
        b" . '/database.php';"
    )

    if original.count(old_import) != 1:
        fail("ORIGINAL_IMPORT_UNEXPECTED")

    expected_module = original.replace(
        old_import, new_import, 1
    )

    expected_wrapper = (
        b"<?php\n"
        b"\n"
        b"declare(strict_types=1);\n"
        b"\n"
        b"require_once __DIR__"
        b" . '/Modules/Materias/Repository.php';\n"
    )

    if module_file.read_bytes() != expected_module:
        fail("MODULE_IMPLEMENTATION_CHANGED")

    if old_file.read_bytes() != expected_wrapper:
        fail("COMPATIBILITY_WRAPPER_CHANGED")

    print("R39_BASELINE_BRANCH=PASS")
    print("R39_BASELINE_ANCESTOR=PASS")
    print("RUNTIME_CHANGED_FILES=2")
    print("ALLOWED_RUNTIME_PATHS=EXACT")
    print("ORIGINAL_FUNCTION_BODIES=PRESERVED")
    print("SQL_LOGIC_MODIFIED=NO")
    print("R39_BASELINE_GUARD=PASS_SCOPED_MATERIAS_EXTRACTION")

except (OSError, subprocess.CalledProcessError) as error:
    fail(type(error).__name__)

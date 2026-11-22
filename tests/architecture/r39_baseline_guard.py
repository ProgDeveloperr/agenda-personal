#!/usr/bin/env python3
"""R39 exact guard for Materias repository and service extraction."""

from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
BASE = "0ea82b7283b5d2a19c34391a6985d2c57f158a2f"
BRANCH = "refactor/r39-architecture"

LEGACY = "app/materias_repository.php"
REPOSITORY = "app/Modules/Materias/Repository.php"
SERVICE = "app/Modules/Materias/Service.php"

ALLOWED = {LEGACY, REPOSITORY, SERVICE}


def fail(reason):
    print("R39_BASELINE_GUARD=FAIL")
    print("REASON=" + reason)
    sys.exit(1)


def git(*arguments):
    result = subprocess.run(
        ["git", "-C", str(ROOT), *arguments],
        capture_output=True,
    )

    if result.returncode != 0:
        fail("GIT_COMMAND_FAILED")

    return result.stdout


try:
    branch = git("branch", "--show-current").decode().strip()

    if branch != BRANCH:
        fail("WRONG_BRANCH")

    ancestor = subprocess.run(
        [
            "git", "-C", str(ROOT),
            "merge-base", "--is-ancestor", BASE, "HEAD",
        ],
        capture_output=True,
    )

    if ancestor.returncode != 0:
        fail("BASE_NOT_ANCESTOR")

    changed = set(
        git(
            "diff", "--no-renames", "--name-only",
            BASE, "--", "app", "public", "database",
        ).decode().splitlines()
    )

    untracked = set(
        git(
            "ls-files", "--others", "--exclude-standard",
            "--", "app", "public", "database",
        ).decode().splitlines()
    )

    if changed | untracked != ALLOWED:
        fail("UNAPPROVED_RUNTIME_PATHS")

    for relative in ALLOWED:
        path = ROOT / relative

        if not path.is_file() or path.is_symlink():
            fail("INVALID_RUNTIME_FILE")

    for relative in (
        "app/Modules",
        "app/Modules/Materias",
    ):
        path = ROOT / relative

        if not path.is_dir() or path.is_symlink():
            fail("INVALID_MODULE_DIRECTORY")

    original = git("show", BASE + ":" + LEGACY)

    old_import = b"require_once __DIR__ . '/database.php';"
    new_import = (
        b"require_once dirname(__DIR__, 2)"
        b" . '/database.php';"
    )

    marker = (
        b"// ARK3360_R36H_MATERIA_DELETE_REPOSITORY\n"
    )

    old_signature = (
        b"function eliminarMateriaSeguraR36H"
        b"(int $userId, int $id): array\n"
    )

    new_signature = (
        b"function materiasEliminarSeguraR39"
        b"(int $userId, int $id): array\n"
    )

    if original.count(old_import) != 1:
        fail("ORIGINAL_IMPORT_CHANGED")

    original_module = original.replace(
        old_import, new_import, 1
    )

    if original_module.count(marker) != 1:
        fail("FUNCTION_MARKER_CHANGED")

    prefix, _, implementation = original_module.partition(
        marker
    )

    if not implementation.startswith(old_signature):
        fail("FUNCTION_SIGNATURE_CHANGED")

    if implementation.count(old_signature) != 1:
        fail("DUPLICATE_FUNCTION_SIGNATURE")

    expected_legacy = (
        b"<?php\n\n"
        b"declare(strict_types=1);\n\n"
        b"require_once __DIR__"
        b" . '/Modules/Materias/Repository.php';\n"
    )

    expected_repository = (
        prefix.rstrip(b"\n")
        + b"\n\n"
        + b"require_once __DIR__ . '/Service.php';\n\n"
        + b"function eliminarMateriaSeguraR36H"
          b"(int $userId, int $id): array\n"
        + b"{\n"
        + b"    return materiasEliminarSeguraR39"
          b"($userId, $id);\n"
        + b"}\n"
    )

    expected_service = (
        b"<?php\n\n"
        b"declare(strict_types=1);\n\n"
        b"require_once dirname(__DIR__, 2)"
        b" . '/database.php';\n\n"
        + marker
        + implementation.replace(
            old_signature, new_signature, 1
        )
    )

    expectations = {
        LEGACY: expected_legacy,
        REPOSITORY: expected_repository,
        SERVICE: expected_service,
    }

    for relative, expected in expectations.items():
        if (ROOT / relative).read_bytes() != expected:
            fail("RUNTIME_CONTENT_MISMATCH")

    print("R39_BASELINE_BRANCH=PASS")
    print("R39_BASELINE_ANCESTOR=PASS")
    print("RUNTIME_CHANGED_FILES=3")
    print("ALLOWED_RUNTIME_PATHS=EXACT")
    print("PUBLIC_FUNCTION_SIGNATURE=PRESERVED")
    print("SERVICE_FUNCTION_BODY=PRESERVED")
    print("SQL_IMPLEMENTATION_MODIFIED=NO")
    print("R39_BASELINE_GUARD=PASS_SCOPED_MATERIAS_SERVICE")

except (OSError, subprocess.CalledProcessError):
    fail("GUARD_EXECUTION_ERROR")

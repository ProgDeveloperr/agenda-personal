#!/usr/bin/env python3
"""R39: exact runtime guard for injected Materias service."""

from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
BASE = "0ea82b7283b5d2a19c34391a6985d2c57f158a2f"
BRANCH = "refactor/r39-architecture"

LEGACY = "app/materias_repository.php"
REPO = "app/Modules/Materias/Repository.php"
SERVICE = "app/Modules/Materias/Service.php"
ALLOWED = {LEGACY, REPO, SERVICE}


def fail(reason):
    print("R39_BASELINE_GUARD=FAIL")
    print("REASON=" + reason)
    sys.exit(1)


def git(*args):
    p = subprocess.run(
        ["git", "-C", str(ROOT), *args],
        capture_output=True,
    )
    if p.returncode:
        fail("GIT_COMMAND_FAILED")
    return p.stdout


try:
    if git("branch", "--show-current").decode().strip() != BRANCH:
        fail("WRONG_BRANCH")

    p = subprocess.run(
        [
            "git", "-C", str(ROOT),
            "merge-base", "--is-ancestor", BASE, "HEAD",
        ],
        capture_output=True,
    )

    if p.returncode:
        fail("BASE_NOT_ANCESTOR")

    changed = set(
        git(
            "diff", "--no-renames", "--name-only",
            BASE, "--", "app", "public", "database"
        ).decode().splitlines()
    )

    untracked = set(
        git(
            "ls-files", "--others", "--exclude-standard",
            "--", "app", "public", "database"
        ).decode().splitlines()
    )

    if changed | untracked != ALLOWED:
        fail("UNAPPROVED_RUNTIME_PATHS")

    for path in ALLOWED:
        target = ROOT / path
        if not target.is_file() or target.is_symlink():
            fail("INVALID_RUNTIME_FILE")

    for directory in ("app/Modules", "app/Modules/Materias"):
        target = ROOT / directory
        if not target.is_dir() or target.is_symlink():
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

    public_sig = (
        b"function eliminarMateriaSeguraR36H"
        b"(int $userId, int $id): array\n"
    )

    internal_sig = (
        b"function materiasEliminarSeguraR39"
        b"(int $userId, int $id): array\n"
    )

    injected_sig = (
        b"function materiasEliminarSeguraR39"
        b"(int $userId, int $id, callable $pdoProvider): array\n"
    )

    if original.count(old_import) != 1:
        fail("BASE_IMPORT_MISMATCH")

    module_source = original.replace(
        old_import, new_import, 1
    )

    if module_source.count(marker) != 1:
        fail("BASE_MARKER_MISMATCH")

    prefix, _, implementation = module_source.partition(
        marker
    )

    if not implementation.startswith(public_sig):
        fail("BASE_FUNCTION_MISMATCH")

    if implementation.count(b"    $pdo = db();\n") != 1:
        fail("BASE_CONNECTION_CALL_MISMATCH")

    old_call = b"return materiasEliminarSeguraR39($userId, $id);"
    new_call = (
        b"return materiasEliminarSeguraR39"
        b"($userId, $id, 'db');"
    )

    expected_legacy = (
        b"<?php\n\n"
        b"declare(strict_types=1);\n\n"
        b"require_once __DIR__"
        b" . '/Modules/Materias/Repository.php';\n"
    )

    expected_repo = (
        prefix.rstrip(b"\n")
        + b"\n\n"
        + b"require_once __DIR__ . '/Service.php';\n\n"
        + public_sig
        + b"{\n"
        + b"    " + new_call + b"\n"
        + b"}\n"
    )

    expected_service = (
        b"<?php\n\n"
        b"declare(strict_types=1);\n\n"
        + marker
        + implementation
        .replace(public_sig, injected_sig, 1)
        .replace(
            b"    $pdo = db();\n",
            b"    $pdo = $pdoProvider();\n",
            1
        )
    )

    expected = {
        LEGACY: expected_legacy,
        REPO: expected_repo,
        SERVICE: expected_service,
    }

    for relative, content in expected.items():
        if (ROOT / relative).read_bytes() != content:
            fail("RUNTIME_CONTENT_MISMATCH")

    print("R39_BASELINE_BRANCH=PASS")
    print("R39_BASELINE_ANCESTOR=PASS")
    print("RUNTIME_CHANGED_FILES=3")
    print("ALLOWED_RUNTIME_PATHS=EXACT")
    print("PUBLIC_FUNCTION_SIGNATURE=PRESERVED")
    print("SERVICE_PDO_PROVIDER=EXPLICIT")
    print("ORIGINAL_SQL_AND_TRANSACTION_RULES=PRESERVED")
    print("R39_BASELINE_GUARD=PASS_SCOPED_MATERIAS_DI")

except OSError:
    fail("FILESYSTEM_ERROR")

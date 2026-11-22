#!/usr/bin/env python3
"""R39: exact guard for Materias policy extraction."""

from pathlib import Path
import hashlib
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
BASE = "588db64"
BRANCH = "refactor/r39-architecture"

SERVICE = "app/Modules/Materias/Service.php"
POLICY = "app/Modules/Materias/DeletionPolicy.php"
ALLOWED = {SERVICE, POLICY}

POLICY_SHA256 = "768fb40684a5c8980daa915ac0df1d7a97822a5e4d190f5a56835e2872dd3fcc"


def fail(reason):
    print("R39_BASELINE_GUARD=FAIL")
    print("REASON=" + reason)
    sys.exit(1)


def git(*args):
    result = subprocess.run(
        ["git", "-C", str(ROOT), *args],
        capture_output=True,
    )

    if result.returncode:
        fail("GIT_COMMAND_FAILED")

    return result.stdout


try:
    if git("branch", "--show-current").decode().strip() != BRANCH:
        fail("WRONG_BRANCH")

    result = subprocess.run(
        [
            "git", "-C", str(ROOT),
            "merge-base", "--is-ancestor",
            BASE, "HEAD",
        ],
        capture_output=True,
    )

    if result.returncode:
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
            fail("INVALID_RUNTIME_PATH")

    old_service = git("show", BASE + ":" + SERVICE)

    header = b"declare(strict_types=1);\n\n"

    injection = (
        b"declare(strict_types=1);\n\n"
        b"require_once __DIR__ . '/DeletionPolicy.php';\n\n"
    )

    if old_service.count(header) != 1:
        fail("SERVICE_HEADER_CHANGED")

    expected = old_service.replace(header, injection, 1)

    pairs = [
        (
            """    if ($userId <= 0 || $id <= 0) {
        throw new InvalidArgumentException('Identificador inválido.');
    }""",
            """    \\Agenda\\Modules\\Materias\\DeletionPolicy::assertIdentifiers($userId, $id);""",
        ),
        (
            """            if ((int) $cruce->fetchColumn() !== 0) {
                throw new RuntimeException(
                    'Se detectaron referencias de otros usuarios. '
                    . 'El borrado fue bloqueado por seguridad.'
                );
            }""",
            """            \\Agenda\\Modules\\Materias\\DeletionPolicy::assertNoCrossTenantReferences(
                (int) $cruce->fetchColumn()
            );""",
        ),
        (
            """        if ($eventos > 0) {
            throw new InvalidArgumentException(
                'No se puede eliminar esta materia: tiene ' . $eventos
                . ' evento(s) académico(s) asociado(s). '
                . 'Eliminá primero esos eventos desde Agenda, '
                . 'o conservá la materia desactivada.'
            );
        }""",
            """        \\Agenda\\Modules\\Materias\\DeletionPolicy::assertNoLinkedEvents($eventos);""",
        ),
    ]

    for old, new in pairs:
        old_bytes = old.encode("utf-8")
        if expected.count(old_bytes) != 1:
            fail("SOURCE_RULE_CHANGED")
        expected = expected.replace(
            old_bytes, new.encode("utf-8"), 1
        )

    if (ROOT / SERVICE).read_bytes() != expected:
        fail("SERVICE_NOT_EXACT_EXTRACTION")

    actual_policy_sha = hashlib.sha256(
        (ROOT / POLICY).read_bytes()
    ).hexdigest()

    if actual_policy_sha != POLICY_SHA256:
        fail("POLICY_CONTENT_CHANGED")

    print("R39_BASELINE_BRANCH=PASS")
    print("R39_BASELINE_ANCESTOR=PASS")
    print("RUNTIME_CHANGED_FROM_F5=2")
    print("APPROVED_PATHS=EXACT")
    print("SQL_AND_TRANSACTIONS=PRESERVED")
    print("POLICY_CONTENT=VERIFIED")
    print("R39_BASELINE_GUARD=PASS_SCOPED_MATERIAS_POLICY")

except OSError:
    fail("FILESYSTEM_ERROR")

#!/usr/bin/env python3
"""R39: exact guard for Materias policy extraction."""

from pathlib import Path
import hashlib
import subprocess
import hashlib
import sys

ROOT = Path(__file__).resolve().parents[2]
BASE = "588db64"
BRANCH = "refactor/r39-architecture"

SERVICE = "app/Modules/Materias/Service.php"
POLICY = "app/Modules/Materias/DeletionPolicy.php"
TAREAS_LEGACY = "app/tareas_repository.php"
TAREAS_MODULE = "app/Modules/Tareas/Repository.php"
TAREAS_SERVICE = "app/Modules/Tareas/Service.php"
TAREAS_POLICY = "app/Modules/Tareas/DeletionPolicy.php"

ALLOWED = {
    "public/tareas.php",
    SERVICE,
    POLICY,
    TAREAS_LEGACY,
    TAREAS_MODULE,
    TAREAS_SERVICE,
    TAREAS_POLICY,
}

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
    if git("branch", "--show-current").decode().strip() not in (BRANCH, "main"):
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


    # R39-G2: exact Tareas extraction.
    # Existing Materias checks remain unchanged.

    original_tareas = git(
        "show",
        "1e500a4:app/tareas_repository.php"
    )

    old_import = (
        b"require_once __DIR__ . '/database.php';"
    )

    new_import = (
        b"require_once dirname(__DIR__, 2)"
        b" . '/database.php';"
    )

    if original_tareas.count(old_import) != 1:
        fail("TAREAS_IMPORT_MISMATCH")

    if original_tareas.count(b"__DIR__") != 1:
        fail("TAREAS_OTHER_PATH_DEPENDENCY")

    if b"__FILE__" in original_tareas:
        fail("TAREAS_FILE_PATH_DEPENDENCY")

    expected_tareas_module = original_tareas.replace(
        old_import,
        new_import,
        1
    )

    expected_tareas_wrapper = (
        b"<?php\n\n"
        b"declare(strict_types=1);\n\n"
        b"require_once __DIR__"
        b" . '/Modules/Tareas/Repository.php';\n"
    )

    tareas_directory = ROOT / "app/Modules/Tareas"

    if (
        not tareas_directory.is_dir()
        or tareas_directory.is_symlink()
    ):
        fail("INVALID_TAREAS_DIRECTORY")

    if (
        (ROOT / TAREAS_LEGACY).read_bytes()
        != expected_tareas_wrapper
    ):
        fail("TAREAS_WRAPPER_CHANGED")


    # R39-G3: reconstruct the exact deletion service
    # from the original G1 function implementation.

    deletion_marker = (
        b"// ARK3360_R36F_TASK_DELETE_PILOT_REPOSITORY\n"
    )

    public_signature = (
        b"function eliminarTareaIndividualR36F"
        b"(int $userId, int $id): void\n"
    )

    internal_signature = (
        b"function tareasEliminarIndividualR39"
        b"(int $userId, int $id): void\n"
    )

    if expected_tareas_module.count(deletion_marker) != 1:
        fail("TAREAS_DELETE_MARKER_CHANGED")

    prefix, _, implementation = (
        expected_tareas_module.partition(deletion_marker)
    )

    if not implementation.startswith(public_signature):
        fail("TAREAS_DELETE_SIGNATURE_CHANGED")

    if implementation.count(public_signature) != 1:
        fail("TAREAS_DELETE_SIGNATURE_NOT_UNIQUE")

    if not implementation.endswith(b"}\n"):
        fail("TAREAS_DELETE_BODY_END_CHANGED")

    expected_tareas_service = (
        b"<?php\n\n"
        b"declare(strict_types=1);\n\n"
        + new_import + b"\n\n"
        + deletion_marker
        + implementation.replace(
            public_signature,
            internal_signature,
            1
        )
    )

    expected_tareas_module = (
        prefix.rstrip(b"\n")
        + b"\n\n"
        + b"require_once __DIR__ . '/Service.php';\n\n"
        + public_signature
        + b"{\n"
        + b"    tareasEliminarIndividualR39($userId, $id);\n"
        + b"}\n"
    )

    # R39-H4E: verify exactly the approved extraction.
    # The original baseline and earlier checks remain intact.
    import hashlib

    original_controller = git(
        "show", BASE + ":public/tareas.php"
    )

    stats_start = b"$stmtStats =\n    db()->prepare("
    stats_end = b"\n\n$totalTareas ="

    if (
        original_controller.count(stats_start) != 1
        or original_controller.count(stats_end) != 1
    ):
        fail("TAREAS_STATS_BASELINE_CHANGED")

    source_start = original_controller.index(stats_start)
    source_end = original_controller.index(
        stats_end, source_start
    )

    original_stats = original_controller[
        source_start:source_end
    ]

    if (
        hashlib.sha256(original_stats).hexdigest()
        != "32042eeed1e7dd6388209a21f784444c9ae2784833e9b28f0fa3bd82305dc94a"
    ):
        fail("TAREAS_STATS_SQL_CHANGED")

    helper_body = (
        original_stats
        .replace(b"$tenantUserId", b"$userId")
        .replace(b"$hoySql", b"$hoy")
    )

    helper_lines = helper_body.splitlines(keepends=True)

    helper_indented = b"".join(
        b"    " + line if line.strip() else line
        for line in helper_lines
    )

    expected_helper = (
        b"function obtenerEstadisticasTareas("
        b"int $userId, string $hoy): array\n"
        b"{\n"
        + helper_indented
        + b"\n\n    return $stats;\n"
        b"}\n"
    )

    service_anchor_h4e = (
        b"require_once __DIR__ . '/Service.php';"
    )

    if expected_tareas_module.count(service_anchor_h4e) != 1:
        fail("TAREAS_STATS_REPOSITORY_ANCHOR_CHANGED")

    expected_tareas_module = expected_tareas_module.replace(
        service_anchor_h4e,
        expected_helper + b"\n\n" + service_anchor_h4e,
        1,
    )

    expected_controller = original_controller.replace(
        original_stats,
        b"$stats =\n"
        b"    obtenerEstadisticasTareas("
        b"$tenantUserId, $hoySql);",
        1,
    )

    if (
        (ROOT / "public/tareas.php").read_bytes()
        != expected_controller
    ):
        fail("TAREAS_STATS_CONTROLLER_CHANGED")

    if (
        (ROOT / TAREAS_MODULE).read_bytes()
        != expected_tareas_module
    ):
        fail("TAREAS_IMPLEMENTATION_CHANGED")


    # R39-G4: reconstruct the original service from
    # the G3 guard, then apply only approved replacements.

    if expected_tareas_service != git(
        "show",
        "a22d05d:app/Modules/Tareas/Service.php"
    ):
        fail("G3_SERVICE_BASELINE_DRIFT")

    if expected_tareas_service.count(b'declare(strict_types=1);\n\n') != 1:
        fail("G4_RULE_0_SOURCE_CHANGED")
    expected_tareas_service = expected_tareas_service.replace(
        b'declare(strict_types=1);\n\n',
        b"declare(strict_types=1);\n\nrequire_once __DIR__ . '/DeletionPolicy.php';\n\n",
        1
    )

    if expected_tareas_service.count(b"    if ($userId <= 0 || $id <= 0) {\n        throw new InvalidArgumentException('Identificador inv\xc3\xa1lido.');\n    }") != 1:
        fail("G4_RULE_1_SOURCE_CHANGED")
    expected_tareas_service = expected_tareas_service.replace(
        b"    if ($userId <= 0 || $id <= 0) {\n        throw new InvalidArgumentException('Identificador inv\xc3\xa1lido.');\n    }",
        b'    \\Agenda\\Modules\\Tareas\\DeletionPolicy::assertIdentifiers($userId, $id);',
        1
    )

    if expected_tareas_service.count(b"        if (!is_array($fila)) {\n            throw new InvalidArgumentException('La tarea no existe o no te pertenece.');\n        }") != 1:
        fail("G4_RULE_2_SOURCE_CHANGED")
    expected_tareas_service = expected_tareas_service.replace(
        b"        if (!is_array($fila)) {\n            throw new InvalidArgumentException('La tarea no existe o no te pertenece.');\n        }",
        b'        \\Agenda\\Modules\\Tareas\\DeletionPolicy::assertTaskFound($fila);',
        1
    )

    if expected_tareas_service.count(b"        if ($fila['serie_id'] !== null) {\n            throw new InvalidArgumentException(\n                'La eliminaci\xc3\xb3n de tareas recurrentes todav\xc3\xada no est\xc3\xa1 habilitada.'\n            );\n        }") != 1:
        fail("G4_RULE_3_SOURCE_CHANGED")
    expected_tareas_service = expected_tareas_service.replace(
        b"        if ($fila['serie_id'] !== null) {\n            throw new InvalidArgumentException(\n                'La eliminaci\xc3\xb3n de tareas recurrentes todav\xc3\xada no est\xc3\xa1 habilitada.'\n            );\n        }",
        b"        \\Agenda\\Modules\\Tareas\\DeletionPolicy::assertNonRecurring(\n            $fila['serie_id']\n        );",
        1
    )

    if expected_tareas_service.count(b"        if ($eliminar->rowCount() !== 1) {\n            throw new RuntimeException('No se pudo verificar la eliminaci\xc3\xb3n.');\n        }") != 1:
        fail("G4_RULE_4_SOURCE_CHANGED")
    expected_tareas_service = expected_tareas_service.replace(
        b"        if ($eliminar->rowCount() !== 1) {\n            throw new RuntimeException('No se pudo verificar la eliminaci\xc3\xb3n.');\n        }",
        b'        \\Agenda\\Modules\\Tareas\\DeletionPolicy::assertOneDeleted(\n            $eliminar->rowCount()\n        );',
        1
    )


    if (
        (ROOT / TAREAS_SERVICE).read_bytes()
        != expected_tareas_service
    ):
        fail("TAREAS_SERVICE_POLICY_EXTRACTION_CHANGED")

    if hashlib.sha256(
        (ROOT / TAREAS_POLICY).read_bytes()
    ).hexdigest() != "42f7c926b085cdabaebfc40a25cca59623f2076eb2116c3be36dfce2e11c6058":
        fail("TAREAS_POLICY_CONTENT_CHANGED")

    print("R39_TAREAS_POLICY=EXACT_APPROVED_RULES")
    print("R39_TAREAS_SQL=PRESERVED")
    print("R39_TAREAS_RECURRENCE_GUARD=PRESERVED")

    print("R39_TAREAS_SERVICE_BODY=EXACT_G1_BASELINE")
    print("R39_TAREAS_DELETE_SQL=UNCHANGED")
    print("R39_TAREAS_RECURRENCE_GUARD=PRESERVED")

    print("R39_TAREAS_SOURCE=EXACT_G1_BASELINE")
    print("R39_TAREAS_SQL=UNCHANGED")
    print("R39_TAREAS_WRAPPER=VERIFIED")

    print("R39_BASELINE_BRANCH=PASS")
    print("R39_BASELINE_ANCESTOR=PASS")
    print("RUNTIME_CHANGED_FROM_F5=2")
    print("APPROVED_PATHS=EXACT")
    print("SQL_AND_TRANSACTIONS=PRESERVED")
    print("POLICY_CONTENT=VERIFIED")
    print("R39_BASELINE_GUARD=PASS_MATERIAS_AND_TAREAS_POLICIES")

except OSError:
    fail("FILESYSTEM_ERROR")

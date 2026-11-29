#!/usr/bin/env python3
"""R43: conservative prepublication secret checks."""

from pathlib import Path
import os
import re
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]

PATTERNS = (
    ("PRIVATE_KEY_BLOCK", re.compile(
        rb"-----BEGIN\s+(?:OPENSSH\s+|RSA\s+|EC\s+|DSA\s+)?PRIVATE\s+KEY-----"
    )),
    ("GITHUB_ACCESS_TOKEN", re.compile(
        rb"gh[pousr]_[A-Za-z0-9_]{30,}"
    )),
    ("GITHUB_FINE_GRAINED_TOKEN", re.compile(
        rb"github_pat_[A-Za-z0-9_]{22,}"
    )),
    ("AWS_ACCESS_KEY", re.compile(
        rb"AKIA[0-9A-Z]{16}"
    )),
    ("GITLAB_ACCESS_TOKEN", re.compile(
        rb"glpat-[A-Za-z0-9_-]{20,}"
    )),
    ("STRIPE_SECRET_KEY", re.compile(
        rb"sk_live_[A-Za-z0-9]{16,}"
    )),
    ("SLACK_TOKEN", re.compile(
        rb"xox[baprs]-[A-Za-z0-9-]{20,}"
    )),
    ("MFA_HEX_KEY_ASSIGNMENT", re.compile(
        rb"(?m)^\s*AGENDA_MFA_KEY_HEX\s*=\s*['\"]?[0-9a-fA-F]{64}(?=['\"\r\n]|$)"
    )),
)


def fail(reason):
    print("R43_SECRET_SCAN=FAIL")
    print("REASON=" + reason)
    raise SystemExit(1)


def git(*args):
    result = subprocess.run(
        ["git", "-C", str(ROOT), *args],
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
    )

    if result.returncode:
        fail("GIT_COMMAND_FAILED_" + args[0])

    return result.stdout


def sensitive_filename(relative):
    name = Path(relative).name.lower()

    if name == ".env" or (
        name.startswith(".env.")
        and name != ".env.example"
    ):
        return "PRIVATE_ENV_FILE"

    if name in {
        "id_rsa", "id_dsa", "id_ecdsa", "id_ed25519"
    }:
        return "SSH_PRIVATE_KEY_FILE"

    if name.endswith((
        ".pem", ".key", ".p12", ".pfx", ".kdbx"
    )):
        return "PRIVATE_KEY_OR_STORE_FILE"

    if name.endswith((
        ".sqlite", ".sqlite3", ".db",
        ".sql.gz", ".sql.zst"
    )):
        return "DATABASE_ARTIFACT"

    if name.endswith((".bak", ".log")):
        return "BACKUP_OR_LOG_ARTIFACT"

    if name in {
        "backup.sql", "dump.sql",
        "production.sql", "prod.sql"
    }:
        return "SQL_DUMP_ARTIFACT"

    return None


def content_issues(data):
    return [
        name
        for name, pattern in PATTERNS
        if pattern.search(data)
    ]


def self_test():
    positive_paths = (
        ".env",
        "dir/.env.production",
        "keys/id_ed25519",
        "secret.pem",
        "backup.sql.gz",
    )

    for path in positive_paths:
        if sensitive_filename(path) is None:
            fail("SELF_TEST_FILE_POSITIVE")

    for path in (
        ".env.example",
        "database/schema.sql",
        "tests/example.py",
    ):
        if sensitive_filename(path) is not None:
            fail("SELF_TEST_FILE_NEGATIVE")

    samples = (
        b"-----BEGIN " + b"PRIVATE KEY-----",
        b"ghp_" + b"Z" * 40,
        b"AGENDA_MFA_KEY_HEX=" + b"a" * 64,
    )

    for sample in samples:
        if not content_issues(sample):
            fail("SELF_TEST_CONTENT_POSITIVE")

    if content_issues(
        b"DB_PASSWORD=REEMPLAZAR_EN_ARCHIVO_PRIVADO"
    ):
        fail("SELF_TEST_CONTENT_NEGATIVE")

    print("R43_SECRET_SCAN_SELF_TEST=PASS")


def main():
    if (
        len(sys.argv) != 2
        or sys.argv[1] not in {"--check", "--self-test"}
    ):
        fail("USAGE_--check_OR_--self-test")

    if sys.argv[1] == "--self-test":
        self_test()
        return

    if ROOT == Path("/srv/docker/agenda-personal"):
        fail("PRODUCTION_DIRECTORY")

    repository = git(
        "rev-parse", "--show-toplevel"
    ).decode().strip()

    if repository != str(ROOT):
        fail("UNEXPECTED_REPOSITORY")

    names = set(filter(
        None,
        git(
            "ls-files",
            "--cached", "--others",
            "--exclude-standard", "-z"
        ).split(b"\0")
    ))

    staged = set(filter(
        None,
        git(
            "diff", "--cached",
            "--name-only",
            "--diff-filter=ACMR", "-z"
        ).split(b"\0")
    ))

    if not names:
        fail("EMPTY_REPOSITORY")

    findings = []
    scanned = 0

    for raw in sorted(names):
        relative = os.fsdecode(raw)
        path = ROOT / relative

        kind = sensitive_filename(relative)

        if kind:
            findings.append((relative, kind, "PATH"))

        if (
            path.is_symlink()
            or not path.is_file()
            or not path.resolve().is_relative_to(ROOT)
        ):
            findings.append((
                relative,
                "INVALID_OR_MISSING_FILE",
                "PATH"
            ))
            continue

        scanned += 1

        for category in content_issues(
            path.read_bytes()
        ):
            findings.append((
                relative, category, "WORKTREE"
            ))

    index_checked = 0

    for raw in sorted(staged):
        relative = os.fsdecode(raw)

        if raw not in names:
            findings.append((
                relative, "INVALID_STAGED_FILE", "INDEX"
            ))
            continue

        index_checked += 1

        for category in content_issues(
            git("show", ":" + relative)
        ):
            findings.append((
                relative, category, "INDEX"
            ))

    print("FILES_SCANNED=" + str(scanned))
    print(
        "STAGED_BLOBS_SCANNED="
        + str(index_checked)
    )

    if findings:
        for relative, category, origin in sorted(
            set(findings)
        ):
            print(
                "FINDING=" + category
                + " SOURCE=" + origin
                + " FILE=" + relative
            )

        fail("SENSITIVE_MATERIAL_DETECTED")

    print(
        "CHECK_SCOPE="
        "TRACKED_AND_NONIGNORED_UNTRACKED_PLUS_STAGED"
    )
    print("SECRET_SCAN_COMPREHENSIVE=NO")
    print("R43_SECRET_SCAN=PASS")


if __name__ == "__main__":
    main()

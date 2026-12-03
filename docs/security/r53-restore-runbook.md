# zYgY Workspace — Security recovery runbook

Phase: R53-B7E3.
Status: laboratory-validated controls; production restore not executed.

## Scope

This runbook applies to database restoration, point-in-time recovery,
security rollback, and disaster recovery.

It is not an automatic restore script and does not authorize changes
to production.

Do not restore authentication state directly into an accessible system.

## Mandatory recovery sequence

1. Authorize the incident recovery and record its scope.
2. Block private and public application ingress.
3. Quiesce application requests, background workers, timers, and
   all other writers affecting the restored data.
4. Preserve the available pre-recovery state in protected storage.
5. Verify the selected backup, schema compatibility, and configuration.
6. Restore into an isolated environment whenever possible.
7. Validate tables, ownership, foreign keys, and trigger definitions.
8. Reconcile account security state against trusted current evidence.
9. Invalidate all application sessions and all password-recovery keys
   while ingress remains blocked (see the mandatory R54 control below).
10. Verify authentication, MFA, tenant isolation, and recovery readiness.
11. Reopen only after explicit approval of every mandatory control.

Do not interrupt unrelated services unnecessarily.

## Session invalidation

The database authentication version can decrease after a restore.
Incrementing restored versions can also reuse historical values.

Therefore, incrementing auth_version is not a sufficient global
session invalidation mechanism after database restoration.

Confirm the effective web session handler and storage location.
Identify every application instance and every applicable session store.

While requests are quiesced, invalidate the complete application
session namespace, including authenticated sessions, preauthentication,
CSRF state, pending MFA challenges, and MFA enrollment state.

Do not indiscriminately delete shared temporary directories.
Do not operate on a session directory unless its ownership and
application scope are confirmed.

Verify that previously issued cookies cannot authenticate and that
new authentication succeeds under the reconciled security policy.

Never restore session files together with an older database.

## Mandatory R54 password-recovery key invalidation

For releases containing migration 018, while all ingress and writers remain
quiesced, reconcile the restored schema first. If the backup predates 018,
apply the missing migration through a reviewed release. The restored
`usuario_password_recuperacion` table must exist before reopening.

Use an authorized administrator connection to the explicitly verified restored
application database. In one transaction delete all rows of **only**
`usuario_password_recuperacion`, verify `COUNT(*)=0`, and commit; verify the
count again after commit. On any failure roll back if possible and keep the
service closed. Do not delete MFA recovery codes, legal evidence, user rows,
or tenant data as part of this control. Record counts, not secrets.

This is mandatory after database restoration, not a routine deployment task.
Old recovery keys must be rejected; users must generate fresh keys after
re-authentication. This complements, and does not replace, the R53 session,
credential, role, MFA and account-state reconciliation controls and the R54
privacy/deletion reconciliation requirements.

See [R54 recovery restore procedure](../operations/R54_PASSWORD_RECOVERY_RESTORE.md).
The R54 synthetic race/restore tests establish the purge behavior; this is not
certification of a complete production restore.

## Account security reconciliation

Restoring an older database can resurrect:

- Previously valid password hashes.
- Disabled or deleted accounts.
- Former administrative privileges.
- Older MFA secrets and recovery-code states.
- Old or consumed registration invitations.
- Previous authentication rate-limit state.

Use authoritative, independently trusted security evidence where
available. Do not blindly trust the restored state.

When the current security state cannot be established, keep affected
accounts quarantined. Require verified account recovery before
restoring access.

Preserve the latest trustworthy security decisions. Do not grant
administrative privileges solely because a backup contains them.

Credential reset and MFA re-enrollment must use controlled,
identity-verified operations. Do not disable MFA simply to regain
access, and do not generate recovery credentials in logs.

If no trusted credential or account-recovery workflow is available,
the affected accounts remain blocked and reopening is not approved.

Do not overwrite restored task, event, calendar, or other tenant data
as a shortcut to reconcile account security.

## Backup verification

Confirm the actual backup execution identity has the permissions
required to dump the application database and its triggers.

A successful historical timer run does not prove that a future
trigger-inclusive dump will succeed.

Validate backup integrity, schema compatibility, trigger definer
availability, and post-restore trigger behavior.

Maintain encrypted or appropriately access-restricted backups.

## Required release controls

- Backup integrity confirmed.
- Schema and migration compatibility confirmed.
- Authentication-version trigger functional.
- Tenant data integrity confirmed.
- Account security reconciliation completed.
- All application session stores invalidated.
- All password-recovery keys invalidated after restore (R54, migration 018).
- Historical cookies rejected.
- Fresh authentication functional.
- Administrative MFA functional.
- No unauthorized role or account reactivation.
- Recovery evidence recorded without secrets.
- Explicit approval before reopening.

Any failed or unknown mandatory control blocks reopening.

## Evidence already established in R53

- Authentication version persistence: 17 assertions.
- SQL concurrency: 12 assertions.
- Concurrent MFA activation: 12 assertions.
- Synthetic SQL backup and restore: 14 assertions.
- Physical session invalidation over HTTPS: 18 assertions.

The SQL restore and HTTPS session invalidation were separate
laboratory experiments. Together they establish the component
behavior, not certification of a complete production restore.

Production recovery execution, actual backup-account privileges,
trigger definer compatibility, and credential reconciliation remain
operational verification requirements.

## Related regression sources

- tests/integration/r53_auth_version_persistence.php
- tests/integration/r53_auth_version_concurrency.py
- tests/integration/r53_mfa_activation_concurrency.py
- tests/integration/r53_mfa_activation_race_probe.php
- tests/integration/r53_auth_restore_probe.py
- tests/integration/r53_restore_session_probe.php

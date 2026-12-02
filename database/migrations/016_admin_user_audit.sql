CREATE TABLE admin_user_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    target_user_id BIGINT UNSIGNED NOT NULL,
    action_name ENUM(
        'suspend','reactivate','revoke'
    ) NOT NULL,
    active_before TINYINT UNSIGNED NOT NULL,
    active_after TINYINT UNSIGNED NOT NULL,
    version_before BIGINT UNSIGNED NOT NULL,
    version_after BIGINT UNSIGNED NOT NULL,
    created_at_utc DATETIME(6) NOT NULL,

    PRIMARY KEY (id),

    KEY idx_admin_audit_actor (
        actor_user_id, id
    ),

    KEY idx_admin_audit_target (
        target_user_id, id
    ),

    CONSTRAINT fk_admin_audit_actor
        FOREIGN KEY (actor_user_id)
        REFERENCES usuarios(id)
        ON DELETE RESTRICT,

    CONSTRAINT fk_admin_audit_target
        FOREIGN KEY (target_user_id)
        REFERENCES usuarios(id)
        ON DELETE RESTRICT,

    CONSTRAINT chk_admin_audit_distinct
        CHECK (actor_user_id <> target_user_id),

    CONSTRAINT chk_admin_audit_transition
        CHECK (
            (
                action_name='suspend'
                AND active_before=1
                AND active_after=0
            )
            OR (
                action_name='reactivate'
                AND active_before=0
                AND active_after=1
            )
            OR (
                action_name='revoke'
                AND active_before=1
                AND active_after=1
            )
        ),

    CONSTRAINT chk_admin_audit_version
        CHECK (
            version_before >= 1
            AND version_after > version_before
            AND version_after-version_before=1
        )

) ENGINE=InnoDB
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

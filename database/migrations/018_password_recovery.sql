-- R54-E3: additive password recovery migration; apply only via a reviewed release.
CREATE TABLE usuario_password_recuperacion (
    user_id BIGINT UNSIGNED NOT NULL,
    auth_version BIGINT UNSIGNED NOT NULL,
    key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_password_recovery_user FOREIGN KEY (user_id)
        REFERENCES usuarios(id) ON DELETE CASCADE,
    CONSTRAINT chk_password_recovery_version CHECK (auth_version >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

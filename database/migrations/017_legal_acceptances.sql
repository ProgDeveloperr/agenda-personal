-- R54-E3-B7 additive legal acceptance evidence. Apply once via release runbook.
CREATE TABLE usuario_aceptaciones_legales (
    user_id BIGINT UNSIGNED NOT NULL,
    terminos_version VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    terminos_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    privacidad_version VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    privacidad_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    adulto_declarado TINYINT UNSIGNED NOT NULL,
    aceptado_at_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (user_id, terminos_version, privacidad_version),
    CONSTRAINT fk_legal_usuario FOREIGN KEY (user_id) REFERENCES usuarios(id) ON DELETE CASCADE,
    CONSTRAINT chk_legal_adulto CHECK (adulto_declarado = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

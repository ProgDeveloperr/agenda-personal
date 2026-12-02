-- R53-B7C: persistent authentication revocation.
-- Additive security migration; functional schema remains V11.
-- Execute through the authorized migration account.

ALTER TABLE usuarios
    ADD COLUMN auth_version BIGINT UNSIGNED
        NOT NULL DEFAULT 1,
    ADD CONSTRAINT chk_usuarios_auth_version
        CHECK (auth_version >= 1);

DELIMITER $$

CREATE TRIGGER trg_usuarios_auth_version_bu
BEFORE UPDATE ON usuarios
FOR EACH ROW
BEGIN
    IF NEW.auth_version < OLD.auth_version THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT =
                'Authentication version cannot decrease';

    ELSEIF NEW.auth_version > OLD.auth_version THEN
        IF NEW.auth_version - OLD.auth_version <> 1 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT =
                    'Invalid authentication version increment';
        END IF;
    END IF;

    IF NEW.activo <> OLD.activo
        OR NEW.rol <> OLD.rol
        OR NOT (
            BINARY NEW.password_hash
            <=>
            BINARY OLD.password_hash
        )
    THEN
        SET NEW.auth_version = OLD.auth_version + 1;
    END IF;
END$$

DELIMITER ;

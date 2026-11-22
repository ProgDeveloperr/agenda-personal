-- R39: datos ficticios exclusivamente para MariaDB efimera.
-- Identificadores reservados para las pruebas.
-- Password_hash no es un hash de acceso valido.

INSERT INTO usuarios
    (id, username, nombre, password_hash, rol)
VALUES
    (91001, 'r39_test_a', 'Prueba A',
     'R39_NOT_A_LOGIN_HASH', 'USER'),
    (91002, 'r39_test_b', 'Prueba B',
     'R39_NOT_A_LOGIN_HASH', 'USER');

INSERT INTO materias
    (id, user_id, nombre, codigo)
VALUES
    (92001, 91001, 'Materia ficticia A', 'R39-DEMO'),
    (92002, 91002, 'Materia ficticia B', 'R39-DEMO');

INSERT INTO tareas
    (id, user_id, materia_id, titulo, fecha_limite)
VALUES
    (93001, 91001, 92001, 'Tarea ficticia A',
     '2026-12-01'),
    (93002, 91002, 92002, 'Tarea ficticia B',
     '2026-12-02');

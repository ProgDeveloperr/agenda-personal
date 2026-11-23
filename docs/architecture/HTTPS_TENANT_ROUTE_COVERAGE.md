# ARK3360-R39-H3B1 — Cobertura HTTP multiusuario

## Alcance

Pruebas HTTPS reales sobre Agenda Personal en entorno aislado,
con MariaDB efimera y cuentas sinteticas A, B y ADMIN.

No modifica produccion, main ni datos reales.

## Escenarios

- Creacion de dos materias sinteticas con propietarios diferentes.
- Login HTTPS independiente de A y B.
- API Quick Add: materia propia visible y ajena ausente.
- Materias y Agenda: contenido HTML separado por propietario.
- Materia individual: recurso propio HTTP 200.
- Materia individual: recurso ajeno HTTP 404.
- API de notificaciones: respuesta autenticada JSON.
- Administracion de invitaciones: USER denegado.
- Configuracion MFA: USER denegado.
- ADMIN conserva acceso a sus rutas autorizadas.
- Quick Add rechaza POST con HTTP 405.
- Rutas de escritura rechazan POST sin CSRF.
- Las materias sinteticas permanecen intactas.

## Limitaciones

Se verifica una muestra de rutas y operaciones.
No se certifican las 22 rutas en su totalidad.

Los identificadores de materias son sintéticos y la base
se elimina tras la ejecucion.

La revision completa de mutaciones con CSRF valido,
controles IDOR sobre eventos/tareas/notificaciones
y concurrencia HTTP forman parte de fases posteriores.

La ausencia de un marcador ajeno en HTML no sustituye
el analisis profundo de todas las consultas SQL.

# R39-H2C3B — HTTPS autenticado con MariaDB efimera

## Garantias verificadas por el ejecutor

- Se reutiliza el ejecutor MariaDB v11 existente sin modificar su codigo.
- Se verifica su hash SHA-256 antes de integrar temporalmente las pruebas.
- MariaDB utiliza `--network=none` y almacenamiento `tmpfs`.
- El PHP de pruebas comparte exclusivamente la red del contenedor temporal.
- El servidor HTTP y el proxy TLS escuchan solo en loopback.
- El cliente valida el certificado TLS autofirmado de la prueba.
- El codigo de desarrollo se monta exclusivamente en modo lectura.
- Las claves y contrasenas sinteticas permanecen en tmpfs.
- La configuracion temporal se borra al salir, incluidos casos de error.
- No se publican puertos, no se alteran bases de produccion, no se hace push.

## Escenarios

Tres identidades sinteticas: A, B y ADMIN. Se generan contrasenas nuevas
para esta ejecucion y se actualizan exclusivamente filas de la base
`agenda_r39_staging` ya creada por el ejecutor existente.

- Login con credenciales validas y token CSRF valido.
- Rechazo de token de otra sesion, aun con credenciales correctas.
- Rotacion de tokens CSRF al autenticarse.
- Consultas API con aislamiento de datos por propietario.
- Pantallas de tareas privadas y diferenciadas.
- Acceso ADMIN rechazado a USER y permitido a ADMIN.
- POST de eliminacion sin CSRF y con CSRF cruzado: sin efectos.
- Intento de eliminar una tarea de otro propietario: sin efectos.
- Eliminacion propia con CSRF valido: efecto confirmado por MariaDB.
- Logout sin romper las sesiones de otros usuarios.

## Limites

La prueba no analiza todos los endpoints ni las condiciones de carrera.
No valida MFA habilitada ni sustituye una auditoria de seguridad SaaS.
El proxy TLS es solo un componente de instrumentacion de test.
No debe utilizarse para produccion.

## R39-H2D1 — Revocacion de sesiones y roles

Esta fase amplia de 30 a 44 las comprobaciones
HTTPS de autenticacion sobre MariaDB efimera.

Escenarios adicionales:

- Desactivar la cuenta B revoca su sesion.
- Reactivar B no recupera la sesion anterior.
- Retirar ADMIN bloquea acceso a Sistema.
- Restaurar ADMIN recupera su autorizacion.
- Cambiar el hash de contrasena invalida la
  sesion previamente autenticada.
- La contrasena antigua deja de autenticar.
- La contrasena nueva permite iniciar sesion.

Se mantienen las verificaciones anteriores de
CSRF, aislamiento por propietario, HTTPS, roles
y logout independiente.

Todas las modificaciones de cuentas se ejecutan
exclusivamente en agenda_r39_staging.

No se alteran usuarios ni credenciales productivas.

Limitacion: esta fase no cubre MFA habilitada,
expiracion temporal, concurrencia ni todas las API.

## R39-H2D2 — Expiracion temporal de sesiones

Se amplia la bateria autenticada de 44 a 60
comprobaciones HTTPS reales.

- Reautenticacion posterior a revocacion.
- Sesiones activas antes de manipular timestamps.
- Inactividad superior a 1800 segundos.
- Rechazo de API y pagina privada tras expiracion.
- Sesiones independientes no afectadas.
- Timestamp de actividad situado en el futuro.
- Duracion absoluta superior a 43200 segundos.
- Denegacion de API y acceso ADMIN tras expiracion.

Los timestamps se manipulan exclusivamente dentro
de archivos de sesion PHP en tmpfs del contenedor
temporal de pruebas.

No se altera el reloj del servidor ni ningun
archivo o sesion productivos.

Las pruebas incluyen verificaciones positivas
de autenticacion antes de inducir cada expiracion.

Limitaciones:
- No se simula espera real de 30 minutos o 12 horas.
- No se prueban condiciones de carrera.
- No se prueba MFA habilitada.
- No constituye certificacion integral de SaaS.

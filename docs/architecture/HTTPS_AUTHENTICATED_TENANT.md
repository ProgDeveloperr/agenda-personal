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

## R39-H2E1 — MFA ADMIN HTTPS

Se amplian 60 a 82 comprobaciones HTTPS sobre MariaDB efimera.

La clave de cifrado MFA se genera durante la ejecucion
y se almacena exclusivamente en el directorio temporal
/dev/shm. No se utiliza la clave ni el secreto de produccion.

- ADMIN pierde acceso cuando se activa MFA.
- El login por contrasena crea una sesion pendiente.
- API y Sistema rechazan sesiones pendientes.
- CSRF de otra sesion y codigo invalido se rechazan.
- TOTP valido habilita la sesion.
- Un paso TOTP consumido no puede reutilizarse.
- Codigo de recuperacion sintetico de un solo uso.
- Reutilizar el codigo de recuperacion no autentica.

Limitaciones:

No prueba el enrolamiento completo de MFA en la interfaz,
la concurrencia ni la expiracion del estado pendiente.
No constituye certificacion integral de seguridad SaaS.

## R39-H2E2A — Vencimiento y bloqueo de MFA

Pruebas HTTPS adicionales con MariaDB efimera
y clave MFA sintetica.

Se comprueba:
- Desafio pendiente vencido despues de 300 segundos.
- Rechazo de timestamps futuros.
- Cinco intentos incorrectos.
- Bloqueo del usuario en la base de datos temporal.
- Codigo de recuperacion preservado durante bloqueo.
- Recuperacion tras desbloqueo sintetico.
- Continuidad de otra sesion ADMIN verificada.

El estado pendiente se modifica exclusivamente
en archivos de sesion PHP dentro del tmpfs
del contenedor de pruebas.

No se altera el reloj del host.

Esta fase no prueba concurrencia real.
El servidor PHP integrado procesa las
solicitudes secuencialmente.

### R39-H2E2A-R1 — Estado inicial determinista

El escenario anterior de reutilizacion de un codigo
de recuperacion deja failed_count=1 en la cuenta
ADMIN sintetica.

Antes de comprobar cinco intentos fallidos:

- Se valida que la base activa sea agenda_r39_staging.
- Se valida el ID sintetico ADMIN 91003.
- Se verifica failed_count=1, sin bloqueo activo.
- Se restablece failed_count=0 exclusivamente
  en la base temporal.
- Se comprueba la persistencia del valor cero.
- Se conservan las expectativas originales:
  cuatro rechazos HTTP 200 y quinto HTTP 303,
  seguido de bloqueo registrado en MariaDB.

No se modifica la aplicacion ni su comportamiento
de autenticacion. No se utilizan credenciales reales.

## R39-H2E2B2 — Concurrencia PHP/MariaDB de MFA

Se incorporan dos escenarios con dos procesos PHP independientes:

- Competencia simultanea por el mismo paso TOTP.
- Competencia simultanea por el mismo codigo de recuperacion.

Cada proceso utiliza su propia sesion MFA pendiente y
una conexion PDO independiente. Las sesiones se crean
mediante el login real con contrasena sintetica.

El coordinador mantiene la fila usuario_mfa bloqueada
con SELECT FOR UPDATE mientras ambos procesos
alcanzan la llamada de verificacion.

Resultados exigidos:
- Exactamente un proceso acepta el codigo.
- Exactamente un proceso lo rechaza.
- Solo la sesion ganadora obtiene autenticacion.
- last_used_step se persiste una unica vez.
- El codigo de recuperacion queda marcado como usado.
- La base efimera se elimina tras las pruebas.

La cuenta ADMIN 91004 se crea exclusivamente en
agenda_r39_staging. Los secretos y archivos de barrera
permanecen en el tmpfs del contenedor temporal.

Este ensayo caracteriza concurrencia en la capa PHP y
MariaDB. No equivale a una prueba HTTP de carga ni
a una auditoria completa de seguridad SaaS.

### R39-H2E2B2-R1 — Correccion del ejecutor

El primer ensayo de concurrencia no llego a la
barrera de sincronizacion.

Ambos procesos PHP terminaron con exit_code=42
antes de acceder a la funcion MFA.

El diagnostico encontro un delimitador PCRE
incorrecto en la validacion del directorio
temporal de los trabajadores.

Se corrigio exclusivamente esa expresion regular.

No se alteraron:
- La funcion productiva de verificacion MFA.
- Los bloqueos y las transacciones MariaDB.
- Los requisitos de un unico ganador por codigo.
- La cuenta y la base de datos productivas.

La prueba exige dos procesos independientes,
dos sesiones distintas y un unico consumo
persistido para TOTP y recuperacion.

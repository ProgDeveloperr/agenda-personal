# R39-H2B — Pruebas HTTP sin autenticacion

## Alcance

Se ejercitan respuestas HTTP reales en un servidor
PHP temporal iniciado dentro de un contenedor.

No se modifican archivos de la aplicacion.

## Aislamiento

- Red Docker deshabilitada (`--network=none`).
- Servidor PHP solo en loopback del contenedor.
- Ningun puerto publicado en el host.
- Codigo de desarrollo montado en solo lectura.
- Imagen local existente, sin descargas.
- Sin configuracion privada de produccion.
- Sin acceso a MariaDB productiva.
- Sin volumenes persistentes de datos.
- Sistema de archivos del contenedor de solo lectura.
- Directorio temporal de sesiones en tmpfs.

## Escenarios

- 12 paginas privadas: redireccion al login.
- 4 API privadas: HTTP 401 con JSON.
- 5 rutas especiales: HTTP 503 sin configuracion
  privada del host publico.
- Logout GET: HTTP 405.
- Logout POST sin CSRF: HTTP 403.

Total: 23 respuestas HTTP verificadas.

## Limitaciones

Las solicitudes se ejecutan por HTTP local,
no por HTTPS.

No se prueban cookies autenticadas ni MFA.

No se prueban dos sesiones, acceso entre usuarios,
CSRF con token valido ni permisos administrativos
con una sesion autenticada.

Las respuestas de rutas especiales sin configuracion
solo prueban el comportamiento de fallo seguro;
no verifican sus flujos completos.

Esta bateria no constituye una certificacion
de seguridad del futuro SaaS.

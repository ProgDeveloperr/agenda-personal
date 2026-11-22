# R39-H2C2 — Sesiones preautenticadas sobre HTTPS

## Objetivo

Comprobar transporte TLS y sesiones independientes
sin utilizar usuarios o credenciales productivas.

## Infraestructura temporal

- Imagen PHP local existente.
- Red Docker deshabilitada.
- Servidor HTTP interno en loopback.
- Proxy TLS de pruebas en loopback.
- Sin puertos publicados en el host.
- Certificado autofirmado temporal con SAN.
- Cliente cURL con verificacion de certificado.
- Codigo fuente montado en solo lectura.
- Certificado, clave y sesiones alojados en tmpfs.
- Configuracion sintetica solo de hostname.
- Sin conexion ni configuracion de MariaDB.

## Escenarios

- Pagina de login accesible por HTTPS.
- Certificado validado por el cliente.
- HSTS presente.
- Cookie Secure, HttpOnly y SameSite Strict.
- Dos cookies de sesion independientes.
- Dos tokens CSRF diferentes.
- Persistencia individual de ambas sesiones.
- Rechazo de tokens CSRF intercambiados.
- Cookie preautenticada insuficiente para acceder
  a las API privadas.
- Acceso ADMIN sin autenticacion rechazado.
- GET a logout rechazado.

## Limites

Esta fase NO prueba credenciales correctas.

Tampoco prueba el aislamiento de datos entre
usuarios autenticados, MFA ni permisos de
administracion despues del inicio de sesion.

El proxy TLS incluido es exclusivamente
instrumentacion de pruebas. No debe desplegarse
ni utilizarse como proxy de produccion.

La siguiente fase debe reutilizar MariaDB efimera
para autenticar dos cuentas ficticias.

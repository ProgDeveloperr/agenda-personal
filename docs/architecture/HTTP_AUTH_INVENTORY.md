# R39-H1 — Inventario de autenticacion HTTP

## Alcance

Auditoria estatica reproducible de los puntos de
entrada PHP versionados en el repositorio de desarrollo.

Baseline: `7b83bf0`.

No se ejecutan solicitudes HTTP ni sesiones reales.
No se analiza la base de datos productiva.

## Resultado

- Rutas PHP inventariadas: 22.
- Rutas funcionales con bootstrap y contexto tenant: 16.
- Flujos especiales pendientes de revision manual: 6.
- Cadena estatica de contexto tenant: verificada.

La presencia de funciones de seguridad en el codigo
NO certifica que la autorizacion sea correcta.

## Inventario

Las columnas de metodo y CSRF muestran solamente
indicios presentes en el codigo fuente. No representan
una prueba de eficacia ni de cobertura completa.

| Archivo | Clasificacion | Senal de metodo | Senal CSRF | SHA256 inicial |
|---|---|---|---|---|
| `public/admin-invitaciones.php` | Revision especial | Detectado | Detectada | `b0f31918a82b` |
| `public/agenda.php` | Sesion / tenant | Detectado | Detectada | `761fbc735e28` |
| `public/api/notifications.php` | Sesion / tenant | Detectado | Detectada | `11bdc5cb0ab0` |
| `public/api/quick-add.php` | Sesion / tenant | Detectado | Detectada | `5c68c5ce7193` |
| `public/api/search.php` | Sesion / tenant | Detectado | No detectada | `61a39e3c2f01` |
| `public/api/vida.php` | Sesion / tenant | Detectado | Detectada | `dcc424e047f6` |
| `public/calendario.php` | Sesion / tenant | No detectado | No detectada | `b47cb303ae04` |
| `public/hoy.php` | Sesion / tenant | Detectado | Detectada | `4bd9399aa193` |
| `public/index.php` | Sesion / tenant | No detectado | No detectada | `ced5b2c4c8f7` |
| `public/login.php` | Revision especial | Detectado | Detectada | `e32705d8b243` |
| `public/logout.php` | Revision especial | Detectado | Detectada | `1e1fc51e3eac` |
| `public/materia.php` | Sesion / tenant | No detectado | No detectada | `4009a2c5dbe4` |
| `public/materias.php` | Sesion / tenant | Detectado | Detectada | `4495b70ea3ec` |
| `public/mfa-configurar.php` | Revision especial | Detectado | Detectada | `5c7ef6f64eb5` |
| `public/mfa-verificar.php` | Revision especial | Detectado | Detectada | `ae963a048bef` |
| `public/notificaciones.php` | Sesion / tenant | Detectado | Detectada | `9c3e86dec368` |
| `public/registro.php` | Revision especial | Detectado | Detectada | `4ad9ed340454` |
| `public/rendimiento.php` | Sesion / tenant | No detectado | No detectada | `cf4a6ed3f637` |
| `public/semana.php` | Sesion / tenant | No detectado | No detectada | `9c41e0e546ca` |
| `public/sistema.php` | Sesion + rol ADMIN | Detectado | Detectada | `d7a50ef768dd` |
| `public/tareas.php` | Sesion / tenant | Detectado | Detectada | `42882f66a902` |
| `public/vida.php` | Sesion / tenant | Detectado | Detectada | `474b5d687a5c` |

## Flujos especiales

Se requiere inspeccion independiente de:

- Login y recuperacion de contexto de sesion.
- Registro e invitaciones.
- Configuracion y verificacion de MFA.
- Logout.
- Administracion de invitaciones.

En esos flujos, la ausencia de
`contextoTenantWebActualId()` no demuestra por
si misma una vulnerabilidad. Algunos necesitan
funcionar antes de completar la autenticacion.

## Autorizacion HTTP pendiente

La revision dinamica debera comprobar:

1. Peticiones sin sesion.
2. Peticiones con sesion vencida.
3. Accesos entre dos usuarios distintos.
4. Accesos a funciones exclusivas de ADMIN.
5. Peticiones POST sin token CSRF.
6. Peticiones POST con token CSRF incorrecto.
7. Identificadores de objetos ajenos.
8. Rechazo de operaciones recurrentes prohibidas.
9. Ausencia de datos cruzados en respuestas JSON.
10. Consistencia de errores y codigos HTTP.

## Limitaciones

La auditoria no ejecuta PHP ni verifica respuestas HTTP.

El analisis es estatico y utiliza patrones
acotados. Puede no detectar mecanismos indirectos,
fallos en condiciones o rutas fuera del inventario.

La implementacion productiva puede diferir de
los archivos del repositorio de desarrollo.
Es obligatorio comparar ambos entornos antes
de autorizar cualquier despliegue.

No se debe interpretar esta auditoria como
certificacion de seguridad SaaS.

## Revision adicional de senales CSRF

- `public/api/search.php`

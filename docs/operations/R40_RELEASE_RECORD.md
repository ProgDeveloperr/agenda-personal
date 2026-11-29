# R40 — Registro de consolidación productiva

## Referencia

- Proyecto: Agenda Personal.
- Commit base publicado: `9b4b7389ac778d70173b80d87b69c2aadb86cb9b`.
- Período: noviembre de 2026.
- Alcance: sincronización GitHub, auditoría de diferencias
  y centralización del hostname de autenticación.

## R40-A — GitHub

- Publicación de 30 commits mediante fast-forward.
- Sin force push.
- Rama remota `main` sincronizada con el commit de referencia.

## R40-B — Diferencias de código

Inventario inicial en `app/` y `public/`:

- 170 archivos idénticos.
- Cinco endpoints con listas de hosts productivas.
- Un módulo `app/public_host.php` ausente en producción.
- Cero diferencias inesperadas.
- 47 copias históricas adicionales conservadas.
- Un archivo de estado productivo conservado.

Los cinco endpoints tenían allowlists idénticas
y validación del protocolo HTTPS.

## R40-C — Centralización

Se incorporó la clave privada `AGENDA_PUBLIC_HOST`
a la configuración existente, sin publicar su valor.

Se verificó lectura de configuración como usuario PHP.
Se probó resolución y rechazo ante configuración ausente.

Se desplegaron estos seis archivos versionados:

- `app/public_host.php`
- `public/login.php`
- `public/registro.php`
- `public/mfa-verificar.php`
- `public/mfa-configurar.php`
- `public/admin-invitaciones.php`

El despliegue terminó con hashes correctos en host
y contenedor. No requirió rollback.

## Evidencia de pruebas

- C7: 15 de 15 respuestas HTTP de referencia.
- C8: 14 verificaciones HTTPS y contrato de conteo.
- C9: 45 pruebas de repositorios multiusuario.
- C9: 33 pruebas de tareas.
- C9: 139 pruebas HTTPS autenticadas.
- C9: 15 pruebas de concurrencia MFA.
- C11: 15 de 15 respuestas HTTP posteriores idénticas.
- C12: seis validaciones funcionales desde el navegador.

Total de las cuatro suites integradas de C9: 232 pruebas.

La base MariaDB efímera fue eliminada tras las pruebas.
No se modificó la base productiva ni se reiniciaron
otros servicios durante este despliegue.

## Respaldos

Los respaldos de configuración privada y código productivo
permanecen fuera del repositorio, bajo el directorio
privado de backups del servidor.

No incluir rutas sensibles, archivos `.env`, claves MFA,
cookies, datos de usuarios ni volcados SQL en GitHub.

## Limitaciones

Las pruebas realizadas no equivalen a una auditoría
completa de seguridad, ni verifican todos los escenarios
de proxy externo, carga simultánea o exposición pública.

El estado de producción debe comprobarse nuevamente
antes de cada despliegue futuro.

# Agenda Personal — Baseline arquitectónico R39

## Objetivo

Profesionalizar progresivamente la arquitectura sin modificar el
comportamiento de la aplicación productiva.

## Referencia

- Rama de ingeniería: `refactor/r39-architecture`
- Commit inicial: `0ea82b7283b5d2a19c34391a6985d2c57f158a2f`
- Producción: `/srv/docker/agenda-personal`
- Repositorio de desarrollo: `/home/joaquin/repos/agenda-personal`

La rama de desarrollo no es una instancia ejecutable de staging.
No debe desplegarse automáticamente sobre producción.

## Inventario inicial

Auditoría R39-A:

- 198 archivos versionados.
- 22 archivos PHP en `app/`.
- 22 archivos PHP bajo `public/`, incluidas rutas API.
- 72 archivos CSS en `public/assets/css/`.
- 25 archivos JS en `public/assets/js/`.
- 13 migraciones SQL.
- Sin Composer, PHPUnit ni PHPStan versionados.
- Sin PHP CLI instalado en el host Debian.

## Diferencias repositorio / producción

Auditoría R39-C1:

- 177 archivos idénticos.
- 7 archivos diferentes.
- 13 archivos no encontrados en producción.
- 1 archivo inicialmente no legible.

Las diferencias son:

- `.env.example`
- `.gitignore`
- `public/admin-invitaciones.php`
- `public/login.php`
- `public/mfa-configurar.php`
- `public/mfa-verificar.php`
- `public/registro.php`

R39-C3 confirmó:

- Los cinco PHP tienen contenido idéntico desde el
  `require_once` de `security.php` hasta el final.
- Los bloques anteriores a ese punto difieren.
- `app/public_host.php` existe en Git, pero no está
  desplegado en la ruta productiva correspondiente.
- La migración SQL 014 es idéntica usando comparación
  con permisos administrativos.

La equivalencia semántica del control HTTPS anterior
a `security.php` NO está demostrada.

El repositorio NO debe desplegarse directamente sobre
producción sin reconciliar ese mecanismo y su configuración.

## Deuda técnica observada

- Páginas PHP con miles de líneas.
- Presentación y procesamiento mezclados en varias páginas.
- Repositorios PHP con responsabilidades extensas.
- CSS acumulado mediante iteraciones sucesivas.
- Rutas absolutas dependientes de los contenedores.
- Ausencia de una suite de pruebas versionada.

R39-C1 detectó referencias directas desde PHP a 70 de
72 archivos CSS y 21 de 25 archivos JavaScript.

Estos conteos no prueban que los demás archivos estén
sin utilizar. No eliminarlos sin un análisis completo.

## Modelo arquitectónico de destino

Monolito modular PHP y MariaDB.

Responsabilidades previstas:

1. HTTP y controladores.
2. Casos de uso y servicios de aplicación.
3. Entidades, validaciones y reglas de dominio.
4. Repositorios y persistencia.
5. Plantillas y componentes visuales.
6. Sistema de diseño y recursos frontend.
7. Pruebas automatizadas y documentación.

No se realizará una migración masiva de directorios.

## Restricciones obligatorias

- No modificar la aplicación productiva.
- No modificar la base de datos productiva.
- No alterar Docker ni systemd.
- No eliminar CSS por su nombre o antigüedad.
- No cambiar rutas HTTP sin pruebas.
- No comprometer autenticación, MFA ni aislamiento de datos.
- No aplicar migraciones SQL durante esta fase.
- No publicar ramas de desarrollo automáticamente.
- No asumir que `database/schema.sql` es el esquema
  canónico de producción sin verificarlo.

## Próximos controles

1. Caracterización funcional y dependencias PHP.
2. Reconciliación de configuración HTTPS.
3. Preparación de ejecución de pruebas aislada.
4. Primer módulo piloto con pruebas de regresión.
5. Refactorización incremental por módulos.

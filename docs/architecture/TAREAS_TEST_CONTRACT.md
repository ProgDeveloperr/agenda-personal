# R39-G1 — Contrato del repositorio Tareas

## Objetivo

Caracterizar el comportamiento del codigo PHP
existente antes de cualquier modularizacion de Tareas.

El archivo app/tareas_repository.php permanece intacto.

## Ejecutar

Desde el repositorio de desarrollo:

```bash
sudo -v
bash tests/integration/php_tenant_ephemeral.sh
```

El ejecutor levanta MariaDB temporal con esquema v11
y registros sinteticos. Ejecuta dos suites PHP:

- php_tenant_repository.php: Materias.
- php_tareas_repository.php: Tareas.

## Cobertura R39-G1

- Listado y lectura filtrados por propietario.
- Rechazo de modificaciones y cambios de estado ajenos.
- Rechazo de eliminacion de tareas ajenas.
- Rechazo de asociaciones con materias ajenas.
- Validacion de fecha y hora limite.
- Creacion y modificacion de tareas propias.
- Finalizacion y reapertura.
- Integridad de completada_at.
- Eliminacion de una tarea individual propia.
- Prohibicion de eliminar tareas recurrentes.
- Consultas por rango y aislamiento por usuario.

Total: 27 comprobaciones de Tareas.

## Garantias operativas

Se utilizan las mismas medidas de aislamiento R39:

- MariaDB efimera y sin red exterior.
- PHP ejecutado en contenedor separado de produccion.
- Sin puertos publicados.
- Sin volumenes de datos productivos.
- Configuracion y credenciales exclusivamente temporales.
- Repositorio montado en modo solo lectura.

## Limitaciones

No se ejercitan rutas HTTP ni sesiones reales.

Faltan escenarios complejos de recurrencia, eventos,
notificaciones, operaciones concurrentes y APIs.

Los tests cubren casos representativos; no prueban
la ausencia de todas las vulnerabilidades.

La siguiente refactorizacion de Tareas requerira
guard de transformacion exacta y ejecucion de
todas las suites existentes.

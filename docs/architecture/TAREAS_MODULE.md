# R39-G2 — Extraccion modular de Tareas

## Objetivo

Separar fisicamente el repositorio de Tareas,
conservando su contrato publico y comportamiento.

## Estructura

- app/tareas_repository.php:
  archivo de compatibilidad.

- app/Modules/Tareas/Repository.php:
  implementacion original del repositorio.

## Garantias

- Se conservan todas las funciones originales.
- No se modifican firmas ni cuerpos funcionales.
- No cambian las consultas SQL.
- No cambian las reglas de recurrencia.
- No cambian las reglas de eliminacion.
- No se modifican controladores ni frontend.
- No se modifican tablas ni migraciones.
- No se despliega nada en produccion.

El unico cambio en la implementacion trasladada
es la ruta necesaria para importar database.php.

## Compatibilidad

Los consumidores actuales continuan cargando
app/tareas_repository.php.

El wrapper importa el nuevo modulo.

La implementacion conserva funciones PHP globales.
Todavia no se introducen clases ni interfaces.

## Regresiones obligatorias

- Guard exacto de Materias y Tareas.
- PHP lint.
- 28 pruebas PHP de caracterizacion.
- 45 pruebas de integracion de Materias.
- 27 pruebas de integracion de Tareas.
- Bootstrap SQL MariaDB v11.

## Limitaciones

Esta fase solo cambia la organizacion fisica.

No demuestra aislamiento en controladores HTTP,
sesiones, APIs o frontend.

No autoriza despliegue productivo.

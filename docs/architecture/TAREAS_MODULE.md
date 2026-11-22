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

## R39-G3 — Servicio de eliminacion individual

Se extrae la funcion de eliminacion hacia:

`app/Modules/Tareas/Service.php`

El repositorio mantiene la funcion publica:

`eliminarTareaIndividualR36F(int, int): void`

Esta delega a:

`tareasEliminarIndividualR39(int, int): void`

Se preservan byte por byte el cuerpo original
de eliminacion, las consultas SQL y la logica
de transacciones y rollback.

Se preserva expresamente la prohibicion de
eliminar tareas recurrentes.

El archivo de compatibilidad original continua
intacto.

Se agregan seis pruebas de integracion para
el servicio interno, llevando la suite de Tareas
de 27 a 33 comprobaciones.

Esta fase no separa todavia las consultas SQL
de la coordinacion del servicio.

## R39-G4 — Politica pura de eliminacion

Se introduce `app/Modules/Tareas/DeletionPolicy.php`.

Reglas extraidas:

- Identificadores de usuario y tarea validos.
- Rechazo de tarea inexistente o ajena.
- Prohibicion de borrar tareas recurrentes.
- Verificacion de una unica fila eliminada.

La politica no utiliza PDO ni consultas SQL.

El servicio conserva los mismos SELECT y DELETE,
la transaccion, FOR UPDATE, commit y rollback.

Se mantienen los tipos de excepcion y mensajes.

Se incorporan trece pruebas independientes de
MariaDB y deben seguir pasando las 33 pruebas
de integracion de Tareas y 45 de Materias.

No se modifican paginas HTTP, sesiones ni frontend.
No se realiza despliegue productivo.

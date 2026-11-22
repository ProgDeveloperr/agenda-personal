# R39 — Arquitectura modular

## Primer piloto: Materias

Se realiza una extraccion estructural de:

`app/materias_repository.php`

Nueva implementacion:

`app/Modules/Materias/Repository.php`

El archivo original se conserva como punto de
compatibilidad para todos los consumidores actuales.

## Garantias de esta extraccion

- Las seis funciones originales mantienen sus nombres.
- Las firmas y cuerpos originales se preservan.
- Las consultas SQL no se modifican.
- El unico ajuste interno es la ruta de importacion
  de `app/database.php`.
- No cambian los puntos de entrada HTTP.
- No cambian las tablas de MariaDB.
- No cambia el frontend.
- No se modifica produccion.

## Arquitectura transitoria

Las funciones permanecen en el espacio de nombres
global de PHP.

El modulo aun no incorpora clases, inyeccion de
dependencias, servicios ni interfaces.

Es una primera separacion fisica, no una migracion
completa a una arquitectura orientada a objetos.

## Validacion obligatoria

- Guard de extraccion exacta.
- Sintaxis PHP.
- Pruebas TOTP y registro.
- Integracion PHP/MariaDB con dos usuarios ficticios.
- Pruebas de esquema v11.

## Politica para las siguientes fases

El guard permite exclusivamente la extraccion
identificada de Materias.

No habilita modificaciones generales en app/,
public/ o database/.

Cada nueva intervencion requerira una autorizacion
de alcance precisa y pruebas apropiadas.

No desplegar esta rama directamente en produccion.

## R39-F4 — Servicio de eliminacion segura

La implementacion de la eliminacion segura se
traslada a:

`app/Modules/Materias/Service.php`

El repositorio sigue exponiendo la misma funcion
publica `eliminarMateriaSeguraR36H(int, int): array`.

Esta funcion delega a
`materiasEliminarSeguraR39(int, int): array`.

El cuerpo original de eliminacion se preserva.
No se modifican consultas SQL, transacciones ni
reglas de autorizacion.

El archivo de compatibilidad
`app/materias_repository.php` permanece intacto.

### Alcance arquitectonico

Esta es una separacion transitoria de responsabilidades,
no una conversion completa a orientacion a objetos.

El servicio todavia utiliza PDO directamente.
La separacion entre reglas de dominio y persistencia
requiere una fase posterior y pruebas adicionales.

### Validacion requerida

- Verificacion exacta de archivos por el guard.
- PHP lint y caracterizacion existente.
- 39 comprobaciones PHP/MariaDB.
- Bootstrap SQL v11.
- Ninguna modificacion productiva.

## R39-F5 — Dependencia PDO explicita

La funcion interna de eliminacion recibe un proveedor
de conexiones PDO en lugar de llamar directamente a db().

La funcion publica eliminarMateriaSeguraR36H mantiene
su firma y entrega la funcion db como proveedor.

El proveedor se evalua despues de validar los IDs.
Esto preserva el orden anterior de validaciones.

Se conservan:

- El SQL original.
- El control de propiedad.
- El rechazo de transacciones anidadas.
- Las reglas de eliminacion y desvinculacion.
- La estructura de excepciones.
- El wrapper publico original.

Se agregan seis comprobaciones de integracion:

- Contrato del proveedor.
- Rechazo de identificador invalido.
- Conexion diferida para entradas invalidas.
- Rechazo de objeto perteneciente a otro usuario.
- Rechazo de transaccion anidada.
- Integridad de los datos tras los rechazos.

Este cambio introduce inyeccion de dependencias,
pero el servicio sigue utilizando SQL directamente.

La separacion entre reglas de aplicacion y consultas
SQL sigue siendo una tarea posterior.

## R39-F6 — Reglas de dominio independientes

Se incorpora `DeletionPolicy.php` con tres reglas
puras para la eliminacion segura de Materias:

- Validacion de identificadores.
- Rechazo de referencias cruzadas entre usuarios.
- Bloqueo del borrado con eventos asociados.

Las reglas no dependen de PDO ni de MariaDB.

`Service.php` conserva las consultas, los bloqueos
FOR UPDATE, las transacciones y la gestion de rollback.

Las excepciones y sus mensajes se mantienen.

El archivo publico del repositorio y el wrapper
de compatibilidad permanecen intactos.

Se agregan diez pruebas de reglas sin base de datos.
Las 45 pruebas PHP/MariaDB existentes deben continuar
aprobadas.

Esta fase no introduce todavia una interfaz de
persistencia ni un modelo completo de dominio.

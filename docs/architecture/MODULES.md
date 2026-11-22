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

# R42 — Quality Gate de Agenda Personal

## Objetivo

Unificar las verificaciones de calidad del repositorio
antes de incorporar cambios al código o preparar releases.

El Quality Gate no instala la aplicación, no despliega
a producción y no publica cambios automáticamente.

## Comandos

Ejecutar desde la raíz del repositorio:

```bash
bash tests/run-quality-gate.sh --static
bash tests/run-quality-gate.sh --php
bash tests/run-quality-gate.sh --integration
```

Si no se indica un argumento, el modo predeterminado es
`--static`.

## Modo --static

Comprueba:

- Sintaxis Bash de los scripts de pruebas.
- Sintaxis Python mediante AST.
- Inventario de archivos PHP de pruebas.
- Errores de espacios en el diff Git no preparado.

No ejecuta PHP, Docker ni bases de datos.

Este modo no reemplaza una revisión de seguridad,
un análisis de secretos ni las pruebas de integración.

## Modo --php

Ejecuta las validaciones estáticas y reutiliza
`tests/run-php-isolated.sh`.

Incluye:

- Comprobación de sintaxis PHP.
- Caracterización de TOTP.
- Validaciones de registro y rate limiting.
- Reglas de eliminación de Materias.
- Reglas de eliminación de Tareas.

Reutiliza una imagen PHP local de Docker.
No requiere instalar PHP en el host Debian.

El contenedor de esta suite utiliza código de solo
lectura, red deshabilitada y extracción de imágenes
deshabilitada.

## Modo --integration

Ejecuta las validaciones estáticas y PHP anteriores,
además de las pruebas de integración de R39.

Comprueba:

- Repositorios PHP con datos multiusuario.
- Aislamiento tenant de Materias y Tareas.
- Sesiones autenticadas y autorización HTTPS.
- Protección CSRF y operaciones entre usuarios.
- Autenticación MFA y concurrencia.

La integración utiliza MariaDB efímera, cuentas
sintéticas y un servidor HTTPS de prueba.

Requiere Docker, imágenes locales y recursos suficientes.
No utilizar la base de datos productiva como destino
de pruebas mutantes.

## Compatibilidad con ramas

Los ejecutores originales de R39 incluyen controles
de rama vinculados a su desarrollo histórico.

En ramas de desarrollo, R42 utiliza:

`tests/integration/r42_authenticated_bridge.py`

Este adaptador verifica el hash del lanzador histórico,
genera una copia temporal compatible con la rama actual
y ejecuta las pruebas desde esa copia.

Los ejecutores originales de R39 no se modifican.

En `main` se utiliza directamente el lanzador
de integración existente.

Si cambia el lanzador histórico y deja de coincidir
con el SHA-256 esperado, el adaptador debe bloquearse.
No actualizar el hash sin revisar el cambio y
volver a ejecutar las pruebas.

La compatibilidad con nombres de futuras ramas está
implementada, pero su ejecución desde otra rama
todavía requiere una validación independiente.

## Requisitos y portabilidad

- Git, Bash y Python 3.
- Docker disponible para `--php` y `--integration`.
- Permisos suficientes para ejecutar Docker.
- Imágenes locales previamente disponibles.
- Directorio de desarrollo separado de producción.

El adaptador actual conserva una ruta absoluta del
servidor de desarrollo original. Su portabilidad entre
máquinas distintas todavía no está validada.

No existe aún un workflow de GitHub Actions.
Las ejecuciones actuales son manuales y locales.

## Evidencia de R42-C1-R2

En noviembre de 2026 se verificaron:

- 7 scripts Bash con sintaxis válida.
- 3 scripts Python con sintaxis válida.
- 67 archivos PHP con lint aprobado.
- 41 pruebas de caracterización PHP.
- 45 pruebas de repositorios multiusuario.
- 33 pruebas del repositorio de tareas.
- 139 pruebas HTTPS autenticadas.
- 15 verificaciones de concurrencia MFA.

Total: 273 verificaciones funcionales aprobadas,
además de los controles de sintaxis.

La ejecución confirmó la eliminación de MariaDB
temporal y no reportó modificaciones productivas.

Estos resultados corresponden a esa ejecución;
no garantizan automáticamente ejecuciones posteriores.

## Interpretación de resultados

Resultados esperados:

- `QUALITY_GATE=PASS_STATIC`
- `QUALITY_GATE=PASS_PHP_ISOLATED`
- `QUALITY_GATE=PASS_INTEGRATION_EPHEMERAL`

Un error o un resultado incompleto bloquea la
aprobación de la validación correspondiente.

Ante un fallo:

1. Conservar la salida de la terminal.
2. Identificar el ejecutor y la fase afectados.
3. Comprobar el estado de Git.
4. Revisar los recursos temporales de Docker.
5. Corregir la causa antes de repetir la suite.

No modificar producción ni ejecutar restauraciones
productivas como respuesta a un fallo de pruebas.

## Limitaciones

El Quality Gate no certifica por sí solo:

- Seguridad integral frente a Internet.
- Comportamiento del proxy HTTPS público.
- Escalabilidad bajo carga real.
- Recuperación completa ante desastres.
- Compatibilidad con cualquier infraestructura.
- Ausencia absoluta de vulnerabilidades.

Su propósito es automatizar regresiones conocidas y
apoyar las revisiones antes de cada release.

Consultar `docs/operations/RELEASE_RUNBOOK.md`
antes de autorizar despliegues productivos.

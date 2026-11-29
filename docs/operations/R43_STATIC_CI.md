# R43 — Controles de secretos y CI estático

## Objetivo

Añadir controles preventivos antes de publicar cambios
en el repositorio Agenda Personal.

R43 complementa el Quality Gate desarrollado en R42.
No instala, actualiza ni despliega la aplicación.

## Escáner de secretos

Archivo:

`tests/security/scan_tracked_secrets.py`

Comandos:

```bash
python3 -B tests/security/scan_tracked_secrets.py --self-test
python3 -B tests/security/scan_tracked_secrets.py --check
```

El escáner revisa archivos versionados por Git y
archivos nuevos que no estén ignorados.

También inspecciona el contenido de los blobs
preparados para commit cuando corresponda.

Comprueba nombres de archivos sensibles y patrones
reconocibles de claves privadas, tokens y credenciales.

Ante un hallazgo, muestra el archivo y la categoría,
sin imprimir el valor detectado.

Un resultado PASS significa que no se encontraron
coincidencias con las reglas configuradas.

## Integración con el Quality Gate

El modo estático ejecuta:

- Comprobación sintáctica de Bash.
- Comprobación sintáctica de Python.
- Inventario de pruebas PHP.
- Comprobación Git de espacios.
- Autopruebas del escáner.
- Revisión preventiva de secretos.

Comando:

```bash
bash tests/run-quality-gate.sh --static
```

Los modos `--php` y `--integration` conservan sus
pruebas y ejecutan también los controles estáticos.

Consultar `docs/operations/R42_QUALITY_GATE.md`.

## GitHub Actions

Workflow:

`.github/workflows/quality-static.yml`

Eventos previstos:

- Pull requests dirigidos a `main`.
- Pushes a `main`.
- Ejecución manual.

El workflow utiliza un runner hospedado por GitHub,
un checkout sin persistencia de credenciales y
permisos de lectura sobre el contenido.

Ejecuta exclusivamente el Quality Gate estático.

No necesita secretos del servidor ni acceso a Docker,
MariaDB o la instalación productiva.

El funcionamiento real del workflow deberá
confirmarse desde la pestaña Actions de GitHub
después de publicarlo.

## Prueba de rechazo

Durante R43 se prepara una prueba negativa usando
un marcador sintético de clave privada en un archivo
temporal no ignorado.

El resultado esperado es que el escáner bloquee
el control y que, tras eliminar el marcador,
el Quality Gate vuelva a aprobar.

No utilizar secretos reales para probar el escáner.

## Limitaciones

El escáner no examina automáticamente:

- Todo el historial de commits Git.
- Archivos nuevos excluidos por `.gitignore`.
- Formatos de secretos desconocidos.
- Credenciales ofuscadas o cifradas.
- Todos los posibles secretos de terceros.

Tampoco reemplaza una auditoría especializada.
Los falsos positivos y falsos negativos son posibles.

El comando `git diff --check` del ejecutor actual
comprueba diferencias del directorio de trabajo;
en un checkout limpio de CI no constituye una
auditoría retrospectiva de espacios de los commits.

El workflow CI inicialmente no ejecuta pruebas
PHP, HTTPS ni MariaDB: esas suites permanecen
disponibles para ejecución local.

## Seguridad operativa

No agregar claves MFA, archivos privados,
cookies, tokens ni bases productivas al repositorio.

Si el escáner detecta material sensible,
detener la publicación y revisar el archivo.

Si un secreto real llegó a exponerse, retirarlo
del contenido futuro no es suficiente: evaluar
su revocación y rotación.

No usar un resultado PASS como certificación
de seguridad integral o de preparación SaaS.

## Referencias

- `docs/DEPLOYMENT.md`
- `docs/operations/R42_QUALITY_GATE.md`
- `docs/operations/RELEASE_RUNBOOK.md`

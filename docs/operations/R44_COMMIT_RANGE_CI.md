# R44 — Validación de cambios confirmados en CI

## Objetivo

Complementar los controles de calidad de R42 y R43
con una comprobación de espacios sobre diferencias
entre commits.

La rama `main` utiliza un Ruleset activo para exigir
pull requests y la comprobación obligatoria
`Static checks and secret scan`.

## Quality Gate

Ejecutor:

`tests/run-quality-gate.sh`

Se conserva la validación existente del directorio
de trabajo mediante `git diff --check`.

Cuando recibe `R44_DIFF_BASE` y `R44_DIFF_HEAD`,
el ejecutor comprueba adicionalmente:

- Identificadores SHA completos de 40 caracteres.
- Existencia de ambos commits en Git.
- Coincidencia del HEAD con el SHA esperado.
- Relación de ascendencia entre base y HEAD.
- Ausencia de errores detectados por `git diff --check`
  en la diferencia final entre ambos commits.

En GitHub Actions, la falta del rango requerido
produce un fallo cerrado.

La ejecución local sin variables R44 conserva el
comportamiento anterior y señala que se omite el
control de rango.

## GitHub Actions

Workflow:

`.github/workflows/quality-static.yml`

El checkout descarga el historial Git necesario.

La selección del rango depende del evento:

- Pull request: SHA base del PR hasta el commit
  examinado por el runner, normalmente un merge
  temporal preparado por GitHub.
- Push a main: SHA anterior al push hasta el HEAD.
- Ejecución manual: commit padre inmediato hasta HEAD.

El control compara la diferencia final del rango.
No garantiza que todos los commits intermedios estén
libres de errores si un commit posterior los corrige.

Los pushes iniciales sin commit anterior válido
no están cubiertos por este mecanismo y se rechazan
si el rango no puede verificarse.

## Prueba negativa R44

Se utiliza un repositorio Git temporal independiente
con un commit que introduce espacios al final de
una línea.

El escenario prueba que:

1. El directorio de trabajo puede estar limpio.
2. El error permanece dentro del commit.
3. El Quality Gate rechaza la diferencia confirmada.

Los commits y archivos sintéticos se eliminan
junto con el repositorio temporal al terminar.

## Límites de seguridad

El workflow ejecuta únicamente pruebas estáticas.

No utiliza Docker, no conecta a la base productiva
y no realiza despliegues.

Conserva permisos GitHub de solo lectura y un
checkout sin credenciales persistentes.

El escáner R43 sigue siendo preventivo, no exhaustivo.

Un resultado PASS no constituye una certificación
integral de seguridad.

## Referencias

- `docs/DEPLOYMENT.md`
- `docs/operations/R42_QUALITY_GATE.md`
- `docs/operations/R43_STATIC_CI.md`
- `docs/operations/RELEASE_RUNBOOK.md`

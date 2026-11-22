# Agenda Personal — Pruebas aisladas R39

## Objetivo

Ejecutar verificaciones de PHP sin modificar la aplicación
productiva ni utilizar datos reales.

## Ejecución

Desde el repositorio de desarrollo:

```bash
sudo -v
bash tests/run-php-isolated.sh
python3 -B tests/architecture/r39_baseline_guard.py
```

## Aislamiento

El ejecutor utiliza una imagen PHP local ya disponible
en Docker, identificada desde `agenda-personal-web`.

El contenedor de pruebas:

- Es temporal.
- No tiene acceso a la red.
- Monta únicamente el repositorio en solo lectura.
- Utiliza el UID/GID del usuario SSH.
- No incorpora capacidades Linux adicionales.
- Tiene límites de memoria, CPU y procesos.
- No modifica los contenedores existentes.

El runner depende actualmente de la disponibilidad
de la imagen local del contenedor productivo. Esto es
una dependencia del entorno de desarrollo, no una
dependencia funcional de las pruebas.

## Cobertura inicial

1. Sintaxis de archivos PHP.
2. TOTP: vectores RFC 6238 y validaciones básicas.
3. Registro: generación de buckets seudonimizados,
   límites, normalización y separación de claves.

## Limitaciones

Estas pruebas no verifican:

- Operaciones SQL ni transacciones.
- Límites de intentos efectivos en MariaDB.
- Autenticación HTTP de extremo a extremo.
- Sesiones y cookies.
- Aislamiento de datos entre usuarios.
- Funciones de las páginas ni JavaScript.
- Seguridad del proxy HTTPS.

La cobertura se ampliará antes de comenzar
refactorizaciones que afecten estas áreas.

El guardián R39 es temporal: actualmente exige que
`app/`, `public/` y `database/` permanezcan idénticos
al commit de referencia. Deberá evolucionar hacia
pruebas de comportamiento antes de permitir cambios
de runtime.

# Agenda Personal — Manual operativo de releases

## Objetivo

Establecer un proceso reproducible para actualizar Agenda Personal
sin afectar datos, autenticación ni otros servicios del servidor.

Este documento es un procedimiento de control, no un instalador.
No ejecutar despliegues automáticamente desde GitHub.

## Entornos

- Desarrollo: repositorio Git versionado.
- Producción: directorio independiente montado en el contenedor web.
- Base de datos: MariaDB productiva independiente de los tests.
- Configuración privada: `/run/agenda/agenda.env` dentro de Docker.

Las rutas absolutas pertenecen al despliegue original y
deben revisarse antes de utilizarlas en otros servidores.

## 1. Preflight obligatorio

Antes de modificar producción:

1. Comprobar la rama, el commit y el estado limpio de Git.
2. Confirmar el commit de destino y los archivos afectados.
3. Comparar hashes entre Git y los archivos productivos.
4. Identificar diferencias deliberadas de configuración.
5. Comprobar los servicios Docker involucrados.
6. Revisar que no existan datos privados en los cambios.

No desplegar el repositorio completo mediante copias masivas.

## 2. Respaldo y recuperación

Preparar antes del despliegue:

- Copia íntegra de cada archivo que será reemplazado.
- Hash SHA-256 de cada copia original y candidata.
- Manifest con commit, rutas y hashes.
- Procedimiento explícito de rollback.
- Respaldo SQL restaurable si el cambio afecta a MariaDB.

La configuración privada y las claves MFA requieren
respaldo protegido independiente del código fuente.

No almacenar secretos, bases productivas ni respaldos en Git.

Si un archivo privado está montado mediante bind mount directo,
no reemplazar su inode mediante rename sin evaluar el montaje.

## 3. Pruebas fuera de producción

Ejecutar las pruebas aplicables al alcance del cambio.

Suites existentes:

```bash
bash tests/integration/https_session_ephemeral.sh
bash tests/integration/https_authenticated_ephemeral.sh
```

Estas suites utilizan contenedores temporales y datos sintéticos.
Comprobar previamente disponibilidad de memoria e imágenes Docker.

No conectar suites mutantes a la base productiva.
Los resultados históricos no sustituyen una nueva ejecución.

## 4. Línea base HTTP

Antes de cambiar endpoints, registrar códigos HTTP y redirecciones.

Para los cinco endpoints de autenticación de R40,
la matriz comprobada fue:

| Ruta | HTTPS válido | Host inválido | HTTP no autorizado |
|---|---:|---:|---:|
| login.php | 200 | 308 | 308 |
| registro.php | 200 | 308 | 308 |
| mfa-verificar.php | 303 | 403 | 403 |
| mfa-configurar.php | 303 | 403 | 403 |
| admin-invitaciones.php | 303 | 308 | 308 |

En las respuestas 308, verificar el destino Location
propio de cada endpoint; no exigir siempre `/login.php`.

Verificar también las redirecciones 303 hacia login
cuando no existe una sesión autenticada.

Esta matriz caracteriza R40, no necesariamente
versiones futuras.

## 5. Despliegue controlado

Solo con las pruebas y respaldos aprobados:

1. Limitar la operación a los archivos autorizados.
2. Comprobar hashes originales inmediatamente antes del cambio.
3. Instalar dependencias compartidas antes de sus consumidores.
4. Sustituir cada archivo conservando permisos y propietario.
5. Comprobar hashes en host y dentro del contenedor.
6. Validar configuración privada y errores de PHP.
7. Comparar respuestas HTTP con la línea base.
8. Registrar el resultado final.

Los reemplazos individuales no constituyen una transacción
atómica conjunta. Elegir una ventana sin usuarios activos
cuando corresponda.

No reiniciar contenedores ajenos ni ejecutar migraciones SQL
si no forman parte del alcance aprobado.

## 6. Validación funcional

Confirmar desde la ruta HTTPS habitual:

- Inicio y cierre de sesión.
- Navegación por Inicio, Agenda, Tareas y Materias.
- Acceso a registro mediante invitaciones.
- Administración de invitaciones con rol autorizado.
- Configuración o verificación MFA según el estado del usuario.
- Persistencia y caducidad de sesión.
- Separación de datos entre usuarios, cuando corresponda.

No utilizar cuentas reales para pruebas destructivas.

## 7. Rollback

Ante respuestas inesperadas, errores 403/503 o fallos de sesión:

1. Detener nuevas modificaciones.
2. Identificar los archivos instalados mediante hashes.
3. Verificar los archivos originales del respaldo.
4. Restaurar únicamente los archivos correspondientes.
5. Retirar módulos nuevos solo si se identifica
   inequívocamente la versión instalada por el despliegue.
6. Volver a comprobar hashes y línea base HTTP.
7. Verificar acceso funcional desde el navegador.
8. Registrar el incidente y su causa.

No ejecutar restauraciones ciegas si aparecen modificaciones
de terceros o hashes inesperados.

Un fallo de rollback requiere intervención y diagnóstico.
No declarar éxito hasta verificar el sistema recuperado.

## 8. Cierre

Registrar commit, alcance, pruebas ejecutadas, resultado,
estado de Git, ubicación privada del respaldo y limitaciones.

La verificación HTTP interna no certifica por sí sola la
seguridad del proxy externo, TLS público o exposición SaaS.

Consultar también `docs/DEPLOYMENT.md`.

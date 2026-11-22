# R39 — Integracion real PHP y MariaDB

## Proposito

Verificar el comportamiento de los repositorios PHP
existentes utilizando dos usuarios ficticios.

## Ejecucion

Desde la rama de desarrollo:

```bash
sudo -v
bash tests/integration/php_tenant_ephemeral.sh
```

## Aislamiento

La instancia MariaDB utiliza Docker network=none.

El contenedor PHP comparte exclusivamente el espacio
de red de esa MariaDB mediante network=container.

No existen puertos publicados, acceso a las redes
productivas ni volumenes persistentes.

El repositorio se monta en modo solo lectura.

La configuracion SQL es temporal, se genera fuera
del repositorio y se elimina al finalizar.

No se utilizan contrasenas ni usuarios reales.

## Cobertura

- Conexion PDO MySQL al esquema de prueba.
- Listado de materias por usuario.
- Consulta de materia propia y ajena.
- Rechazo de modificaciones ajenas.
- Rechazo de borrado ajeno.
- Listado de tareas por usuario.
- Consulta de tarea propia y ajena.
- Rechazo de vinculacion a materia ajena.
- Creacion valida de tarea propia.

## Limitaciones

Estas pruebas caracterizan los repositorios PHP,
no el control de acceso HTTP ni las sesiones.

La prueba se concentra en Materias y Tareas.
No certifica los demas modulos ni todas las
operaciones posibles de esos repositorios.

Falta verificar autenticacion, rutas API,
reglas de negocio completas y aislamiento
por usuario desde la capa HTTP.

El guardián arquitectónico continua impidiendo
cambios de runtime durante esta fase.

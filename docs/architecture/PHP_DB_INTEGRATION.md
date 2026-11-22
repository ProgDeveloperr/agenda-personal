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

## Ampliacion R39-F2

Se agregaron doce comprobaciones de integracion sobre
los caminos legitimos del repositorio de Materias:

- Creacion de una materia propia.
- Visibilidad exclusiva para su propietario.
- Actualizacion propia y persistencia.
- Desactivacion y reactivacion.
- Rechazo de eliminacion por otro usuario.
- Eliminacion valida de una materia sin dependencias.
- Comprobacion de que los datos ajenos permanecen intactos.

Total esperado: 27 comprobaciones PHP/MariaDB.

El contador se obtiene directamente de las aserciones
ejecutadas, en lugar de mantener una cifra fija.

Estas pruebas no certifican todo el modulo. Todavia
faltan operaciones con eventos, tareas vinculadas,
concurrencia, sesiones y controladores HTTP.

## R39-F3 — Contratos de eliminacion segura

Doce nuevas comprobaciones de integracion:

- Materia con tarea propia: eliminacion y desvinculacion.
- Preservacion de tareas de otros usuarios.
- Materia con evento: rechazo de eliminacion.
- Preservacion de datos despues de un rechazo.
- Eliminacion posterior al retiro del evento.
- Referencia cruzada ficticia entre usuarios.
- Bloqueo de eliminacion ante esa referencia.
- Limpieza y eliminacion posterior autorizada.

Se utilizan exclusivamente registros sinteticos
en MariaDB efimera.

Total esperado: 39 comprobaciones de integracion.

No representa una certificacion global de seguridad.

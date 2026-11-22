# R39 — Staging SQL reproducible

## Estado verificado

El ensayo R39-E2B reconstruyo correctamente:

- Esquema inicial v10: 9 tablas.
- Migraciones 011, 012, 013 y 014.
- Esquema final v11: 14 tablas y 21 claves foraneas.

No se consultaron ni copiaron datos productivos.

## Ejecucion

Desde el repositorio de desarrollo:

```bash
sudo -v
bash tests/integration/v11_ephemeral.sh
```

## Aislamiento

La prueba utiliza una imagen MariaDB local.

- Contenedor efimero.
- Red Docker deshabilitada.
- Sin puertos publicados.
- Sin volumenes persistentes.
- Directorio de datos en tmpfs.
- Limite de 768 MB RAM y una CPU.
- Datos ficticios definidos en tests/fixtures/.
- Eliminacion del contenedor al finalizar.

La cuenta root temporal sin contrasena no tiene red.
Nunca se utiliza la instancia productiva de MariaDB.

## Alcance de las pruebas

- Bootstrap v10 y migraciones hasta v11.
- Cantidad de tablas y claves foraneas.
- Insercion de dos usuarios ficticios.
- Dos materias y dos tareas.
- Consultas filtradas explicitamente por user_id.
- Unicidad de codigo de materia por usuario.
- Rechazo de claves foraneas con usuarios inexistentes.

## Limitaciones y riesgos pendientes

Las consultas SQL filtradas no demuestran que todos
los repositorios PHP apliquen correctamente user_id.

Las FK de propietario tampoco garantizan, por si solas,
que relaciones entre distintas tablas pertenezcan
al mismo usuario.

No se valida:

- Equivalencia exacta con el esquema productivo.
- Autenticacion ni sesiones HTTP.
- Acceso cruzado mediante controladores o APIs.
- Transacciones completas de los repositorios PHP.
- Migraciones sobre bases con datos preexistentes.
- Politicas del proxy HTTPS.

No utilizar este procedimiento como instalador
de produccion.

La siguiente fase debe ejecutar repositorios PHP
contra una base independiente con datos ficticios.

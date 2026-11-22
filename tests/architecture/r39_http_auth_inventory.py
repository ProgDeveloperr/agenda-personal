#!/usr/bin/env python3

"""R39-H1: static HTTP route/authentication inventory."""

from pathlib import Path
import hashlib
import re
import sys

ROOT = Path(__file__).resolve().parents[2]
PUBLIC = ROOT / "public"
REPORT = ROOT / "docs/architecture/HTTP_AUTH_INVENTORY.md"

BASE = "7b83bf0"

CORE = {
    "public/index.php",
    "public/hoy.php",
    "public/semana.php",
    "public/calendario.php",
    "public/agenda.php",
    "public/materia.php",
    "public/materias.php",
    "public/tareas.php",
    "public/vida.php",
    "public/rendimiento.php",
    "public/notificaciones.php",
    "public/sistema.php",
    "public/api/quick-add.php",
    "public/api/search.php",
    "public/api/notifications.php",
    "public/api/vida.php",
}

SPECIAL = {
    "public/login.php",
    "public/logout.php",
    "public/registro.php",
    "public/mfa-configurar.php",
    "public/mfa-verificar.php",
    "public/admin-invitaciones.php",
}

EXPECTED = CORE | SPECIAL

def fail(reason):
    print("R39_HTTP_AUTH_INVENTORY=FAIL")
    print("REASON=" + reason)
    sys.exit(1)

def read(relative):
    path = ROOT / relative
    if not path.is_file() or path.is_symlink():
        fail("INVALID_SOURCE_FILE:" + relative)
    return path.read_text(encoding="utf-8")

if len(CORE) != 16 or len(SPECIAL) != 6:
    fail("ROUTE_MANIFEST_INVALID")

actual = {
    path.relative_to(ROOT).as_posix()
    for path in PUBLIC.rglob("*.php")
}

if actual != EXPECTED:
    print("EXPECTED_ONLY=", sorted(EXPECTED - actual))
    print("UNEXPECTED_ROUTES=", sorted(actual - EXPECTED))
    fail("PUBLIC_ROUTE_MANIFEST_CHANGED")

security = read("app/security.php")
tenant = read("app/tenant_context.php")
auth = read("app/auth.php")

if "tenant_context.php" not in security:
    fail("SECURITY_TENANT_IMPORT_MISSING")

if not re.search(
    r"function\s+contextoTenantWebActual\s*\(",
    tenant
):
    fail("TENANT_CONTEXT_FUNCTION_MISSING")

if not re.search(
    r"return\s+agendaExigirAutenticacion\s*\(",
    tenant
):
    fail("AUTHENTICATION_CHAIN_CHANGED")

if not re.search(
    r"function\s+agendaExigirAutenticacion\s*\(",
    auth
):
    fail("AUTHENTICATION_FUNCTION_MISSING")

if not re.search(
    r"function\s+contextoTenantWebActualId\s*\(",
    tenant
):
    fail("TENANT_ID_FUNCTION_MISSING")

rows = []
csrf_review = []
source_hashes = []

for relative in sorted(EXPECTED):
    source = read(relative)
    prefix = source[:1800]

    digest = hashlib.sha256(
        source.encode("utf-8")
    ).hexdigest()[:12]

    source_hashes.append((relative, digest))

    has_security = bool(re.search(
        r"require_once\s+['\"]/var/www/app/security\.php['\"]",
        prefix
    ))

    tenant_match = re.search(
        r"\bcontextoTenantWebActual(?:Id)?\s*\(",
        prefix
    )

    has_tenant = tenant_match is not None

    has_csrf_signal = any(
        token in source
        for token in (
            "validarCsrf(",
            "csrf_token",
            "hash_equals(",
        )
    )

    has_request_processing = any(
        token in source
        for token in (
            "$_POST",
            "REQUEST_METHOD",
        )
    )

    if relative in CORE:
        if not has_security:
            fail("CORE_SECURITY_BOOTSTRAP_MISSING:" + relative)

        if not has_tenant:
            fail("CORE_TENANT_CONTEXT_MISSING:" + relative)

        if relative == "public/sistema.php":
            if not (
                "['rol']" in prefix
                and "'ADMIN'" in prefix
            ):
                fail("SYSTEM_ADMIN_ROLE_SIGNAL_MISSING")

            classification = "Sesion + rol ADMIN"
        else:
            classification = "Sesion / tenant"

    else:
        classification = "Revision especial"

    csrf_label = (
        "Detectada"
        if has_csrf_signal
        else "No detectada"
    )

    method_label = (
        "Detectado"
        if has_request_processing
        else "No detectado"
    )

    rows.append(
        f"| `{relative}` | {classification} | "
        f"{method_label} | {csrf_label} | `{digest}` |"
    )

    if has_request_processing and not has_csrf_signal:
        csrf_review.append(relative)

report = """# R39-H1 — Inventario de autenticacion HTTP

## Alcance

Auditoria estatica reproducible de los puntos de
entrada PHP versionados en el repositorio de desarrollo.

Baseline: `7b83bf0`.

No se ejecutan solicitudes HTTP ni sesiones reales.
No se analiza la base de datos productiva.

## Resultado

- Rutas PHP inventariadas: 22.
- Rutas funcionales con bootstrap y contexto tenant: 16.
- Flujos especiales pendientes de revision manual: 6.
- Cadena estatica de contexto tenant: verificada.

La presencia de funciones de seguridad en el codigo
NO certifica que la autorizacion sea correcta.

## Inventario

Las columnas de metodo y CSRF muestran solamente
indicios presentes en el codigo fuente. No representan
una prueba de eficacia ni de cobertura completa.

| Archivo | Clasificacion | Senal de metodo | Senal CSRF | SHA256 inicial |
|---|---|---|---|---|
"""

report += "\n".join(rows) + "\n"

report += """
## Flujos especiales

Se requiere inspeccion independiente de:

- Login y recuperacion de contexto de sesion.
- Registro e invitaciones.
- Configuracion y verificacion de MFA.
- Logout.
- Administracion de invitaciones.

En esos flujos, la ausencia de
`contextoTenantWebActualId()` no demuestra por
si misma una vulnerabilidad. Algunos necesitan
funcionar antes de completar la autenticacion.

## Autorizacion HTTP pendiente

La revision dinamica debera comprobar:

1. Peticiones sin sesion.
2. Peticiones con sesion vencida.
3. Accesos entre dos usuarios distintos.
4. Accesos a funciones exclusivas de ADMIN.
5. Peticiones POST sin token CSRF.
6. Peticiones POST con token CSRF incorrecto.
7. Identificadores de objetos ajenos.
8. Rechazo de operaciones recurrentes prohibidas.
9. Ausencia de datos cruzados en respuestas JSON.
10. Consistencia de errores y codigos HTTP.

## Limitaciones

La auditoria no ejecuta PHP ni verifica respuestas HTTP.

El analisis es estatico y utiliza patrones
acotados. Puede no detectar mecanismos indirectos,
fallos en condiciones o rutas fuera del inventario.

La implementacion productiva puede diferir de
los archivos del repositorio de desarrollo.
Es obligatorio comparar ambos entornos antes
de autorizar cualquier despliegue.

No se debe interpretar esta auditoria como
certificacion de seguridad SaaS.
"""

if csrf_review:
    report += "\n## Revision adicional de senales CSRF\n\n"
    for relative in sorted(csrf_review):
        report += f"- `{relative}`\n"

report = report.rstrip("\n") + "\n"

if len(rows) != 22:
    fail("ROUTE_COUNT_MISMATCH")

if "--write" in sys.argv[1:]:
    REPORT.write_text(
        report,
        encoding="utf-8"
    )
    print("REPORT_CREATED=YES")

elif "--check" in sys.argv[1:]:
    if not REPORT.is_file():
        fail("REPORT_NOT_FOUND")
    if REPORT.read_text(encoding="utf-8") != report:
        fail("REPORT_NOT_REPRODUCIBLE")
    print("REPORT_REPRODUCIBLE=PASS")

else:
    fail("EXPECTED_WRITE_OR_CHECK_MODE")

print("HTTP_ROUTE_TOTAL=22")
print("CORE_TENANT_ROUTES=16")
print("SPECIAL_FLOW_REVIEW=6")
print("AUTH_CONTEXT_CHAIN=PASS_STATIC")
print("RUNTIME_FILES_MODIFIED=NO")
print("HTTP_SECURITY_CERTIFIED=NO")
print("R39_HTTP_AUTH_INVENTORY=PASS_STATIC_BASELINE")

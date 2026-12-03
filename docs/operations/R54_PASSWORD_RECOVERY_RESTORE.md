# R54 — Recuperación de contraseña y restauración

La clave de emergencia se vincula a `auth_version`; una restauración anterior puede recuperar ambos valores y reactivar una clave consumida. Un incremento de la versión no es una solución general debido a colisiones con versiones anteriores.

## Requisito obligatorio de restauración (no ejecutar sobre producción como prueba)

1. Mantener todos los accesos web y procesos que escriban en la base restaurada detenidos o aislados. Verificar destino y respaldo; no usar un respaldo real para probar este procedimiento.
2. Restaurar y reconciliar esquema y estado de seguridad con el procedimiento R53 vigente (sesiones, contraseñas, roles, suspensiones y MFA); reconciliar además las supresiones de datos y los documentos legales. No asumir que la base restaurada es una fuente actual de autorización.
3. Verificar que existe la migración 018 en la instancia restaurada; si el respaldo es anterior, aplicar las migraciones faltantes mediante un release revisado. Antes de permitir accesos, invalidar **todas** las claves de recuperación de contraseña de esa instancia mediante una transacción administrativa que elimine únicamente las filas de `usuario_password_recuperacion`. Confirmar `COUNT(*)=0`. No eliminar las tablas MFA ni la evidencia legal. Si falla cualquier verificación, mantener el servicio cerrado.
4. Comprobar que el procedimiento anterior de invalidación de sesiones y reconciliación de seguridad R53 se haya ejecutado; comunicar a los usuarios que deben generar nuevas claves desde una sesión autenticada. Reabrir únicamente tras validar integridad y controles de acceso.

El ensayo aislado realiza dos restauraciones de un volcado sintético y verifica el replay antes y después del borrado. No automatiza la restauración productiva. Este control forma parte del [runbook R53](../security/r53-restore-runbook.md). El operador debe confirmar su ejecución antes de reabrir el servicio. No realizar el borrado durante un despliegue normal. La restauración productiva integral no ha sido ensayada.

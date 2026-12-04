# R54-E4-A — Exportación personal (release de autoservicio)

Formato JSON versionado, perfil propio y doce secciones. Los identificadores de entidades se conservan como cadenas decimales para evitar pérdida de precisión. Las referencias a materias, eventos, series y tareas se comprueban por propietario; una referencia cruzada se representa como null. No se ofrece importación automática.

| Tabla | Tratamiento |
|---|---|
| usuarios | Perfil, rol, estado y fechas; no password_hash ni auth_version |
| preferencias_usuario | Preferencias persistidas propias |
| materias | Registros propios |
| eventos_academicos | Registros propios y referencias verificadas |
| series_tareas | Registros propios y referencias verificadas |
| tareas | Registros propios y referencias verificadas; no columna generada |
| calendario_vida | Registros propios |
| notificaciones | Contenido y estado propios; sin clave_unica; referencias verificadas |
| usuario_aceptaciones_legales | Versiones, huellas de documentos y fecha propias |
| invitaciones_registro | Fecha de utilización propia; no token ni identidad de terceros |
| admin_user_audit | Acción, estado y fecha cuando el usuario es el destinatario; no actor, versiones ni acciones sobre otros usuarios |
| usuario_mfa | Estado y fecha de activación, no secreto ni contadores |
| usuario_password_recuperacion | Estado de disponibilidad y fecha de generación, no hash ni versión de autenticación |
| usuario_mfa_recuperacion | Excluida del JSON: material interno de autenticación |
| notificaciones_exclusiones_r36j2 | Excluida: huellas internas de supresión de notificaciones |
| registro_rate_limits | Excluida: contadores internos y huellas de seguridad |
| configuracion | Excluida: configuración global |

La descarga de autoservicio no sustituye el procedimiento de acceso de datos personales: las solicitudes sobre registros técnicos, respaldos, datos no incluidos, datos de terceros y exportaciones grandes se deben revisar por el canal de privacidad. Las notas libres pueden contener información que el propio usuario introdujo sobre terceros. No prometer que se detecta o anonimiza texto libre.

Reautenticación mediante contraseña actual, identidad y auth_version de la sesión (la acción POST de Mi cuenta obtiene ambos exclusivamente de la sesión autenticada; exige HTTPS, CSRF y MFA administrativo cuando está habilitado). Límite compartido de ocho intentos por ventana fija de quince minutos con Mi cuenta. Solo el contador de reautenticación escribe en la base; el snapshot de exportación es REPEATABLE READ, READ ONLY. Verificación de versión y estado al terminar. Límites iniciales 8 MiB, 10.000 registros por sección, 25.000 totales; rechazo sin entregar JSON parcial. La respuesta de descarga utiliza no-store, attachment y nosniff. No registrar el contenido ni incluirlo en URLs. El archivo se entrega en memoria, sin almacenamiento de exportaciones en el servidor.

La funcionalidad no requiere migraciones ni cambios de privilegios. A2, A3 y A4 verificaron el backend, los límites con datos sintéticos, el snapshot y revocación con dos conexiones, y el flujo HTTPS/MFA/CSRF. El candidato definitivo debe superar nuevamente las pruebas antes del despliegue controlado. La medición de memoria de A3 no certifica capacidad HTTP simultánea. Para solicitudes no cubiertas por el JSON, aplicar el [procedimiento de privacidad](R54_LEGAL_RIGHTS.md). No abrir la beta hasta aprobar los controles pendientes de derechos, retención, restauración y revisión legal.

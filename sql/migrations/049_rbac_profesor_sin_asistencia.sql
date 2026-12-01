-- Profesor: sin menú Asistencias (panel, rondín, checada, registros).
DELETE FROM hay_app_meta
WHERE clave IN ('rbac_jerarquia_v3_done', 'rbac_jerarquia_v4_done', 'rbac_jerarquia_v5_done');

DELETE rp FROM role_privilegios rp
INNER JOIN roles r ON r.id_rol = rp.id_rol
WHERE r.clave = 'profesor'
  AND rp.privilegio IN (
    'menu_asistencia',
    'asistencia_lista_grupo',
    'asistencia_checada',
    'asistencia_movil',
    'asistencia_puntualidad',
    'asistencia_personal_manual',
    'asistencia_eliminar_registro'
  );

SELECT 1;

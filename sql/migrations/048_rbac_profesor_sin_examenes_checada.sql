-- Profesor: sin generar/banco de exámenes ni registrar checada de terceros.
-- Fuerza re-sync de privilegios de roles de sistema (jerarquía v4).

DELETE FROM hay_app_meta WHERE clave IN ('rbac_jerarquia_v3_done', 'rbac_jerarquia_v4_done');

DELETE rp FROM role_privilegios rp
INNER JOIN roles r ON r.id_rol = rp.id_rol
WHERE r.clave = 'profesor'
  AND rp.privilegio IN ('menu_examenes', 'asistencia_checada');

SELECT 1;

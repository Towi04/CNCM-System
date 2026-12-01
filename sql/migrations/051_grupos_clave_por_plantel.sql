-- Clave de grupo única por plantel (no global).
-- Permite la misma clave (ej. IS1) en Guerrero y Salamanca.

ALTER TABLE grupos DROP INDEX uq_grupos_clave;
ALTER TABLE grupos ADD UNIQUE KEY uq_grupos_plantel_clave (id_plantel, clave);

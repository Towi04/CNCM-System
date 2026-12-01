-- Preparatoria escolarizada: cuatrimestres, bachillerato y malla.
-- Idempotente vía pe_escolarizada_ensure_schema() en runtime; este archivo documenta el DDL.

ALTER TABLE grupos
  ADD COLUMN IF NOT EXISTS pe_cuatrimestre TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER id_fase_actual,
  ADD COLUMN IF NOT EXISTS pe_bachillerato CHAR(1) NULL COMMENT 'Q,E,F,H' AFTER pe_cuatrimestre,
  ADD COLUMN IF NOT EXISTS id_grupo_pe_origen INT UNSIGNED NULL AFTER pe_bachillerato;

ALTER TABLE alumno_especialidades
  ADD COLUMN IF NOT EXISTS pe_bachillerato CHAR(1) NULL AFTER cuatrimestre_actual,
  ADD COLUMN IF NOT EXISTS pe_periodo_inscripcion VARCHAR(24) NULL AFTER pe_bachillerato;

CREATE TABLE IF NOT EXISTS pe_malla_materia (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  cuatrimestre TINYINT UNSIGNED NOT NULL,
  bachillerato CHAR(1) NULL,
  materia_clave VARCHAR(80) NOT NULL,
  materia_nombre VARCHAR(160) NOT NULL,
  horas_semana DECIMAL(4,1) NOT NULL DEFAULT 0,
  orden SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pe_malla (cuatrimestre, bachillerato, materia_clave)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pe_avance_log (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  id_grupo INT UNSIGNED NOT NULL,
  id_plantel INT UNSIGNED NULL,
  cuatrimestre_anterior TINYINT UNSIGNED NOT NULL,
  cuatrimestre_nuevo TINYINT UNSIGNED NOT NULL,
  bachillerato CHAR(1) NULL,
  alumnos_afectados INT UNSIGNED NOT NULL DEFAULT 0,
  notas VARCHAR(255) NULL,
  id_usuario INT UNSIGNED NULL,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_pe_avance_grupo (id_grupo, creado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pe_calificacion_materia (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  id_alumno INT UNSIGNED NOT NULL,
  id_grupo INT UNSIGNED NOT NULL,
  cuatrimestre TINYINT UNSIGNED NOT NULL,
  materia_clave VARCHAR(80) NOT NULL,
  calificacion DECIMAL(5,2) NULL,
  aprobado TINYINT(1) NULL,
  observaciones VARCHAR(255) NULL,
  capturado_por INT UNSIGNED NULL,
  actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pe_cal (id_alumno, id_grupo, cuatrimestre, materia_clave)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

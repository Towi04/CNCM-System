<?php

/**
 * Preparatoria escolarizada (PE):
 * - Grupo estable en cuatrimestres 1–4
 * - Avance de cuatrimestre + reinicio de inscripción por cobro
 * - División por bachillerato en 5–6 (sufijos -Q/-E/-F/-H)
 */

/** @var array<string, string> */
const PE_BACHILLERATOS = [
    'Q' => 'Químico-Biológico',
    'E' => 'Económico-Administrativo',
    'F' => 'Físico-Matemático',
    'H' => 'Humanidades',
];

function pe_escolarizada_ensure_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        if (function_exists('grupo_clave_ensure_schema')) {
            grupo_clave_ensure_schema($pdo);
        }
    } catch (Throwable $e) {
        // BD incompleta en dev: continuar con DDL PE.
    }
    try {
        if (function_exists('grupo_docente_ensure_schema')) {
            grupo_docente_ensure_schema($pdo);
        }
    } catch (Throwable $e) {
        // ignore
    }
    try {
        if (function_exists('pago_ensure_schema')) {
            pago_ensure_schema($pdo);
        }
    } catch (Throwable $e) {
        // ignore
    }

    try {
        plantel_ensure_column($pdo, 'grupos', 'pe_cuatrimestre', 'TINYINT UNSIGNED NOT NULL DEFAULT 1', 'id_fase_actual');
        plantel_ensure_column(
            $pdo,
            'grupos',
            'pe_bachillerato',
            "CHAR(1) NULL COMMENT 'Q,E,F,H en cuats 5-6'",
            'pe_cuatrimestre'
        );
        plantel_ensure_column($pdo, 'grupos', 'id_grupo_pe_origen', 'INT UNSIGNED NULL', 'pe_bachillerato');
    } catch (Throwable $e) {
        // columnas PE en grupos
    }

    try {
        plantel_ensure_column($pdo, 'alumno_especialidades', 'cuatrimestre_actual', 'VARCHAR(10) NULL', 'inscripcion_cubierta');
        plantel_ensure_column($pdo, 'alumno_especialidades', 'pe_bachillerato', 'CHAR(1) NULL', 'cuatrimestre_actual');
        plantel_ensure_column($pdo, 'alumno_especialidades', 'pe_periodo_inscripcion', 'VARCHAR(24) NULL', 'pe_bachillerato');
    } catch (Throwable $e) {
        // columnas PE en alumno_especialidades
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS pe_malla_materia (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            cuatrimestre TINYINT UNSIGNED NOT NULL,
            bachillerato CHAR(1) NULL COMMENT \'NULL = tronco común; Q/E/F/H = track\',
            materia_clave VARCHAR(80) NOT NULL,
            materia_nombre VARCHAR(160) NOT NULL,
            horas_semana DECIMAL(4,1) NOT NULL DEFAULT 0,
            orden SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            activo TINYINT(1) NOT NULL DEFAULT 1,
            PRIMARY KEY (id),
            UNIQUE KEY uq_pe_malla (cuatrimestre, bachillerato, materia_clave),
            KEY idx_pe_malla_cuat (cuatrimestre, bachillerato, activo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS pe_avance_log (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS pe_calificacion_materia (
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
            UNIQUE KEY uq_pe_cal (id_alumno, id_grupo, cuatrimestre, materia_clave),
            KEY idx_pe_cal_grupo (id_grupo, cuatrimestre),
            KEY idx_pe_cal_alumno (id_alumno, cuatrimestre)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );

    pe_escolarizada_seed_malla($pdo);
}

function pe_escolarizada_grupo_es_pe(array $grupo): bool
{
    $area = strtoupper(trim((string) ($grupo['codigo_area'] ?? '')));
    if ($area === 'PE') {
        return true;
    }
    $clave = strtoupper(trim((string) ($grupo['clave'] ?? '')));
    if (preg_match('/^E?PE[SDMV]?\d+/', $clave) === 1) {
        return true;
    }
    $esp = strtoupper(trim((string) ($grupo['esp_clave'] ?? $grupo['clave_especialidad'] ?? '')));

    return in_array($esp, ['PE', 'PREP-ESC'], true);
}

/** @return list<array{codigo:string,nombre:string}> */
function pe_escolarizada_bachilleratos(): array
{
    $out = [];
    foreach (PE_BACHILLERATOS as $cod => $nom) {
        $out[] = ['codigo' => $cod, 'nombre' => $nom];
    }

    return $out;
}

function pe_escolarizada_seed_malla(PDO $pdo): void
{
    if (function_exists('hay_meta_get') && hay_meta_get($pdo, 'pe_malla_v1') === '1') {
        return;
    }
    $n = (int) $pdo->query('SELECT COUNT(*) FROM pe_malla_materia')->fetchColumn();
    if ($n > 0) {
        if (function_exists('hay_meta_set')) {
            hay_meta_set($pdo, 'pe_malla_v1', '1');
        }

        return;
    }

    $ins = $pdo->prepare(
        'INSERT IGNORE INTO pe_malla_materia
         (cuatrimestre, bachillerato, materia_clave, materia_nombre, horas_semana, orden, activo)
         VALUES (?,?,?,?,?,?,1)'
    );

    $comun = [
        1 => [
            ['algebra', 'Álgebra', 5],
            ['lectura_redaccion', 'Lectura y redacción I', 4],
            ['quimica', 'Química I', 4],
            ['historia_mex', 'Historia de México I', 3],
            ['ingles', 'Inglés I', 3],
            ['computacion', 'Informática I', 3],
            ['tutoria', 'Tutoría', 1],
        ],
        2 => [
            ['geometria', 'Geometría y trigonometría', 5],
            ['lectura_redaccion_2', 'Lectura y redacción II', 4],
            ['quimica_2', 'Química II', 4],
            ['historia_mex_2', 'Historia de México II', 3],
            ['ingles_2', 'Inglés II', 3],
            ['computacion_2', 'Informática II', 3],
            ['tutoria', 'Tutoría', 1],
        ],
        3 => [
            ['geometria_analitica', 'Geometría analítica', 5],
            ['biologia', 'Biología I', 4],
            ['fisica', 'Física I', 4],
            ['historia_univ', 'Historia universal', 3],
            ['ingles_3', 'Inglés III', 3],
            ['etica', 'Ética y valores', 2],
            ['tutoria', 'Tutoría', 1],
        ],
        4 => [
            ['calculo', 'Cálculo diferencial', 5],
            ['biologia_2', 'Biología II', 4],
            ['fisica_2', 'Física II', 4],
            ['filosofia', 'Filosofía', 3],
            ['ingles_4', 'Inglés IV', 3],
            ['metodologia', 'Metodología de la investigación', 2],
            ['tutoria', 'Tutoría', 1],
        ],
    ];

    foreach ($comun as $cuat => $mats) {
        $ord = 1;
        foreach ($mats as [$clave, $nombre, $horas]) {
            $ins->execute([$cuat, null, $clave, $nombre, $horas, $ord++]);
        }
    }

    $tracks = [
        'Q' => [
            5 => [
                ['calculo_int', 'Cálculo integral', 5],
                ['quimica_org', 'Química orgánica', 5],
                ['biologia_cel', 'Biología celular', 4],
                ['ingles_5', 'Inglés V', 3],
                ['probabilidad', 'Probabilidad y estadística', 3],
            ],
            6 => [
                ['quimica_anal', 'Química analítica', 5],
                ['anatomia', 'Anatomía y fisiología', 5],
                ['ecologia', 'Ecología', 4],
                ['ingles_6', 'Inglés VI', 3],
                ['proyecto', 'Proyecto terminal', 3],
            ],
        ],
        'E' => [
            5 => [
                ['contabilidad', 'Contabilidad', 5],
                ['economia', 'Economía', 5],
                ['admin', 'Administración', 4],
                ['ingles_5', 'Inglés V', 3],
                ['probabilidad', 'Probabilidad y estadística', 3],
            ],
            6 => [
                ['finanzas', 'Finanzas', 5],
                ['mercado', 'Mercadotecnia', 4],
                ['derecho', 'Derecho mercantil', 4],
                ['ingles_6', 'Inglés VI', 3],
                ['proyecto', 'Proyecto terminal', 3],
            ],
        ],
        'F' => [
            5 => [
                ['calculo_int', 'Cálculo integral', 5],
                ['fisica_3', 'Física III', 5],
                ['programacion', 'Programación', 4],
                ['ingles_5', 'Inglés V', 3],
                ['probabilidad', 'Probabilidad y estadística', 3],
            ],
            6 => [
                ['calculo_vec', 'Cálculo vectorial', 5],
                ['fisica_mod', 'Física moderna', 5],
                ['dibujo_tec', 'Dibujo técnico', 3],
                ['ingles_6', 'Inglés VI', 3],
                ['proyecto', 'Proyecto terminal', 3],
            ],
        ],
        'H' => [
            5 => [
                ['literatura', 'Literatura', 5],
                ['historia_arte', 'Historia del arte', 4],
                ['sociologia', 'Sociología', 4],
                ['ingles_5', 'Inglés V', 3],
                ['comunicacion', 'Comunicación', 3],
            ],
            6 => [
                ['filosofia_2', 'Filosofía contemporánea', 4],
                ['psicologia', 'Psicología', 4],
                ['ciencias_soc', 'Ciencias sociales', 4],
                ['ingles_6', 'Inglés VI', 3],
                ['proyecto', 'Proyecto terminal', 3],
            ],
        ],
    ];

    foreach ($tracks as $bach => $byCuat) {
        foreach ($byCuat as $cuat => $mats) {
            $ord = 1;
            foreach ($mats as [$clave, $nombre, $horas]) {
                $ins->execute([$cuat, $bach, $clave, $nombre, $horas, $ord++]);
            }
        }
    }

    if (function_exists('hay_meta_set')) {
        hay_meta_set($pdo, 'pe_malla_v1', '1');
    }
}

/**
 * @return list<array<string,mixed>>
 */
function pe_escolarizada_malla(PDO $pdo, int $cuatrimestre, ?string $bachillerato = null): array
{
    pe_escolarizada_ensure_schema($pdo);
    $cuatrimestre = max(1, min(6, $cuatrimestre));
    $bach = $bachillerato !== null ? strtoupper(trim($bachillerato)) : null;
    if ($bach === '') {
        $bach = null;
    }
    if ($cuatrimestre <= 4) {
        $bach = null;
    }
    if ($cuatrimestre >= 5 && ($bach === null || !isset(PE_BACHILLERATOS[$bach]))) {
        return [];
    }

    if ($bach === null) {
        $st = $pdo->prepare(
            'SELECT * FROM pe_malla_materia
             WHERE activo = 1 AND cuatrimestre = ? AND bachillerato IS NULL
             ORDER BY orden, materia_nombre'
        );
        $st->execute([$cuatrimestre]);
    } else {
        $st = $pdo->prepare(
            'SELECT * FROM pe_malla_materia
             WHERE activo = 1 AND cuatrimestre = ? AND bachillerato = ?
             ORDER BY orden, materia_nombre'
        );
        $st->execute([$cuatrimestre, $bach]);
    }

    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function pe_escolarizada_periodo_inscripcion(int $cuatrimestre, ?string $fecha = null): string
{
    $cuatrimestre = max(1, min(6, $cuatrimestre));
    $ts = $fecha ? strtotime($fecha) : time();
    $y = $ts ? date('Y', $ts) : date('Y');

    return 'PE-C' . $cuatrimestre . '-' . $y;
}

/**
 * @return array<string,mixed>|null
 */
function pe_escolarizada_cargar_grupo(PDO $pdo, int $idGrupo): ?array
{
    pe_escolarizada_ensure_schema($pdo);
    $queries = [
        'SELECT g.*, e.clave AS esp_clave, e.nombre AS esp_nombre, e.modalidad AS esp_modalidad,
                e.inscripcion_por_cuatrimestre, e.costo_cuatrimestre, e.costo_inscripcion
         FROM grupos g
         LEFT JOIN especialidades e ON e.id_especialidad = g.id_especialidad
         WHERE g.id_grupo = ? LIMIT 1',
        'SELECT g.*, e.clave AS esp_clave, e.nombre AS esp_nombre, e.modalidad AS esp_modalidad,
                e.inscripcion_por_cuatrimestre
         FROM grupos g
         LEFT JOIN especialidades e ON e.id_especialidad = g.id_especialidad
         WHERE g.id_grupo = ? LIMIT 1',
        'SELECT g.*, e.clave AS esp_clave, e.nombre AS esp_nombre
         FROM grupos g
         LEFT JOIN especialidades e ON e.id_especialidad = g.id_especialidad
         WHERE g.id_grupo = ? LIMIT 1',
        'SELECT g.* FROM grupos g WHERE g.id_grupo = ? LIMIT 1',
    ];
    foreach ($queries as $sql) {
        try {
            $st = $pdo->prepare($sql);
            $st->execute([$idGrupo]);
            $g = $st->fetch(PDO::FETCH_ASSOC);
            if ($g) {
                $g['esp_clave'] = $g['esp_clave'] ?? null;
                $g['esp_nombre'] = $g['esp_nombre'] ?? null;
                $g['inscripcion_por_cuatrimestre'] = $g['inscripcion_por_cuatrimestre'] ?? null;

                return $g;
            }

            return null;
        } catch (Throwable $e) {
            continue;
        }
    }

    return null;
}

function pe_escolarizada_puede_gestionar(): bool
{
    $rol = $_SESSION['rol'] ?? '';
    try {
        if (function_exists('rbac_rol_efectivo')) {
            $rol = rbac_rol_efectivo() ?: $rol;
        }
    } catch (Throwable $e) {
        // BD incompleta / CLI
    }
    if (in_array($rol, ['admin', 'director', 'supervisor', 'coordinador', 'gerente'], true)) {
        return true;
    }
    try {
        return function_exists('rbac_cap') && (
            rbac_cap('menu_grupos') || rbac_cap('calificaciones_editar_coordinacion')
        );
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Inicializa pe_cuatrimestre=1 en grupos PE sin valor útil y sincroniza materias del cuat.
 */
function pe_escolarizada_inicializar_grupo(PDO $pdo, int $idGrupo, int $cuatrimestre = 1): array
{
    $g = pe_escolarizada_cargar_grupo($pdo, $idGrupo);
    if (!$g || !pe_escolarizada_grupo_es_pe($g)) {
        return ['ok' => false, 'message' => 'El grupo no es de preparatoria escolarizada'];
    }
    $cuatrimestre = max(1, min(6, $cuatrimestre));
    $bach = $g['pe_bachillerato'] ?? null;
    if ($cuatrimestre <= 4) {
        $bach = null;
    }
    $pdo->prepare(
        'UPDATE grupos SET pe_cuatrimestre = ?, pe_bachillerato = ? WHERE id_grupo = ?'
    )->execute([$cuatrimestre, $bach, $idGrupo]);

    pe_escolarizada_aplicar_malla_a_grupo($pdo, $idGrupo, $cuatrimestre, $bach ? (string) $bach : null);
    pe_escolarizada_sync_alumnos_cuatrimestre($pdo, $idGrupo, $cuatrimestre, false);

    return ['ok' => true, 'message' => 'Grupo PE en cuatrimestre ' . $cuatrimestre, 'cuatrimestre' => $cuatrimestre];
}

/**
 * Deja en grupo_docente las materias de la malla (titular vacío salvo las que ya existían).
 */
function pe_escolarizada_aplicar_malla_a_grupo(
    PDO $pdo,
    int $idGrupo,
    int $cuatrimestre,
    ?string $bachillerato = null
): void {
    pe_escolarizada_ensure_schema($pdo);
    $malla = pe_escolarizada_malla($pdo, $cuatrimestre, $bachillerato);
    if ($malla === []) {
        return;
    }

    // Desactiva materias que ya no aplican; conserva docentes si la clave sigue.
    $claves = [];
    foreach ($malla as $m) {
        $claves[] = (string) $m['materia_clave'];
    }
    $stExist = $pdo->prepare(
        'SELECT id, materia_clave, id_profesor, es_titular FROM grupo_docente
         WHERE id_grupo = ? AND activo = 1'
    );
    $stExist->execute([$idGrupo]);
    $porClave = [];
    foreach ($stExist->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $porClave[(string) $row['materia_clave']] = $row;
    }

    $pdo->prepare('UPDATE grupo_docente SET activo = 0 WHERE id_grupo = ?')->execute([$idGrupo]);

    $ins = $pdo->prepare(
        'INSERT INTO grupo_docente (id_grupo, id_profesor, materia_clave, materia_nombre, es_titular, activo)
         VALUES (?,?,?,?,?,1)
         ON DUPLICATE KEY UPDATE
            materia_nombre = VALUES(materia_nombre),
            id_profesor = IF(VALUES(id_profesor) > 0, VALUES(id_profesor), id_profesor),
            activo = 1'
    );
    $idProfGrupo = (int) ($pdo->query(
        'SELECT id_profesor FROM grupos WHERE id_grupo = ' . (int) $idGrupo
    )->fetchColumn() ?: 0);
    $first = true;
    foreach ($malla as $m) {
        $clave = (string) $m['materia_clave'];
        $prev = $porClave[$clave] ?? null;
        $idProf = $prev ? (int) $prev['id_profesor'] : 0;
        if ($idProf <= 0) {
            $idProf = $idProfGrupo;
        }
        if ($idProf <= 0) {
            // Sin docente asignado aún: la malla vive en pe_malla_materia;
            // grupo_docente se completa al asignar profesores.
            continue;
        }
        try {
            $ins->execute([
                $idGrupo,
                $idProf,
                $clave,
                (string) $m['materia_nombre'],
                $first ? 1 : 0,
            ]);
            $first = false;
        } catch (Throwable $e) {
            // ignore fila
        }
    }
}

/**
 * Marca cuatrimestre en alumno_especialidades de los alumnos activos del grupo.
 */
function pe_escolarizada_sync_alumnos_cuatrimestre(
    PDO $pdo,
    int $idGrupo,
    int $cuatrimestre,
    bool $reiniciarInscripcion
): int {
    $g = pe_escolarizada_cargar_grupo($pdo, $idGrupo);
    if (!$g) {
        return 0;
    }
    $idEsp = (int) ($g['id_especialidad'] ?? 0);
    $periodo = pe_escolarizada_periodo_inscripcion($cuatrimestre);
    $st = $pdo->prepare(
        'SELECT ag.id_alumno FROM alumno_grupos ag WHERE ag.id_grupo = ? AND ag.activo = 1'
    );
    $st->execute([$idGrupo]);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    if ($ids === [] || $idEsp <= 0) {
        return 0;
    }

    $n = 0;
    $bach = !empty($g['pe_bachillerato']) ? strtoupper((string) $g['pe_bachillerato']) : null;
    try {
        $upd = $pdo->prepare(
            'UPDATE alumno_especialidades
             SET cuatrimestre_actual = ?,
                 pe_periodo_inscripcion = ?,
                 pe_bachillerato = COALESCE(?, pe_bachillerato),
                 inscripcion_cubierta = IF(?, 0, inscripcion_cubierta)
             WHERE id_alumno = ? AND id_especialidad = ? AND activo = 1'
        );
    } catch (Throwable $e) {
        // Sin tabla alumno_especialidades: el avance de grupo igual aplica.
        return count($ids);
    }
    foreach ($ids as $idAl) {
        try {
            $upd->execute([
                (string) $cuatrimestre,
                $periodo,
                $bach,
                $reiniciarInscripcion ? 1 : 0,
                $idAl,
                $idEsp,
            ]);
            if ($upd->rowCount() === 0) {
                try {
                    $pdo->prepare(
                        'INSERT INTO alumno_especialidades
                         (id_alumno, id_especialidad, forma_pago, fecha_inscripcion, activo,
                          cuatrimestre_actual, pe_periodo_inscripcion, pe_bachillerato, inscripcion_cubierta)
                         VALUES (?,?,\'mensual\',CURDATE(),1,?,?,?,?)'
                    )->execute([
                        $idAl,
                        $idEsp,
                        (string) $cuatrimestre,
                        $periodo,
                        $bach,
                        $reiniciarInscripcion ? 0 : 1,
                    ]);
                } catch (Throwable $e) {
                    // ignore
                }
            }
            $n++;
        } catch (Throwable $e) {
            // ignore alumno
        }
    }

    return $n > 0 ? $n : count($ids);
}

/**
 * Avanza el grupo al siguiente cuatrimestre (máx. 4 sin bachillerato; 5–6 requieren track).
 *
 * @return array{ok:bool,message:string,cuatrimestre?:int,alumnos?:int}
 */
function pe_escolarizada_avanzar_cuatrimestre(
    PDO $pdo,
    int $idGrupo,
    int $idUsuario,
    ?string $bachilleratoDestino = null
): array {
    if (!pe_escolarizada_puede_gestionar()) {
        return ['ok' => false, 'message' => 'Sin permiso'];
    }
    $g = pe_escolarizada_cargar_grupo($pdo, $idGrupo);
    if (!$g || !pe_escolarizada_grupo_es_pe($g)) {
        return ['ok' => false, 'message' => 'Grupo PE no encontrado'];
    }

    $actual = max(1, (int) ($g['pe_cuatrimestre'] ?? 1));
    if ($actual >= 6) {
        return ['ok' => false, 'message' => 'El grupo ya está en 6º cuatrimestre'];
    }
    $nuevo = $actual + 1;
    $bach = !empty($g['pe_bachillerato']) ? strtoupper((string) $g['pe_bachillerato']) : null;

    if ($nuevo >= 5) {
        $bachIn = $bachilleratoDestino !== null ? strtoupper(trim($bachilleratoDestino)) : $bach;
        if ($bachIn === null || $bachIn === '' || !isset(PE_BACHILLERATOS[$bachIn])) {
            return [
                'ok' => false,
                'message' => 'A partir de 5º debe indicar bachillerato (Q, E, F o H). Use la división por bachillerato si el grupo se parte.',
            ];
        }
        $bach = $bachIn;
    } else {
        $bach = null;
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            'UPDATE grupos SET pe_cuatrimestre = ?, pe_bachillerato = ? WHERE id_grupo = ?'
        )->execute([$nuevo, $bach, $idGrupo]);

        pe_escolarizada_aplicar_malla_a_grupo($pdo, $idGrupo, $nuevo, $bach);
        $alumnos = pe_escolarizada_sync_alumnos_cuatrimestre($pdo, $idGrupo, $nuevo, true);

        $pdo->prepare(
            'INSERT INTO pe_avance_log
             (id_grupo, id_plantel, cuatrimestre_anterior, cuatrimestre_nuevo, bachillerato, alumnos_afectados, notas, id_usuario)
             VALUES (?,?,?,?,?,?,?,?)'
        )->execute([
            $idGrupo,
            (int) ($g['id_plantel'] ?? 0) ?: null,
            $actual,
            $nuevo,
            $bach,
            $alumnos,
            'Avance de cuatrimestre; inscripción reiniciada para cobro',
            $idUsuario > 0 ? $idUsuario : null,
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        return ['ok' => false, 'message' => $e->getMessage()];
    }

    return [
        'ok' => true,
        'message' => 'Avanzó a ' . $nuevo . 'º cuatrimestre'
            . ($bach ? (' (' . PE_BACHILLERATOS[$bach] . ')') : '')
            . '. Se reinició la inscripción de ' . $alumnos . ' alumno(s) para cobro.',
        'cuatrimestre' => $nuevo,
        'bachillerato' => $bach,
        'alumnos' => $alumnos,
        'periodo_inscripcion' => pe_escolarizada_periodo_inscripcion($nuevo),
    ];
}

/**
 * Crea (o reutiliza) grupo hijo con sufijo -Q/-E/-F/-H y mueve alumnos.
 *
 * @param list<int> $idAlumnos
 * @return array{ok:bool,message:string,id_grupo?:int,clave?:string}
 */
function pe_escolarizada_dividir_bachillerato(
    PDO $pdo,
    int $idGrupoOrigen,
    string $bachillerato,
    array $idAlumnos,
    int $idUsuario,
    int $cuatrimestre = 5
): array {
    if (!pe_escolarizada_puede_gestionar()) {
        return ['ok' => false, 'message' => 'Sin permiso'];
    }
    $bach = strtoupper(trim($bachillerato));
    if (!isset(PE_BACHILLERATOS[$bach])) {
        return ['ok' => false, 'message' => 'Bachillerato inválido'];
    }
    $cuatrimestre = max(5, min(6, $cuatrimestre));
    $origen = pe_escolarizada_cargar_grupo($pdo, $idGrupoOrigen);
    if (!$origen || !pe_escolarizada_grupo_es_pe($origen)) {
        return ['ok' => false, 'message' => 'Grupo origen no es PE'];
    }
    $idAlumnos = array_values(array_unique(array_filter(array_map('intval', $idAlumnos))));
    if ($idAlumnos === []) {
        return ['ok' => false, 'message' => 'Seleccione al menos un alumno'];
    }

    $claveBase = preg_replace('/-[QEFH]$/i', '', (string) ($origen['clave'] ?? ('PE' . $idGrupoOrigen)));
    $claveNueva = $claveBase . '-' . $bach;
    $idPlantel = (int) ($origen['id_plantel'] ?? 0);

    $stEx = $pdo->prepare(
        'SELECT id_grupo FROM grupos WHERE id_plantel = ? AND clave = ? LIMIT 1'
    );
    $stEx->execute([$idPlantel, $claveNueva]);
    $idNuevo = (int) ($stEx->fetchColumn() ?: 0);

    $pdo->beginTransaction();
    try {
        if ($idNuevo <= 0) {
            // Insert mínimo + columnas PE (ensure_schema ya las creó).
            $pdo->prepare(
                'INSERT INTO grupos (id_plantel, clave, fecha_inicio, id_especialidad, id_profesor, codigo_horario)
                 VALUES (?,?,?,?,?,?)'
            )->execute([
                $idPlantel,
                $claveNueva,
                $origen['fecha_inicio'] ?? date('Y-m-d'),
                (int) ($origen['id_especialidad'] ?? 0) ?: null,
                (int) ($origen['id_profesor'] ?? 0) ?: null,
                $origen['codigo_horario'] ?? 'S',
            ]);
            $idNuevo = (int) $pdo->lastInsertId();
            try {
                $pdo->prepare(
                    'UPDATE grupos SET codigo_area = \'PE\', pe_cuatrimestre = ?, pe_bachillerato = ?, id_grupo_pe_origen = ?
                     WHERE id_grupo = ?'
                )->execute([$cuatrimestre, $bach, $idGrupoOrigen, $idNuevo]);
            } catch (Throwable $e) {
                $pdo->prepare(
                    'UPDATE grupos SET pe_cuatrimestre = ?, pe_bachillerato = ?, id_grupo_pe_origen = ? WHERE id_grupo = ?'
                )->execute([$cuatrimestre, $bach, $idGrupoOrigen, $idNuevo]);
            }
        } else {
            $pdo->prepare(
                'UPDATE grupos SET pe_cuatrimestre = ?, pe_bachillerato = ?, id_grupo_pe_origen = COALESCE(id_grupo_pe_origen, ?)
                 WHERE id_grupo = ?'
            )->execute([$cuatrimestre, $bach, $idGrupoOrigen, $idNuevo]);
        }

        pe_escolarizada_aplicar_malla_a_grupo($pdo, $idNuevo, $cuatrimestre, $bach);

        $in = implode(',', array_fill(0, count($idAlumnos), '?'));
        // Desactivar en origen
        $pdo->prepare(
            "UPDATE alumno_grupos SET activo = 0 WHERE id_grupo = ? AND id_alumno IN ($in)"
        )->execute(array_merge([$idGrupoOrigen], $idAlumnos));

        $insAgSqls = [
            'INSERT INTO alumno_grupos (id_alumno, id_grupo, activo, fecha_inicio, creado_en)
             VALUES (?,?,1,CURDATE(),NOW())
             ON DUPLICATE KEY UPDATE activo = 1, fecha_inicio = VALUES(fecha_inicio)',
            'INSERT INTO alumno_grupos (id_alumno, id_grupo, activo, fecha_inicio)
             VALUES (?,?,1,CURDATE())
             ON DUPLICATE KEY UPDATE activo = 1',
            'INSERT INTO alumno_grupos (id_alumno, id_grupo, activo)
             VALUES (?,?,1)
             ON DUPLICATE KEY UPDATE activo = 1',
        ];
        foreach ($idAlumnos as $idAl) {
            $moved = false;
            foreach ($insAgSqls as $sqlAg) {
                try {
                    $pdo->prepare($sqlAg)->execute([$idAl, $idNuevo]);
                    $moved = true;
                    break;
                } catch (Throwable $e) {
                    continue;
                }
            }
            if (!$moved) {
                throw new RuntimeException('No se pudo mover alumno #' . $idAl . ' al grupo PE hijo');
            }
            try {
                $pdo->prepare(
                    'UPDATE alumnos SET id_grupo = ? WHERE id_alumno = ?'
                )->execute([$idNuevo, $idAl]);
            } catch (Throwable $e) {
                // alumnos sin columna id_grupo
            }
        }

        pe_escolarizada_sync_alumnos_cuatrimestre($pdo, $idNuevo, $cuatrimestre, true);

        // Marcar bachillerato en especialidad (si la tabla existe).
        $idEsp = (int) ($origen['id_especialidad'] ?? 0);
        if ($idEsp > 0) {
            try {
                $upd = $pdo->prepare(
                    "UPDATE alumno_especialidades SET pe_bachillerato = ?, cuatrimestre_actual = ?
                     WHERE id_especialidad = ? AND activo = 1 AND id_alumno IN ($in)"
                );
                $upd->execute(array_merge([$bach, (string) $cuatrimestre, $idEsp], $idAlumnos));
            } catch (Throwable $e) {
                // BD sin alumno_especialidades
            }
        }

        $pdo->prepare(
            'INSERT INTO pe_avance_log
             (id_grupo, id_plantel, cuatrimestre_anterior, cuatrimestre_nuevo, bachillerato, alumnos_afectados, notas, id_usuario)
             VALUES (?,?,?,?,?,?,?,?)'
        )->execute([
            $idNuevo,
            $idPlantel ?: null,
            (int) ($origen['pe_cuatrimestre'] ?? 4),
            $cuatrimestre,
            $bach,
            count($idAlumnos),
            'División bachillerato desde grupo #' . $idGrupoOrigen . ' (' . ($origen['clave'] ?? '') . ')',
            $idUsuario > 0 ? $idUsuario : null,
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        return ['ok' => false, 'message' => $e->getMessage()];
    }

    return [
        'ok' => true,
        'message' => 'Grupo ' . $claveNueva . ' listo con ' . count($idAlumnos) . ' alumno(s) en '
            . PE_BACHILLERATOS[$bach] . ' (cuat. ' . $cuatrimestre . ').',
        'id_grupo' => $idNuevo,
        'clave' => $claveNueva,
        'bachillerato' => $bach,
        'alumnos' => count($idAlumnos),
    ];
}

/**
 * @return array{ok:bool,message?:string,grupo?:array,malla?:list,alumnos?:list,bachilleratos?:list,historial?:list}
 */
function pe_escolarizada_contexto_grupo(PDO $pdo, int $idGrupo): array
{
    $g = pe_escolarizada_cargar_grupo($pdo, $idGrupo);
    if (!$g) {
        return ['ok' => false, 'message' => 'Grupo no encontrado'];
    }
    if (!pe_escolarizada_grupo_es_pe($g)) {
        return ['ok' => false, 'message' => 'Este grupo no es PE'];
    }
    pe_escolarizada_ensure_schema($pdo);
    $cuat = max(1, (int) ($g['pe_cuatrimestre'] ?? 1));
    $bach = !empty($g['pe_bachillerato']) ? strtoupper((string) $g['pe_bachillerato']) : null;
    $malla = pe_escolarizada_malla($pdo, $cuat, $bach);

    $alumnos = [];
    try {
        $st = $pdo->prepare(
            "SELECT a.id_alumno, a.numero_control,
                    TRIM(CONCAT(COALESCE(a.nombres, a.nombre, ''), ' ', COALESCE(a.apellido_paterno, a.apellido, ''))) AS nombre_completo,
                    ae.cuatrimestre_actual, ae.inscripcion_cubierta, ae.pe_bachillerato, ae.pe_periodo_inscripcion
             FROM alumno_grupos ag
             INNER JOIN alumnos a ON a.id_alumno = ag.id_alumno
             LEFT JOIN alumno_especialidades ae
               ON ae.id_alumno = a.id_alumno AND ae.id_especialidad = ? AND ae.activo = 1
             WHERE ag.id_grupo = ? AND ag.activo = 1
             ORDER BY nombre_completo"
        );
        $st->execute([(int) ($g['id_especialidad'] ?? 0), $idGrupo]);
        $alumnos = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        try {
            $st = $pdo->prepare(
                "SELECT a.id_alumno, a.numero_control,
                        TRIM(CONCAT(COALESCE(a.nombres, a.nombre, ''), ' ', COALESCE(a.apellido_paterno, a.apellido, ''))) AS nombre_completo,
                        NULL AS cuatrimestre_actual, NULL AS inscripcion_cubierta,
                        NULL AS pe_bachillerato, NULL AS pe_periodo_inscripcion
                 FROM alumno_grupos ag
                 INNER JOIN alumnos a ON a.id_alumno = ag.id_alumno
                 WHERE ag.id_grupo = ? AND ag.activo = 1
                 ORDER BY nombre_completo"
            );
            $st->execute([$idGrupo]);
            $alumnos = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e2) {
            $alumnos = [];
        }
    }

    $hist = $pdo->prepare(
        'SELECT * FROM pe_avance_log WHERE id_grupo = ? OR id_grupo IN (
            SELECT id_grupo FROM grupos WHERE id_grupo_pe_origen = ?
         ) ORDER BY creado_en DESC LIMIT 20'
    );
    $hist->execute([$idGrupo, $idGrupo]);

    $hijos = $pdo->prepare(
        'SELECT id_grupo, clave, pe_cuatrimestre, pe_bachillerato FROM grupos
         WHERE id_grupo_pe_origen = ? ORDER BY pe_bachillerato, clave'
    );
    $hijos->execute([$idGrupo]);

    return [
        'ok' => true,
        'grupo' => [
            'id_grupo' => (int) $g['id_grupo'],
            'clave' => $g['clave'],
            'pe_cuatrimestre' => $cuat,
            'pe_bachillerato' => $bach,
            'id_grupo_pe_origen' => (int) ($g['id_grupo_pe_origen'] ?? 0) ?: null,
            'esp_nombre' => $g['esp_nombre'] ?? '',
            'costo_cuatrimestre' => $g['costo_cuatrimestre'] ?? null,
            'periodo_inscripcion' => pe_escolarizada_periodo_inscripcion($cuat),
        ],
        'malla' => array_map(static fn ($m) => [
            'materia_clave' => $m['materia_clave'],
            'materia_nombre' => $m['materia_nombre'],
            'horas_semana' => (float) $m['horas_semana'],
            'orden' => (int) $m['orden'],
        ], $malla),
        'alumnos' => $alumnos,
        'bachilleratos' => pe_escolarizada_bachilleratos(),
        'historial' => $hist->fetchAll(PDO::FETCH_ASSOC),
        'grupos_bachillerato' => $hijos->fetchAll(PDO::FETCH_ASSOC),
    ];
}

/**
 * Guarda calificación por materia PE.
 */
function pe_escolarizada_guardar_calificacion(
    PDO $pdo,
    int $idAlumno,
    int $idGrupo,
    int $cuatrimestre,
    string $materiaClave,
    float $calificacion,
    int $idUsuario,
    ?string $obs = null
): array {
    pe_escolarizada_ensure_schema($pdo);
    if ($calificacion < 0 || $calificacion > 10) {
        return ['ok' => false, 'message' => 'Calificación fuera de rango 0–10'];
    }
    $min = defined('ACADEMICO_NOTA_MINIMA') ? ACADEMICO_NOTA_MINIMA : 6.0;
    $aprobado = $calificacion >= $min ? 1 : 0;
    $pdo->prepare(
        'INSERT INTO pe_calificacion_materia
         (id_alumno, id_grupo, cuatrimestre, materia_clave, calificacion, aprobado, observaciones, capturado_por)
         VALUES (?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE
            calificacion = VALUES(calificacion),
            aprobado = VALUES(aprobado),
            observaciones = VALUES(observaciones),
            capturado_por = VALUES(capturado_por),
            actualizado_en = NOW()'
    )->execute([
        $idAlumno,
        $idGrupo,
        $cuatrimestre,
        $materiaClave,
        round($calificacion, 2),
        $aprobado,
        $obs,
        $idUsuario > 0 ? $idUsuario : null,
    ]);

    return ['ok' => true, 'message' => 'Calificación guardada', 'aprobado' => (bool) $aprobado];
}

/**
 * Historial PE del alumno (todos los grupos/cuatrimestres).
 *
 * @return list<array<string,mixed>>
 */
function pe_escolarizada_historial_alumno(PDO $pdo, int $idAlumno): array
{
    pe_escolarizada_ensure_schema($pdo);
    $st = $pdo->prepare(
        'SELECT c.*, g.clave AS grupo_clave, g.pe_bachillerato
         FROM pe_calificacion_materia c
         INNER JOIN grupos g ON g.id_grupo = c.id_grupo
         WHERE c.id_alumno = ?
         ORDER BY c.cuatrimestre, g.clave, c.materia_clave'
    );
    $st->execute([$idAlumno]);

    return $st->fetchAll(PDO::FETCH_ASSOC);
}

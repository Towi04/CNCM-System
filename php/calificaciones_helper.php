<?php

/**
 * Captura de calificaciones por parcial (piloto inglés).
 */

/** @return array<string, string> */
function calificaciones_criterios_etiquetas(): array
{
    return [
        'listening' => 'Listening',
        'reading' => 'Reading',
        'writing' => 'Writing',
        'speaking' => 'Speaking',
        'grammar' => 'Grammar',
        'vocabulary' => 'Vocabulary',
    ];
}

function calificaciones_puede_capturar_grupo(PDO $pdo, int $idGrupo): bool
{
    if ($idGrupo <= 0) {
        return false;
    }
    $idPlantel = plantel_scope_id($pdo);
    if (!plantel_grupo_pertenece($pdo, $idGrupo, $idPlantel)) {
        return false;
    }
    $rol = rbac_rol_efectivo();
    if (in_array($rol, ['supervisor', 'gerente', 'admin', 'director'], true)) {
        return true;
    }
    if (function_exists('rbac_cap') && rbac_cap('calificaciones_editar_coordinacion')) {
        return true;
    }
    if ($rol !== 'profesor') {
        return false;
    }

    return grupo_docente_profesor_imparte($pdo, $idGrupo, (int) ($_SESSION['user_id'] ?? 0));
}

/** @return array<string, mixed>|null */
function calificaciones_cargar_grupo(PDO $pdo, int $idGrupo): ?array
{
    $st = $pdo->prepare(
        'SELECT g.*, e.nombre AS esp_nombre, e.clave AS esp_clave,
                u.nombre AS prof_nombre, u.apellido AS prof_apellido
         FROM grupos g
         LEFT JOIN especialidades e ON e.id_especialidad = g.id_especialidad
         LEFT JOIN usuarios u ON u.id_usuario = g.id_profesor
         WHERE g.id_grupo = ? AND g.id_plantel = ?'
    );
    $st->execute([$idGrupo, plantel_scope_id($pdo)]);

    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function calificaciones_fase_sugerida(PDO $pdo, array $grupo): int
{
    if (!empty($grupo['id_fase_actual'])) {
        return (int) $grupo['id_fase_actual'];
    }
    $idEsp = (int) ($grupo['id_especialidad'] ?? 0);
    if ($idEsp <= 0) {
        return 0;
    }
    $fases = fase_listar($pdo, $idEsp);
    if ($fases === []) {
        return 0;
    }
    $pos = academico_posicion_grupo($pdo, $grupo);
    $idx = min(count($fases) - 1, max(0, (int) $pos['indice_parcial']));

    return (int) $fases[$idx]['id_fase'];
}

function calificaciones_obtener_rubrica(PDO $pdo, int $idGrupo, int $idFase): array
{
    try {
        $st = $pdo->prepare(
            'SELECT criterios_json FROM grupo_rubrica_parcial WHERE id_grupo = ? AND id_fase = ?'
        );
        $st->execute([$idGrupo, $idFase]);
        $json = $st->fetchColumn();
        if ($json) {
            $decoded = json_decode((string) $json, true);
            if (is_array($decoded) && $decoded !== []) {
                return $decoded;
            }
        }
    } catch (PDOException $e) {
        // tabla nueva
    }

    return academico_rubrica_default();
}

function calificaciones_rubrica_guardada(PDO $pdo, int $idGrupo, int $idFase): bool
{
    try {
        $st = $pdo->prepare(
            'SELECT 1 FROM grupo_rubrica_parcial WHERE id_grupo = ? AND id_fase = ? LIMIT 1'
        );
        $st->execute([$idGrupo, $idFase]);

        return (bool) $st->fetchColumn();
    } catch (PDOException $e) {
        return false;
    }
}

/** @param list<array{codigo: string, peso_pct: float, obligatorio?: bool}> $criterios */
function calificaciones_guardar_rubrica(PDO $pdo, int $idGrupo, int $idFase, array $criterios, int $idUsuario): array
{
    $suma = 0.0;
    foreach ($criterios as $c) {
        $suma += (float) ($c['peso_pct'] ?? 0);
    }
    if (abs($suma - 100) > 0.05 && $suma > 0) {
        return ['ok' => false, 'message' => 'Los pesos deben sumar 100% (actual: ' . round($suma, 1) . '%)'];
    }

    $json = json_encode($criterios, JSON_UNESCAPED_UNICODE);
    $pdo->prepare(
        'INSERT INTO grupo_rubrica_parcial (id_grupo, id_fase, criterios_json, actualizado_por)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE criterios_json = VALUES(criterios_json), actualizado_por = VALUES(actualizado_por)'
    )->execute([$idGrupo, $idFase, $json, $idUsuario]);

    return ['ok' => true, 'message' => 'Rúbrica guardada'];
}

/** @return list<array<string, mixed>> */
function calificaciones_listar_alumnos(PDO $pdo, int $idGrupo, int $idFase): array
{
    $st = $pdo->prepare(
        "SELECT a.id_alumno, a.numero_control,
                TRIM(CONCAT(COALESCE(a.nombres, a.nombre, ''), ' ', COALESCE(a.apellido_paterno, a.apellido, ''))) AS nombre_completo,
                c.id_calificacion, c.notas_json, c.promedio, c.aprobado, c.observaciones,
                ag.en_riesgo_academico
         FROM alumno_grupos ag
         INNER JOIN alumnos a ON a.id_alumno = ag.id_alumno
         LEFT JOIN alumno_calificacion_parcial c ON c.id_alumno = a.id_alumno AND c.id_fase = ?
         WHERE ag.id_grupo = ? AND ag.activo = 1
         ORDER BY nombre_completo"
    );
    $st->execute([$idFase, $idGrupo]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $notas = [];
        if (!empty($r['notas_json'])) {
            $decoded = json_decode((string) $r['notas_json'], true);
            if (is_array($decoded)) {
                $notas = $decoded;
            }
        }
        $r['notas'] = $notas;
        unset($r['notas_json']);
        $out[] = $r;
    }

    return $out;
}

/** @return list<array<string, mixed>> */
function calificaciones_alumno_por_fase(PDO $pdo, int $idAlumno, int $idPlantel): array
{
    $st = $pdo->prepare(
        'SELECT c.id_fase, c.promedio, c.aprobado, c.observaciones, c.actualizado_en,
                f.clave_fase, f.nombre_fase, f.orden,
                e.nombre AS especialidad_nombre, g.clave AS grupo_clave
         FROM alumno_calificacion_parcial c
         INNER JOIN especialidad_fases f ON f.id_fase = c.id_fase
         INNER JOIN especialidades e ON e.id_especialidad = f.id_especialidad
         LEFT JOIN grupos g ON g.id_grupo = c.id_grupo
         INNER JOIN alumnos a ON a.id_alumno = c.id_alumno
         WHERE c.id_alumno = ? AND a.id_plantel = ?
         ORDER BY e.nombre, f.orden'
    );
    $st->execute([$idAlumno, $idPlantel]);

    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * @param array<string, float|int|string|null> $notas
 * @param list<array{codigo: string, peso_pct: float}> $criterios
 */
function calificaciones_guardar_alumno(
    PDO $pdo,
    int $idAlumno,
    int $idFase,
    int $idGrupo,
    array $notas,
    array $criterios,
    int $idUsuario,
    ?string $observaciones = null
): array {
    if (!calificaciones_rubrica_guardada($pdo, $idGrupo, $idFase)) {
        return [
            'ok' => false,
            'message' => 'Defina y guarde la ponderación del parcial antes de capturar calificaciones.',
        ];
    }

    foreach ($notas as $k => $v) {
        if ($v === '' || $v === null) {
            unset($notas[$k]);
            continue;
        }
        $n = (float) $v;
        if ($n < 1 || $n > 10) {
            return ['ok' => false, 'message' => 'Las notas deben estar entre 1 y 10'];
        }
        $notas[$k] = $n;
    }

    $calc = academico_calcular_promedio($notas, $criterios);
    $promedio = $calc['promedio'];
    $aprobado = $calc['aprobado'] ? 1 : 0;
    $json = json_encode($notas, JSON_UNESCAPED_UNICODE);

    $pdo->prepare(
        'INSERT INTO alumno_calificacion_parcial
         (id_alumno, id_fase, id_grupo, notas_json, promedio, aprobado, capturado_por, editado_por, observaciones)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
           id_grupo = VALUES(id_grupo),
           notas_json = VALUES(notas_json),
           promedio = VALUES(promedio),
           aprobado = VALUES(aprobado),
           editado_por = VALUES(editado_por),
           observaciones = VALUES(observaciones),
           actualizado_en = NOW()'
    )->execute([
        $idAlumno,
        $idFase,
        $idGrupo,
        $json,
        $promedio,
        $aprobado,
        $idUsuario,
        $idUsuario,
        $observaciones !== '' ? $observaciones : null,
    ]);

    if ($promedio !== null) {
        $pdo->prepare(
            'INSERT INTO alumno_calificaciones_fase (id_alumno, id_fase, calificacion, observaciones)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE calificacion = VALUES(calificacion), observaciones = COALESCE(VALUES(observaciones), observaciones)'
        )->execute([$idAlumno, $idFase, $promedio, $observaciones]);
    }

    if ($aprobado && $idGrupo > 0) {
        $pdo->prepare(
            'UPDATE alumno_grupos SET en_riesgo_academico = 0 WHERE id_alumno = ? AND id_grupo = ?'
        )->execute([$idAlumno, $idGrupo]);
    }

    return [
        'ok' => true,
        'message' => 'Calificación guardada',
        'promedio' => $promedio,
        'aprobado' => (bool) $calc['aprobado'],
    ];
}

/**
 * Contexto para confirmar la fase actual del grupo tras migración
 * (fase guardada vs estimado por calendario) y fases ya presentadas.
 *
 * @return array<string, mixed>
 */
function calificaciones_contexto_fase_grupo(PDO $pdo, array $grupo): array
{
    $idEsp = (int) ($grupo['id_especialidad'] ?? 0);
    $fases = $idEsp > 0 ? fase_listar($pdo, $idEsp) : [];
    $pos = academico_posicion_grupo($pdo, $grupo);
    $idxCal = min(max(0, count($fases) - 1), max(0, (int) $pos['indice_parcial']));
    $faseCal = $fases[$idxCal] ?? null;
    $idFaseActual = (int) ($grupo['id_fase_actual'] ?? 0);
    $faseActual = null;
    $ordenActual = null;
    foreach ($fases as $f) {
        if ((int) $f['id_fase'] === $idFaseActual) {
            $faseActual = $f;
            $ordenActual = isset($f['orden']) ? (int) $f['orden'] : null;
            break;
        }
    }
    $presentadas = [];
    foreach ($fases as $i => $f) {
        $orden = isset($f['orden']) ? (int) $f['orden'] : ($i + 1);
        $esActual = (int) $f['id_fase'] === $idFaseActual;
        $yaPasada = $ordenActual !== null ? $orden <= $ordenActual : $i <= $idxCal;
        if ($yaPasada || $esActual) {
            $presentadas[] = [
                'id_fase' => (int) $f['id_fase'],
                'clave_fase' => (string) ($f['clave_fase'] ?? ''),
                'nombre_fase' => (string) ($f['nombre_fase'] ?? ''),
                'orden' => $orden,
                'es_actual' => $esActual,
            ];
        }
    }

    return [
        'id_fase_actual' => $idFaseActual,
        'fase_actual' => $faseActual ? [
            'id_fase' => (int) $faseActual['id_fase'],
            'clave_fase' => (string) ($faseActual['clave_fase'] ?? ''),
            'nombre_fase' => (string) ($faseActual['nombre_fase'] ?? ''),
            'orden' => $ordenActual,
        ] : null,
        'fase_calendario' => $faseCal ? [
            'id_fase' => (int) $faseCal['id_fase'],
            'clave_fase' => (string) ($faseCal['clave_fase'] ?? ''),
            'nombre_fase' => (string) ($faseCal['nombre_fase'] ?? ''),
            'orden' => isset($faseCal['orden']) ? (int) $faseCal['orden'] : ($idxCal + 1),
        ] : null,
        'coincide_calendario' => $faseCal
            ? ((int) $faseCal['id_fase'] === $idFaseActual)
            : ($idFaseActual <= 0),
        'posicion' => $pos,
        'fases_presentadas' => $presentadas,
        'fases' => array_map(static fn ($f) => [
            'id_fase' => (int) $f['id_fase'],
            'clave_fase' => (string) ($f['clave_fase'] ?? ''),
            'nombre_fase' => (string) ($f['nombre_fase'] ?? ''),
            'orden' => isset($f['orden']) ? (int) $f['orden'] : 0,
        ], $fases),
    ];
}

function calificaciones_actualizar_fase_actual(PDO $pdo, int $idGrupo, int $idFase, int $idUsuario): array
{
    if (!calificaciones_puede_capturar_grupo($pdo, $idGrupo)) {
        return ['ok' => false, 'message' => 'Sin permiso'];
    }
    $grupo = calificaciones_cargar_grupo($pdo, $idGrupo);
    if (!$grupo) {
        return ['ok' => false, 'message' => 'Grupo no encontrado'];
    }
    $idEsp = (int) ($grupo['id_especialidad'] ?? 0);
    $okFase = false;
    foreach (fase_listar($pdo, $idEsp) as $f) {
        if ((int) $f['id_fase'] === $idFase) {
            $okFase = true;
            break;
        }
    }
    if (!$okFase) {
        return ['ok' => false, 'message' => 'La fase no pertenece a la especialidad del grupo'];
    }
    $pdo->prepare('UPDATE grupos SET id_fase_actual = ? WHERE id_grupo = ? AND id_plantel = ?')
        ->execute([$idFase, $idGrupo, plantel_scope_id($pdo)]);

    return [
        'ok' => true,
        'message' => 'Fase actual del grupo actualizada',
        'id_fase_actual' => $idFase,
        'por' => $idUsuario,
    ];
}

/**
 * Guarda solo el promedio final de una fase (carga histórica / migración),
 * sin exigir rúbrica por criterios.
 */
function calificaciones_guardar_promedio_simple(
    PDO $pdo,
    int $idAlumno,
    int $idFase,
    int $idGrupo,
    float $promedio,
    int $idUsuario,
    ?string $observaciones = null
): array {
    if ($promedio < 0 || $promedio > 10) {
        return ['ok' => false, 'message' => 'La calificación debe estar entre 0 y 10'];
    }
    $promedio = round($promedio, 2);
    $aprobado = $promedio >= ACADEMICO_NOTA_MINIMA ? 1 : 0;
    $obs = trim((string) $observaciones);
    if ($obs === '') {
        $obs = 'Carga CSV promedio final';
    }
    $notas = json_encode(['csv_promedio' => $promedio], JSON_UNESCAPED_UNICODE);

    $pdo->prepare(
        'INSERT INTO alumno_calificacion_parcial
         (id_alumno, id_fase, id_grupo, notas_json, promedio, aprobado, capturado_por, editado_por, observaciones)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            id_grupo = VALUES(id_grupo),
            notas_json = VALUES(notas_json),
            promedio = VALUES(promedio),
            aprobado = VALUES(aprobado),
            editado_por = VALUES(editado_por),
            observaciones = VALUES(observaciones),
            actualizado_en = NOW()'
    )->execute([
        $idAlumno,
        $idFase,
        $idGrupo,
        $notas,
        $promedio,
        $aprobado,
        $idUsuario > 0 ? $idUsuario : null,
        $idUsuario > 0 ? $idUsuario : null,
        $obs,
    ]);

    $pdo->prepare(
        'INSERT INTO alumno_calificaciones_fase (id_alumno, id_fase, calificacion, observaciones)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE calificacion = VALUES(calificacion), observaciones = VALUES(observaciones)'
    )->execute([$idAlumno, $idFase, $promedio, $obs]);

    if ($aprobado === 1) {
        $pdo->prepare(
            'UPDATE alumno_grupos SET en_riesgo_academico = 0 WHERE id_alumno = ? AND id_grupo = ?'
        )->execute([$idAlumno, $idGrupo]);
    }

    return ['ok' => true, 'message' => 'Calificación guardada', 'promedio' => $promedio, 'aprobado' => (bool) $aprobado];
}

/**
 * Importa CSV con columnas: numero_control, calificacion [, observaciones]
 *
 * @return array{ok:bool,message:string,guardadas?:int,errores?:list<string>}
 */
function calificaciones_importar_csv_promedios(
    PDO $pdo,
    int $idGrupo,
    int $idFase,
    string $csvText,
    int $idUsuario
): array {
    if (!calificaciones_puede_capturar_grupo($pdo, $idGrupo)) {
        return ['ok' => false, 'message' => 'Sin permiso'];
    }
    if ($idFase <= 0) {
        return ['ok' => false, 'message' => 'Seleccione la fase/parcial'];
    }
    $alumnos = calificaciones_listar_alumnos($pdo, $idGrupo, $idFase);
    if ($alumnos === []) {
        return ['ok' => false, 'message' => 'El grupo no tiene alumnos activos'];
    }
    $porControl = [];
    foreach ($alumnos as $a) {
        $nc = strtoupper(trim((string) ($a['numero_control'] ?? '')));
        if ($nc !== '') {
            $porControl[$nc] = (int) $a['id_alumno'];
        }
    }

    $csvText = preg_replace('/^\xEF\xBB\xBF/', '', $csvText) ?? $csvText;
    $lines = preg_split('/\r\n|\r|\n/', trim($csvText)) ?: [];
    if ($lines === [] || trim($lines[0]) === '') {
        return ['ok' => false, 'message' => 'El CSV está vacío'];
    }

    $guardadas = 0;
    $errores = [];
    $start = 0;
    $first = strtolower(str_replace(';', ',', (string) $lines[0]));
    if (str_contains($first, 'numero_control') || str_contains($first, 'control')) {
        $start = 1;
    }

    $pdo->beginTransaction();
    try {
        for ($i = $start; $i < count($lines); $i++) {
            $raw = trim((string) $lines[$i]);
            if ($raw === '') {
                continue;
            }
            $delim = str_contains($raw, ';') && !str_contains($raw, ',') ? ';' : ',';
            $cols = str_getcsv($raw, $delim);
            $control = strtoupper(trim((string) ($cols[0] ?? '')));
            $notaRaw = trim((string) ($cols[1] ?? ''));
            $obs = trim((string) ($cols[2] ?? ''));
            if ($control === '') {
                $errores[] = 'Línea ' . ($i + 1) . ': falta número de control';
                continue;
            }
            if ($notaRaw === '' || !is_numeric(str_replace(',', '.', $notaRaw))) {
                $errores[] = 'Línea ' . ($i + 1) . ' (' . $control . '): calificación inválida';
                continue;
            }
            $idAlumno = $porControl[$control] ?? 0;
            if ($idAlumno <= 0) {
                $errores[] = 'Línea ' . ($i + 1) . ': control ' . $control . ' no está en este grupo';
                continue;
            }
            $res = calificaciones_guardar_promedio_simple(
                $pdo,
                $idAlumno,
                $idFase,
                $idGrupo,
                (float) str_replace(',', '.', $notaRaw),
                $idUsuario,
                $obs !== '' ? $obs : null
            );
            if ($res['ok']) {
                $guardadas++;
            } else {
                $errores[] = 'Línea ' . ($i + 1) . ' (' . $control . '): ' . ($res['message'] ?? 'error');
            }
        }
        if ($guardadas === 0) {
            throw new RuntimeException('No se guardó ninguna calificación');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        return [
            'ok' => false,
            'message' => $e->getMessage(),
            'guardadas' => 0,
            'errores' => $errores,
        ];
    }

    return [
        'ok' => true,
        'message' => 'Calificaciones CSV guardadas: ' . $guardadas
            . ($errores !== [] ? ' (' . count($errores) . ' con error)' : ''),
        'guardadas' => $guardadas,
        'errores' => $errores,
    ];
}

/** Texto CSV plantilla: encabezado + alumnos del grupo con calificación vacía. */
function calificaciones_plantilla_csv(PDO $pdo, int $idGrupo, int $idFase): string
{
    $alumnos = calificaciones_listar_alumnos($pdo, $idGrupo, $idFase);
    $out = "numero_control,calificacion,observaciones\n";
    foreach ($alumnos as $a) {
        $nc = str_replace(['"', ','], '', (string) ($a['numero_control'] ?? ''));
        $prom = $a['promedio'] !== null && $a['promedio'] !== '' ? (string) $a['promedio'] : '';
        $out .= $nc . ',' . $prom . ",\n";
    }

    return $out;
}

<?php

/**
 * Captura de calificaciones por parcial.
 * Criterios Listening/Reading/… solo para especialidades de inglés;
 * el resto captura un promedio final (o CSV multi-fase).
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
        'promedio' => 'Calificación',
    ];
}

/**
 * ¿El grupo/especialidad usa rúbrica de habilidades de inglés?
 * I / IK / ING* → sí. C / CK / COMP* / prep / otros → no.
 */
function calificaciones_grupo_es_ingles(array $grupo): bool
{
    $esp = strtoupper(trim((string) ($grupo['esp_clave'] ?? '')));
    if ($esp !== '') {
        if (preg_match('/^(C|CK|COMP|INF|PREP)/', $esp) === 1) {
            return false;
        }
        if ($esp === 'I' || $esp === 'IK' || preg_match('/^ING/', $esp) === 1) {
            return true;
        }
    }

    $clave = strtoupper(trim((string) ($grupo['clave'] ?? '')));
    if ($clave === '') {
        return false;
    }
    // Kids / extensivo cómputo
    if (preg_match('/^(CK|C|EC)[A-Z0-9]/', $clave) === 1) {
        return false;
    }
    // Kids inglés / inglés regular / extensivo inglés
    if (preg_match('/^(IK|IS|IM|ID|I|EI|Y|T)[A-Z0-9]/', $clave) === 1) {
        return true;
    }

    return false;
}

/** Rúbrica de un solo promedio (cómputo, prep, kids cómputo, etc.). */
function calificaciones_rubrica_simple(): array
{
    return [
        ['codigo' => 'promedio', 'peso_pct' => 100.0, 'obligatorio' => true],
    ];
}

/** @param list<array{codigo?: string}> $criterios */
function calificaciones_rubrica_tiene_skills_ingles(array $criterios): bool
{
    foreach ($criterios as $c) {
        $cod = (string) ($c['codigo'] ?? '');
        if (in_array($cod, ACADEMICO_CRITERIOS_OBLIGATORIOS, true)) {
            return true;
        }
    }

    return false;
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

function calificaciones_obtener_rubrica(PDO $pdo, int $idGrupo, int $idFase, ?array $grupo = null): array
{
    $grupo = $grupo ?? calificaciones_cargar_grupo($pdo, $idGrupo) ?? [];
    $esIngles = calificaciones_grupo_es_ingles($grupo);

    try {
        $st = $pdo->prepare(
            'SELECT criterios_json FROM grupo_rubrica_parcial WHERE id_grupo = ? AND id_fase = ?'
        );
        $st->execute([$idGrupo, $idFase]);
        $json = $st->fetchColumn();
        if ($json) {
            $decoded = json_decode((string) $json, true);
            if (is_array($decoded) && $decoded !== []) {
                // No reutilizar Listening/Reading… en grupos que no son inglés.
                if (!$esIngles && calificaciones_rubrica_tiene_skills_ingles($decoded)) {
                    return calificaciones_rubrica_simple();
                }
                if ($esIngles || !calificaciones_rubrica_tiene_skills_ingles($decoded)) {
                    return $decoded;
                }
            }
        }
    } catch (PDOException $e) {
        // tabla nueva
    }

    return $esIngles ? academico_rubrica_default() : calificaciones_rubrica_simple();
}

/**
 * Asegura rúbrica simple persistida en no-inglés para no bloquear el guardado
 * ni dejar Listening/Reading guardados por error.
 */
function calificaciones_asegurar_rubrica_si_simple(PDO $pdo, int $idGrupo, int $idFase, array $grupo, int $idUsuario = 0): void
{
    if (calificaciones_grupo_es_ingles($grupo)) {
        return;
    }
    if ($idFase <= 0) {
        return;
    }
    $raw = null;
    try {
        $st = $pdo->prepare(
            'SELECT criterios_json FROM grupo_rubrica_parcial WHERE id_grupo = ? AND id_fase = ?'
        );
        $st->execute([$idGrupo, $idFase]);
        $raw = $st->fetchColumn();
    } catch (PDOException $e) {
        $raw = null;
    }
    if ($raw) {
        $decoded = json_decode((string) $raw, true);
        if (is_array($decoded) && $decoded !== [] && !calificaciones_rubrica_tiene_skills_ingles($decoded)) {
            return;
        }
    }
    calificaciones_guardar_rubrica($pdo, $idGrupo, $idFase, calificaciones_rubrica_simple(), $idUsuario);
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
 * Normaliza encabezado de columna de fase para emparejar con clave/nombre.
 */
function calificaciones_csv_norm_header(string $h): string
{
    $h = strtoupper(trim($h));
    $h = str_replace(['_', '-'], ' ', $h);
    $h = preg_replace('/\s+/', ' ', $h) ?? $h;

    return $h;
}

/**
 * Resuelve columnas del CSV a id_fase usando fases presentadas (o todas).
 *
 * @param list<string> $headers
 * @param list<array<string,mixed>> $fases
 * @return array{ok:bool,message?:string,map?:array<int,int>,modo?:string,id_fase_unica?:int}
 */
function calificaciones_csv_mapear_columnas_fase(array $headers, array $fases): array
{
    if ($headers === []) {
        return ['ok' => false, 'message' => 'Sin encabezados'];
    }

    $normHeaders = array_map('calificaciones_csv_norm_header', $headers);
    $controlIdx = null;
    foreach ($normHeaders as $i => $h) {
        if ($h === 'NUMERO CONTROL' || $h === 'NUMERO_CONTROL' || $h === 'CONTROL' || $h === 'N CONTROL') {
            $controlIdx = $i;
            break;
        }
    }
    if ($controlIdx === null) {
        $controlIdx = 0;
    }

    $byClave = [];
    $byNombre = [];
    foreach ($fases as $f) {
        $id = (int) ($f['id_fase'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $ck = calificaciones_csv_norm_header((string) ($f['clave_fase'] ?? ''));
        $nm = calificaciones_csv_norm_header((string) ($f['nombre_fase'] ?? ''));
        if ($ck !== '') {
            $byClave[$ck] = $id;
        }
        if ($nm !== '') {
            $byNombre[$nm] = $id;
        }
        // "WINDOWS — Parcial 1" / "WINDOWS Parcial 1"
        if ($ck !== '' && $nm !== '' && $ck !== $nm) {
            $byNombre[calificaciones_csv_norm_header($ck . ' ' . $nm)] = $id;
        }
    }

    $map = []; // colIndex => id_fase
    $califIdx = null;
    foreach ($normHeaders as $i => $h) {
        if ($i === $controlIdx) {
            continue;
        }
        if ($h === '' || $h === 'OBSERVACIONES' || $h === 'OBS') {
            continue;
        }
        if ($h === 'CALIFICACION' || $h === 'PROMEDIO' || $h === 'NOTA' || $h === 'CALIF') {
            $califIdx = $i;
            continue;
        }
        if (isset($byClave[$h])) {
            $map[$i] = $byClave[$h];
            continue;
        }
        if (isset($byNombre[$h])) {
            $map[$i] = $byNombre[$h];
            continue;
        }
        // Prefijo: "WINDOWS PARCIAL 7" → WINDOWS
        foreach ($byClave as $ck => $id) {
            if ($ck !== '' && str_starts_with($h, $ck)) {
                $map[$i] = $id;
                break;
            }
        }
        if (!isset($map[$i])) {
            foreach ($byNombre as $nm => $id) {
                if ($nm !== '' && (str_starts_with($h, $nm) || str_contains($h, $nm))) {
                    $map[$i] = $id;
                    break;
                }
            }
        }
    }

    if ($map !== []) {
        return ['ok' => true, 'modo' => 'multifase', 'map' => $map, 'control_idx' => $controlIdx];
    }

    // Formato clásico: numero_control,calificacion[,obs] → una sola fase (la seleccionada)
    if ($califIdx !== null || count($headers) >= 2) {
        return [
            'ok' => true,
            'modo' => 'unica',
            'map' => [],
            'control_idx' => $controlIdx,
            'calif_idx' => $califIdx ?? 1,
            'obs_idx' => ($califIdx !== null ? $califIdx + 1 : 2),
        ];
    }

    return ['ok' => false, 'message' => 'No se reconocieron columnas de fase ni calificacion'];
}

/**
 * Importa CSV:
 * - Clásico: numero_control,calificacion[,observaciones] (requiere id_fase)
 * - Multi-fase: numero_control,<fase1>,<fase2>,… (una columna por fase presentada)
 *
 * @return array{ok:bool,message:string,guardadas?:int,errores?:list<string>}
 */
function calificaciones_importar_csv_promedios(
    PDO $pdo,
    int $idGrupo,
    int $idFase,
    string $csvText,
    int $idUsuario,
    ?array $fasesObjetivo = null
): array {
    if (!calificaciones_puede_capturar_grupo($pdo, $idGrupo)) {
        return ['ok' => false, 'message' => 'Sin permiso'];
    }

    $grupo = calificaciones_cargar_grupo($pdo, $idGrupo);
    if (!$grupo) {
        return ['ok' => false, 'message' => 'Grupo no encontrado'];
    }

    $ctx = calificaciones_contexto_fase_grupo($pdo, $grupo);
    $fases = $fasesObjetivo;
    if ($fases === null || $fases === []) {
        $fases = $ctx['fases_presentadas'] !== []
            ? $ctx['fases_presentadas']
            : ($ctx['fases'] ?? []);
    }

    // Alumnos del grupo (fase de referencia solo para listar)
    $idFaseLista = $idFase > 0 ? $idFase : (int) (($fases[0]['id_fase'] ?? 0));
    if ($idFaseLista <= 0) {
        return ['ok' => false, 'message' => 'No hay fases para este grupo'];
    }
    $alumnos = calificaciones_listar_alumnos($pdo, $idGrupo, $idFaseLista);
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

    $firstRaw = trim((string) $lines[0]);
    $delim = str_contains($firstRaw, ';') && !str_contains($firstRaw, ',') ? ';' : ',';
    $headers = str_getcsv($firstRaw, $delim);
    $headers = array_map(static fn ($h) => trim((string) $h), $headers);
    $hasHeader = false;
    $h0 = calificaciones_csv_norm_header((string) ($headers[0] ?? ''));
    if ($h0 === 'NUMERO CONTROL' || $h0 === 'CONTROL' || str_contains(strtolower($firstRaw), 'numero_control')) {
        $hasHeader = true;
    }

    $start = $hasHeader ? 1 : 0;
    $mapInfo = $hasHeader
        ? calificaciones_csv_mapear_columnas_fase($headers, $fases)
        : ['ok' => true, 'modo' => 'unica', 'control_idx' => 0, 'calif_idx' => 1, 'obs_idx' => 2, 'map' => []];

    if (!$mapInfo['ok']) {
        return ['ok' => false, 'message' => $mapInfo['message'] ?? 'CSV no reconocido'];
    }

    if (($mapInfo['modo'] ?? '') === 'unica' && $idFase <= 0) {
        return ['ok' => false, 'message' => 'Seleccione la fase/parcial o use columnas por fase en el CSV'];
    }

    $guardadas = 0;
    $errores = [];
    $controlIdx = (int) ($mapInfo['control_idx'] ?? 0);

    $pdo->beginTransaction();
    try {
        for ($i = $start; $i < count($lines); $i++) {
            $raw = trim((string) $lines[$i]);
            if ($raw === '') {
                continue;
            }
            $rowDelim = str_contains($raw, ';') && !str_contains($raw, ',') ? ';' : ',';
            $cols = str_getcsv($raw, $rowDelim);
            $control = strtoupper(trim((string) ($cols[$controlIdx] ?? '')));
            if ($control === '') {
                $errores[] = 'Línea ' . ($i + 1) . ': falta número de control';
                continue;
            }
            $idAlumno = $porControl[$control] ?? 0;
            if ($idAlumno <= 0) {
                $errores[] = 'Línea ' . ($i + 1) . ': control ' . $control . ' no está en este grupo';
                continue;
            }

            if (($mapInfo['modo'] ?? '') === 'multifase') {
                foreach (($mapInfo['map'] ?? []) as $colIdx => $idFaseCol) {
                    $notaRaw = trim((string) ($cols[(int) $colIdx] ?? ''));
                    if ($notaRaw === '') {
                        continue;
                    }
                    if (!is_numeric(str_replace(',', '.', $notaRaw))) {
                        $errores[] = 'Línea ' . ($i + 1) . ' (' . $control . '): calificación inválida en columna ' . ((int) $colIdx + 1);
                        continue;
                    }
                    $res = calificaciones_guardar_promedio_simple(
                        $pdo,
                        $idAlumno,
                        (int) $idFaseCol,
                        $idGrupo,
                        (float) str_replace(',', '.', $notaRaw),
                        $idUsuario,
                        'Carga CSV multi-fase'
                    );
                    if ($res['ok']) {
                        $guardadas++;
                    } else {
                        $errores[] = 'Línea ' . ($i + 1) . ' (' . $control . '): ' . ($res['message'] ?? 'error');
                    }
                }
                continue;
            }

            $califIdx = (int) ($mapInfo['calif_idx'] ?? 1);
            $obsIdx = (int) ($mapInfo['obs_idx'] ?? 2);
            $notaRaw = trim((string) ($cols[$califIdx] ?? ''));
            $obs = trim((string) ($cols[$obsIdx] ?? ''));
            if ($notaRaw === '' || !is_numeric(str_replace(',', '.', $notaRaw))) {
                $errores[] = 'Línea ' . ($i + 1) . ' (' . $control . '): calificación inválida';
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

/**
 * Plantilla CSV multi-fase: numero_control + una columna por fase presentada.
 * Si no hay presentadas, usa todas las fases de la especialidad.
 */
function calificaciones_plantilla_csv_multifase(PDO $pdo, int $idGrupo): string
{
    $grupo = calificaciones_cargar_grupo($pdo, $idGrupo);
    if (!$grupo) {
        return "numero_control\n";
    }
    $ctx = calificaciones_contexto_fase_grupo($pdo, $grupo);
    $fases = $ctx['fases_presentadas'] !== []
        ? $ctx['fases_presentadas']
        : ($ctx['fases'] ?? []);

    $headers = ['numero_control'];
    foreach ($fases as $f) {
        $label = trim((string) ($f['clave_fase'] ?? ''));
        if ($label === '') {
            $label = trim((string) ($f['nombre_fase'] ?? ('fase_' . (int) ($f['id_fase'] ?? 0))));
        }
        $label = str_replace([',', ';', '"'], ' ', $label);
        $headers[] = $label;
    }

    $idFaseRef = (int) (($fases[0]['id_fase'] ?? 0));
    $alumnos = $idFaseRef > 0
        ? calificaciones_listar_alumnos($pdo, $idGrupo, $idFaseRef)
        : [];

    // Prefill: calificaciones ya guardadas por fase
    $porAlumnoFase = [];
    if ($alumnos !== [] && $fases !== []) {
        $ids = array_map(static fn ($a) => (int) $a['id_alumno'], $alumnos);
        $idsF = array_map(static fn ($f) => (int) $f['id_fase'], $fases);
        $inA = implode(',', array_fill(0, count($ids), '?'));
        $inF = implode(',', array_fill(0, count($idsF), '?'));
        $st = $pdo->prepare(
            "SELECT id_alumno, id_fase, promedio FROM alumno_calificacion_parcial
             WHERE id_alumno IN ($inA) AND id_fase IN ($inF)"
        );
        $st->execute([...$ids, ...$idsF]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $porAlumnoFase[(int) $r['id_alumno']][(int) $r['id_fase']] = $r['promedio'];
        }
    }

    $out = implode(',', $headers) . "\n";
    foreach ($alumnos as $a) {
        $nc = str_replace(['"', ',', ';'], '', (string) ($a['numero_control'] ?? ''));
        $row = [$nc];
        $idA = (int) $a['id_alumno'];
        foreach ($fases as $f) {
            $idF = (int) $f['id_fase'];
            $v = $porAlumnoFase[$idA][$idF] ?? '';
            $row[] = $v !== null && $v !== '' ? (string) $v : '';
        }
        $out .= implode(',', $row) . "\n";
    }

    return $out;
}

/** Texto CSV plantilla clásica (una fase). */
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

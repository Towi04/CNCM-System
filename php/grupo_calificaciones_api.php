<?php
declare(strict_types=1);
require __DIR__ . '/../config.php';

$idGrupo = (int) ($_GET['id_grupo'] ?? $_POST['id_grupo'] ?? 0);
if (!isset($_SESSION['user_id']) || !calificaciones_puede_capturar_grupo($pdo, $idGrupo)) {
    hay_json_response(['status' => 'error', 'message' => 'Sin permiso para este grupo']);
    exit;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$idUsuario = (int) $_SESSION['user_id'];

if ($action === 'cargar') {
    $grupo = calificaciones_cargar_grupo($pdo, $idGrupo);
    if (!$grupo) {
        hay_json_response(['status' => 'error', 'message' => 'Grupo no encontrado']);
        exit;
    }
    $idFase = (int) ($_GET['id_fase'] ?? $_POST['id_fase'] ?? 0);
    if ($idFase <= 0) {
        $idFase = calificaciones_fase_sugerida($pdo, $grupo);
    }
    $idEsp = (int) ($grupo['id_especialidad'] ?? 0);
    $fases = $idEsp ? fase_listar($pdo, $idEsp) : [];
    $esIngles = calificaciones_grupo_es_ingles($grupo);
    if ($idFase > 0 && !$esIngles) {
        calificaciones_asegurar_rubrica_si_simple($pdo, $idGrupo, $idFase, $grupo, $idUsuario);
    }
    $rubrica = $idFase > 0 ? calificaciones_obtener_rubrica($pdo, $idGrupo, $idFase, $grupo) : [];
    $rubricaGuardada = $idFase > 0 && calificaciones_rubrica_guardada($pdo, $idGrupo, $idFase);
    $alumnos = $idFase > 0 ? calificaciones_listar_alumnos($pdo, $idGrupo, $idFase) : [];
    $pos = academico_posicion_grupo($pdo, $grupo);
    $faseCtx = calificaciones_contexto_fase_grupo($pdo, $grupo);

    hay_json_response([
        'status' => 'ok',
        'grupo' => [
            'id_grupo' => (int) $grupo['id_grupo'],
            'clave' => $grupo['clave'],
            'esp_clave' => $grupo['esp_clave'] ?? '',
            'id_fase_actual' => (int) ($grupo['id_fase_actual'] ?? 0),
        ],
        'es_ingles' => $esIngles,
        'fases' => array_map(static fn ($f) => [
            'id_fase' => (int) $f['id_fase'],
            'clave_fase' => $f['clave_fase'] ?? '',
            'nombre_fase' => $f['nombre_fase'] ?? '',
            'orden' => isset($f['orden']) ? (int) $f['orden'] : 0,
        ], $fases),
        'id_fase' => $idFase,
        'rubrica' => $rubrica,
        'rubrica_guardada' => $rubricaGuardada,
        'criterios_labels' => calificaciones_criterios_etiquetas(),
        'alumnos' => $alumnos,
        'posicion' => $pos,
        'fase_contexto' => $faseCtx,
        'nota_minima' => ACADEMICO_NOTA_MINIMA,
    ]);
    exit;
}

if ($action === 'guardar_rubrica') {
    $idFase = (int) ($_POST['id_fase'] ?? 0);
    $criterios = json_decode($_POST['criterios'] ?? '[]', true);
    if ($idFase <= 0 || !is_array($criterios)) {
        hay_json_response(['status' => 'error', 'message' => 'Datos inválidos']);
        exit;
    }
    $grupo = calificaciones_cargar_grupo($pdo, $idGrupo) ?? [];
    if (!calificaciones_grupo_es_ingles($grupo) && calificaciones_rubrica_tiene_skills_ingles($criterios)) {
        hay_json_response([
            'status' => 'error',
            'message' => 'Listening/Reading/… solo aplican a grupos de inglés. Use una sola calificación.',
        ]);
        exit;
    }
    $res = calificaciones_guardar_rubrica($pdo, $idGrupo, $idFase, $criterios, $idUsuario);
    hay_json_response(['status' => $res['ok'] ? 'ok' : 'error', 'message' => $res['message']]);
    exit;
}

if ($action === 'guardar_alumno') {
    $idAlumno = (int) ($_POST['id_alumno'] ?? 0);
    $idFase = (int) ($_POST['id_fase'] ?? 0);
    $notas = json_decode($_POST['notas'] ?? '{}', true);
    $obs = trim($_POST['observaciones'] ?? '');
    if ($idAlumno <= 0 || $idFase <= 0 || !is_array($notas)) {
        hay_json_response(['status' => 'error', 'message' => 'Datos inválidos']);
        exit;
    }
    $grupo = calificaciones_cargar_grupo($pdo, $idGrupo) ?? [];
    if (!calificaciones_grupo_es_ingles($grupo)) {
        calificaciones_asegurar_rubrica_si_simple($pdo, $idGrupo, $idFase, $grupo, $idUsuario);
    }
    $rubrica = calificaciones_obtener_rubrica($pdo, $idGrupo, $idFase, $grupo);
    $res = calificaciones_guardar_alumno($pdo, $idAlumno, $idFase, $idGrupo, $notas, $rubrica, $idUsuario, $obs);
    hay_json_response([
        'status' => $res['ok'] ? 'ok' : 'error',
        'message' => $res['message'],
        'promedio' => $res['promedio'] ?? null,
        'aprobado' => $res['aprobado'] ?? null,
    ]);
    exit;
}

if ($action === 'guardar_lote') {
    $idFase = (int) ($_POST['id_fase'] ?? 0);
    $lote = json_decode($_POST['alumnos'] ?? '[]', true);
    if ($idFase <= 0 || !is_array($lote)) {
        hay_json_response(['status' => 'error', 'message' => 'Datos inválidos']);
        exit;
    }
    $grupo = calificaciones_cargar_grupo($pdo, $idGrupo) ?? [];
    if (!calificaciones_grupo_es_ingles($grupo)) {
        calificaciones_asegurar_rubrica_si_simple($pdo, $idGrupo, $idFase, $grupo, $idUsuario);
    }
    $rubrica = calificaciones_obtener_rubrica($pdo, $idGrupo, $idFase, $grupo);
    $ok = 0;
    $errores = [];
    foreach ($lote as $row) {
        $idAlumno = (int) ($row['id_alumno'] ?? 0);
        $notas = $row['notas'] ?? [];
        if ($idAlumno <= 0 || !is_array($notas) || $notas === []) {
            continue;
        }
        $res = calificaciones_guardar_alumno(
            $pdo,
            $idAlumno,
            $idFase,
            $idGrupo,
            $notas,
            $rubrica,
            $idUsuario,
            $row['observaciones'] ?? null
        );
        if ($res['ok']) {
            $ok++;
        } else {
            $errores[] = $res['message'];
        }
    }
    hay_json_response([
        'status' => $ok > 0 ? 'ok' : 'error',
        'message' => $ok > 0
            ? ("Guardadas {$ok} calificaciones" . ($errores ? '. Algunos errores.' : ''))
            : ($errores[0] ?? 'No hay calificaciones para guardar'),
        'guardadas' => $ok,
    ]);
    exit;
}

if ($action === 'set_fase_actual') {
    $idFase = (int) ($_POST['id_fase'] ?? 0);
    $res = calificaciones_actualizar_fase_actual($pdo, $idGrupo, $idFase, $idUsuario);
    hay_json_response([
        'status' => $res['ok'] ? 'ok' : 'error',
        'message' => $res['message'],
        'id_fase_actual' => (int) ($res['id_fase_actual'] ?? 0),
    ]);
    exit;
}

if ($action === 'csv_plantilla' || $action === 'csv_plantilla_multifase') {
    $grupo = calificaciones_cargar_grupo($pdo, $idGrupo);
    $clave = preg_replace('/[^a-zA-Z0-9_\-]/', '_', (string) ($grupo['clave'] ?? $idGrupo)) ?: 'grupo';
    $multifase = $action === 'csv_plantilla_multifase'
        || (string) ($_GET['multifase'] ?? $_POST['multifase'] ?? '1') === '1';
    if ($multifase) {
        $csv = calificaciones_plantilla_csv_multifase($pdo, $idGrupo);
        $filename = 'calificaciones_' . $clave . '_multifase.csv';
    } else {
        $idFase = (int) ($_GET['id_fase'] ?? $_POST['id_fase'] ?? 0);
        if ($idFase <= 0) {
            hay_json_response(['status' => 'error', 'message' => 'Indique la fase']);
            exit;
        }
        $csv = calificaciones_plantilla_csv($pdo, $idGrupo, $idFase);
        $filename = 'calificaciones_' . $clave . '_fase' . $idFase . '.csv';
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF";
    echo $csv;
    exit;
}

if ($action === 'csv_import') {
    $idFase = (int) ($_POST['id_fase'] ?? 0);
    $texto = (string) ($_POST['csv_text'] ?? '');
    if ($texto === '' && !empty($_FILES['csv_file']['tmp_name']) && is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
        $texto = (string) file_get_contents($_FILES['csv_file']['tmp_name']);
    }
    $res = calificaciones_importar_csv_promedios($pdo, $idGrupo, $idFase, $texto, $idUsuario);
    hay_json_response([
        'status' => $res['ok'] ? 'ok' : 'error',
        'message' => $res['message'],
        'guardadas' => (int) ($res['guardadas'] ?? 0),
        'errores' => $res['errores'] ?? [],
    ]);
    exit;
}

hay_json_response(['status' => 'error', 'message' => 'Acción no válida']);
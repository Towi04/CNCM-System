<?php
declare(strict_types=1);
require __DIR__ . '/../config.php';

if (!isset($_SESSION['user_id']) || !pe_escolarizada_puede_gestionar()) {
    hay_json_response(['status' => 'error', 'message' => 'Sin permiso']);
    exit;
}

$action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');
$idUsuario = (int) ($_SESSION['user_id'] ?? 0);
$idGrupo = (int) ($_GET['id_grupo'] ?? $_POST['id_grupo'] ?? 0);

if ($action === 'contexto') {
    if ($idGrupo <= 0) {
        hay_json_response(['status' => 'error', 'message' => 'Indique el grupo']);
        exit;
    }
    $ctx = pe_escolarizada_contexto_grupo($pdo, $idGrupo);
    hay_json_response(array_merge(['status' => $ctx['ok'] ? 'ok' : 'error'], $ctx));
    exit;
}

if ($action === 'inicializar') {
    $cuat = (int) ($_POST['cuatrimestre'] ?? 1);
    $res = pe_escolarizada_inicializar_grupo($pdo, $idGrupo, $cuat);
    hay_json_response(['status' => $res['ok'] ? 'ok' : 'error'] + $res);
    exit;
}

if ($action === 'avanzar') {
    $bach = trim((string) ($_POST['bachillerato'] ?? ''));
    $res = pe_escolarizada_avanzar_cuatrimestre(
        $pdo,
        $idGrupo,
        $idUsuario,
        $bach !== '' ? $bach : null
    );
    hay_json_response(['status' => $res['ok'] ? 'ok' : 'error'] + $res);
    exit;
}

if ($action === 'dividir_bachillerato') {
    $bach = strtoupper(trim((string) ($_POST['bachillerato'] ?? '')));
    $cuat = (int) ($_POST['cuatrimestre'] ?? 5);
    $ids = json_decode((string) ($_POST['id_alumnos'] ?? '[]'), true);
    if (!is_array($ids)) {
        $ids = [];
    }
    $res = pe_escolarizada_dividir_bachillerato($pdo, $idGrupo, $bach, $ids, $idUsuario, $cuat);
    hay_json_response(['status' => $res['ok'] ? 'ok' : 'error'] + $res);
    exit;
}

if ($action === 'guardar_calificacion') {
    $idAlumno = (int) ($_POST['id_alumno'] ?? 0);
    $cuat = (int) ($_POST['cuatrimestre'] ?? 0);
    $mat = trim((string) ($_POST['materia_clave'] ?? ''));
    $cal = (float) str_replace(',', '.', (string) ($_POST['calificacion'] ?? ''));
    $obs = trim((string) ($_POST['observaciones'] ?? ''));
    $res = pe_escolarizada_guardar_calificacion(
        $pdo,
        $idAlumno,
        $idGrupo,
        $cuat,
        $mat,
        $cal,
        $idUsuario,
        $obs !== '' ? $obs : null
    );
    hay_json_response(['status' => $res['ok'] ? 'ok' : 'error'] + $res);
    exit;
}

if ($action === 'historial_alumno') {
    $idAlumno = (int) ($_GET['id_alumno'] ?? $_POST['id_alumno'] ?? 0);
    $rows = pe_escolarizada_historial_alumno($pdo, $idAlumno);
    hay_json_response(['status' => 'ok', 'historial' => $rows]);
    exit;
}

hay_json_response(['status' => 'error', 'message' => 'Acción no válida']);

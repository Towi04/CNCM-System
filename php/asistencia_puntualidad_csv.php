<?php
declare(strict_types=1);

require __DIR__ . '/../config.php';

if (empty($_SESSION['user_id'])) {
    http_response_code(403);
    echo 'No autorizado';
    exit;
}

if (!function_exists('asistencia_puede_ver_puntualidad') || !asistencia_puede_ver_puntualidad()) {
    http_response_code(403);
    echo 'No autorizado';
    exit;
}

$fechaDesde = trim((string) ($_GET['desde'] ?? ''));
$fechaHasta = trim((string) ($_GET['hasta'] ?? ''));
$modo = strtolower(trim((string) ($_GET['modo'] ?? 'ambas')));

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaDesde) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaHasta)) {
    http_response_code(400);
    echo 'Indique fechas válidas (AAAA-MM-DD).';
    exit;
}

if ($fechaDesde > $fechaHasta) {
    [$fechaDesde, $fechaHasta] = [$fechaHasta, $fechaDesde];
}

$dias = (int) ((new DateTimeImmutable($fechaDesde))->diff(new DateTimeImmutable($fechaHasta))->days);
if ($dias > 92) {
    http_response_code(400);
    echo 'El rango máximo es de 93 días (3 meses).';
    exit;
}

if (!in_array($modo, ['entrada', 'salida', 'ambas'], true)) {
    $modo = 'ambas';
}

$idPlantel = function_exists('plantel_id_activo') ? (int) plantel_id_activo() : (int) plantel_scope_id($pdo);
asistencia_ensure_schema($pdo);
asistencia_puntualidad_enviar_csv($pdo, $idPlantel, $fechaDesde, $fechaHasta, $modo);
exit;

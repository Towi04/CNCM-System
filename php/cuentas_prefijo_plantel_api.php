<?php
declare(strict_types=1);

require __DIR__ . '/../config.php';

if (empty($_SESSION['user_id'])) {
    hay_json_response(['status' => 'error', 'message' => 'Sesión expirada'], 401);
    exit;
}

$puede = (function_exists('rbac_tiene_acceso_total') && rbac_tiene_acceso_total())
    || (function_exists('rbac_rol_efectivo') && in_array(rbac_rol_efectivo(), ['supervisor', 'director'], true));
if (!$puede) {
    hay_json_response(['status' => 'error', 'message' => 'No autorizado'], 403);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    hay_json_response(['status' => 'error', 'message' => 'Método inválido']);
    exit;
}

$slug = strtolower(trim((string) ($_POST['slug'] ?? '')));
$idPlantel = (int) ($_POST['id_plantel'] ?? 0);
$limit = max(0, (int) ($_POST['limit'] ?? 0));
$dryRun = !isset($_POST['aplicar']) || (string) $_POST['aplicar'] !== '1';

if ($idPlantel <= 0 && $slug !== '') {
    $p = plantel_find($pdo, $slug);
    $idPlantel = (int) ($p['id_plantel'] ?? 0);
}
if ($idPlantel <= 0) {
    hay_json_response(['status' => 'error', 'message' => 'Indique plantel (slug o id)']);
    exit;
}

if (!function_exists('cuenta_digital_bulk_prefijo_plantel')) {
    hay_json_response(['status' => 'error', 'message' => 'Helper no disponible']);
    exit;
}

$res = cuenta_digital_bulk_prefijo_plantel($pdo, $idPlantel, $dryRun, $limit);
hay_json_response(array_merge(['status' => !empty($res['ok']) ? 'ok' : 'error'], $res));
exit;

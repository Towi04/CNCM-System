<?php
/**
 * Aplica login apellido_paterno+NC a alumnos (HAY + Moodle + Google).
 * No modifica numero_control.
 *
 * Migra legacy NC@ / gNC@ (letra plantel) → tovar1234 (o tovars1234 si hay choque).
 * Incluye alumnos sin HAY con moodle_user_id o email institucional legacy.
 *
 * Uso:
 *   php scripts/cuentas_prefijo_plantel.php --slug=guerrero --dry-run
 *   php scripts/cuentas_prefijo_plantel.php --slug=guerrero --aplicar
 *   php scripts/cuentas_prefijo_plantel.php --id-plantel=3 --dry-run --limit=50
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Solo CLI\n");
    exit(1);
}

require dirname(__DIR__) . '/config.php';

$opts = getopt('', ['slug:', 'id-plantel:', 'dry-run', 'aplicar', 'limit:', 'help']);
if (isset($opts['help']) || $opts === false) {
    echo "Uso:\n";
    echo "  php scripts/cuentas_prefijo_plantel.php --slug=guerrero --dry-run\n";
    echo "  php scripts/cuentas_prefijo_plantel.php --slug=guerrero --aplicar [--limit=N]\n";
    exit(isset($opts['help']) ? 0 : 1);
}

$slug = strtolower(trim((string) ($opts['slug'] ?? '')));
$idPlantel = (int) ($opts['id-plantel'] ?? 0);
$limit = max(0, (int) ($opts['limit'] ?? 0));
$dryRun = !isset($opts['aplicar']);

if ($idPlantel <= 0 && $slug !== '') {
    $p = function_exists('plantel_find') ? plantel_find($pdo, $slug) : null;
    $idPlantel = (int) ($p['id_plantel'] ?? 0);
}
if ($idPlantel <= 0) {
    fwrite(STDERR, "Indique --slug=guerrero|celaya|salamanca|fuentes o --id-plantel=N\n");
    exit(1);
}

if (!function_exists('cuenta_digital_bulk_prefijo_plantel')) {
    fwrite(STDERR, "Helper cuenta_digital_bulk_prefijo_plantel no disponible\n");
    exit(1);
}

echo ($dryRun ? "[DRY-RUN] " : "[APLICAR] ") . "Plantel id={$idPlantel}" . ($slug !== '' ? " slug={$slug}" : '') . "\n";

$res = cuenta_digital_bulk_prefijo_plantel($pdo, $idPlantel, $dryRun, $limit);
echo ($res['message'] ?? '') . "\n";

foreach (($res['resultados'] ?? []) as $r) {
    $plan = (array) ($r['plan'] ?? []);
    $estado = !empty($r['ok']) ? 'OK' : 'ERR';
    if (!empty($r['skip'])) {
        $estado = 'SKIP';
    }
    echo sprintf(
        "  [%s] alumno #%d  %s → %s  | %s\n",
        $estado,
        (int) ($r['id_alumno'] ?? 0),
        (string) ($plan['username_de'] ?? '?'),
        (string) ($plan['username_a'] ?? '?'),
        (string) ($r['message'] ?? '')
    );
}

exit(!empty($res['ok']) ? 0 : 2);

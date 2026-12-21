<?php
/**
 * Provisión de cuentas institucionales: Google Workspace + Moodle + HAY.
 */

if (!defined('CUENTA_PASSWORD_INICIAL')) {
    define('CUENTA_PASSWORD_INICIAL', 'Cncm*1234');
}

function cuenta_password_inicial(): string
{
    return CUENTA_PASSWORD_INICIAL;
}

/**
 * A partir de correo o usuario local, obtiene ambos campos para la BD.
 *
 * @return array{ok:bool,message?:string,email?:string,username?:string}
 */
function cuenta_resolver_identidad(string $input): array
{
    $input = strtolower(trim($input));
    if ($input === '') {
        return ['ok' => false, 'message' => 'Indique correo o nombre de usuario'];
    }

    $dominio = cuenta_dominio_email();
    if (str_contains($input, '@')) {
        $email = $input;
        $local = explode('@', $input, 2)[0];
    } else {
        $local = preg_replace('/[^a-z0-9._-]/', '', $input);
        if ($local === '') {
            return ['ok' => false, 'message' => 'Usuario inválido'];
        }
        $email = $local . '@' . $dominio;
    }

    if (!function_exists('auth_is_institutional_email') || !auth_is_institutional_email($email)) {
        return ['ok' => false, 'message' => 'El correo debe ser institucional (@' . $dominio . ')'];
    }

    return ['ok' => true, 'email' => $email, 'username' => $local];
}

function cuenta_dominio_email(): string
{
    if (defined('GOOGLE_WORKSPACE_DOMAIN') && trim((string) GOOGLE_WORKSPACE_DOMAIN) !== '') {
        return strtolower(trim((string) GOOGLE_WORKSPACE_DOMAIN));
    }

    return defined('INSTITUTIONAL_EMAIL_DOMAIN')
        ? strtolower((string) INSTITUTIONAL_EMAIL_DOMAIN)
        : 'cncm.edu.mx';
}

function cuenta_normalizar_token(string $texto): string
{
    $texto = trim($texto);
    if ($texto === '') {
        return '';
    }
    if (function_exists('iconv')) {
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $texto);
        if (is_string($ascii) && $ascii !== '') {
            $texto = $ascii;
        }
    }
    $texto = strtolower($texto);

    return (string) preg_replace('/[^a-z0-9]/', '', $texto);
}

/**
 * Letra legacy de login por plantel (g/c/s/f). Solo para detectar cuentas viejas.
 * El esquema actual es apellido_paterno + NC (ver cuenta_username_alumno_login).
 */
function cuenta_letra_plantel(string $slug): string
{
    $slug = strtolower(trim($slug));
    $mapa = [
        'guerrero' => 'g',
        'celaya' => 'c',
        'salamanca' => 's',
        'fuentes' => 'f',
    ];

    return $mapa[$slug] ?? '';
}

/** @return array<string, string> slug => letra */
function cuenta_letras_plantel_mapa(): array
{
    return [
        'guerrero' => 'g',
        'celaya' => 'c',
        'salamanca' => 's',
        'fuentes' => 'f',
    ];
}

/**
 * Token de número de control para login (sin letra de plantel legacy).
 * g1234 / 1234 → 1234.
 */
function cuenta_nc_sin_letra_login(string $numeroControl): string
{
    $t = cuenta_normalizar_token($numeroControl);
    if ($t === '') {
        return '';
    }
    if (preg_match('/^[gcsf](\d+)$/', $t, $m)) {
        return $m[1];
    }

    return $t;
}

/** True si el username luce como esquema legacy letra+NC (g1234). */
function cuenta_es_login_letra_plantel(string $username, string $numeroControl = ''): bool
{
    $u = strtolower(trim($username));
    if ($u === '') {
        return false;
    }
    if (preg_match('/^[gcsf]\d+$/', $u)) {
        return true;
    }
    $nc = cuenta_nc_sin_letra_login($numeroControl);
    if ($nc === '') {
        return false;
    }
    foreach (['g', 'c', 's', 'f'] as $letra) {
        if ($u === $letra . $nc) {
            return true;
        }
    }

    return false;
}

function cuenta_plantel_slug_desde(PDO $pdo, int|string|null $idOrSlug): string
{
    if ($idOrSlug === null || $idOrSlug === '') {
        return '';
    }
    if (is_string($idOrSlug) && !is_numeric($idOrSlug)) {
        return strtolower(trim($idOrSlug));
    }
    if (!function_exists('plantel_find')) {
        return '';
    }
    $p = plantel_find($pdo, is_numeric($idOrSlug) ? (int) $idOrSlug : (string) $idOrSlug);

    return strtolower(trim((string) ($p['slug'] ?? '')));
}

/**
 * ¿Username o email institucional ya usados por otro usuario/alumno?
 */
function cuenta_login_ocupado(
    PDO $pdo,
    string $username,
    ?int $exceptIdUsuario = null,
    ?int $exceptIdAlumno = null
): bool {
    $username = strtolower(trim($username));
    if ($username === '') {
        return false;
    }
    $email = $username . '@' . cuenta_dominio_email();

    $sqlU = 'SELECT id_usuario FROM usuarios
             WHERE (LOWER(username) = ? OR LOWER(email) = ?)';
    $paramsU = [$username, $email];
    if ($exceptIdUsuario !== null && $exceptIdUsuario > 0) {
        $sqlU .= ' AND id_usuario <> ?';
        $paramsU[] = $exceptIdUsuario;
    }
    $sqlU .= ' LIMIT 1';
    $st = $pdo->prepare($sqlU);
    $st->execute($paramsU);
    if ($st->fetchColumn()) {
        return true;
    }

    $sqlA = 'SELECT id_alumno FROM alumnos WHERE LOWER(email) = ?';
    $paramsA = [$email];
    if ($exceptIdAlumno !== null && $exceptIdAlumno > 0) {
        $sqlA .= ' AND id_alumno <> ?';
        $paramsA[] = $exceptIdAlumno;
    }
    $sqlA .= ' LIMIT 1';
    $stA = $pdo->prepare($sqlA);
    $stA->execute($paramsA);

    return (bool) $stA->fetchColumn();
}

/**
 * Username alumno: {apellido_paterno}{nc} (ej. tovar1234).
 * Si choca, {apellido_paterno}{1ª letra materno}{nc} (tovars1234).
 * $plantelSlug se ignora (compat); pase $alumno y $pdo para colisiones.
 *
 * @param array<string,mixed>|null $alumno fila con apellido_paterno/materno/numero_control/id_*
 */
function cuenta_username_alumno_login(
    string $numeroControl,
    string $plantelSlug = '',
    ?array $alumno = null,
    ?PDO $pdo = null
): string {
    unset($plantelSlug); // compat firma anterior (letra de plantel)
    $nc = cuenta_nc_sin_letra_login(
        $numeroControl !== ''
            ? $numeroControl
            : (string) ($alumno['numero_control'] ?? '')
    );
    if ($nc === '') {
        return '';
    }

    $apPat = cuenta_normalizar_token((string) ($alumno['apellido_paterno'] ?? $alumno['apellido'] ?? ''));
    $apMat = cuenta_normalizar_token((string) ($alumno['apellido_materno'] ?? ''));

    // Sin apellido: fallback al NC (migración incompleta); evita username vacío.
    if ($apPat === '') {
        return $nc;
    }

    // usuarios.username VARCHAR(50): dejar margen para letra materno + NC.
    $maxAp = max(3, 48 - strlen($nc));
    if (strlen($apPat) > $maxAp) {
        $apPat = substr($apPat, 0, $maxAp);
    }

    $base = $apPat . $nc;
    $exceptU = isset($alumno['id_usuario']) ? (int) $alumno['id_usuario'] : null;
    $exceptA = isset($alumno['id_alumno']) ? (int) $alumno['id_alumno'] : null;
    if ($exceptU !== null && $exceptU <= 0) {
        $exceptU = null;
    }
    if ($exceptA !== null && $exceptA <= 0) {
        $exceptA = null;
    }

    if (!($pdo instanceof PDO) || !cuenta_login_ocupado($pdo, $base, $exceptU, $exceptA)) {
        return $base;
    }

    $letraMat = $apMat !== '' ? substr($apMat, 0, 1) : 'x';
    $conMat = $apPat . $letraMat . $nc;
    if (strlen($conMat) > 50) {
        $apShort = substr($apPat, 0, max(3, 49 - strlen($nc) - 1));
        $conMat = $apShort . $letraMat . $nc;
    }
    if (!cuenta_login_ocupado($pdo, $conMat, $exceptU, $exceptA)) {
        return $conMat;
    }

    // Colisión rara tras materno: sufijo numérico.
    for ($i = 2; $i <= 99; $i++) {
        $cand = $apPat . $letraMat . $i . $nc;
        if (strlen($cand) > 50) {
            $apShort = substr($apPat, 0, max(3, 48 - strlen((string) $i) - strlen($nc) - 1));
            $cand = $apShort . $letraMat . $i . $nc;
        }
        if (!cuenta_login_ocupado($pdo, $cand, $exceptU, $exceptA)) {
            return $cand;
        }
    }

    return $conMat;
}

/**
 * Correo institucional del alumno: {username}@dominio (apellido+nc).
 * $plantelSlugOrId se ignora para el local-part (compat); use $alumno + $pdo.
 *
 * @param array<string,mixed>|null $alumno
 */
function cuenta_email_alumno(
    string $numeroControl,
    string|int|null $plantelSlugOrId = null,
    ?PDO $pdo = null,
    ?array $alumno = null
): string {
    unset($plantelSlugOrId);
    if ($alumno === null) {
        $alumno = ['numero_control' => $numeroControl];
    } elseif ($numeroControl !== '' && empty($alumno['numero_control'])) {
        $alumno['numero_control'] = $numeroControl;
    }
    $local = cuenta_username_alumno_login($numeroControl, '', $alumno, $pdo);
    if ($local === '') {
        $local = cuenta_nc_sin_letra_login($numeroControl);
    }
    if ($local === '') {
        return '';
    }

    return $local . '@' . cuenta_dominio_email();
}

/**
 * Correos legacy a intentar renombrar en Google (NC@, gNC@, email actual).
 *
 * @param array<string,mixed> $alumno
 * @return list<string>
 */
function cuenta_emails_legacy_alumno(array $alumno, string $emailActual = ''): array
{
    $nc = trim((string) ($alumno['numero_control'] ?? ''));
    $ncToken = cuenta_nc_sin_letra_login($nc);
    $dominio = cuenta_dominio_email();
    $out = [];
    foreach ([$emailActual, (string) ($alumno['email'] ?? '')] as $e) {
        $e = strtolower(trim($e));
        if ($e !== '') {
            $out[] = $e;
        }
    }
    if ($ncToken !== '') {
        $out[] = $ncToken . '@' . $dominio;
        foreach (['g', 'c', 's', 'f'] as $letra) {
            $out[] = $letra . $ncToken . '@' . $dominio;
        }
    }
    if ($nc !== '' && strtolower($nc) !== $ncToken) {
        $out[] = strtolower($nc) . '@' . $dominio;
    }

    return array_values(array_unique(array_filter($out)));
}

/**
 * Genera la parte local del correo del personal (sin @dominio).
 * Ej.: Luis Enrique Tovar → letovar; colisión con ltovar → latovar.
 */
function cuenta_generar_local_part_personal(PDO $pdo, string $nombres, string $apellidoPaterno): string
{
    $nombresParts = array_values(array_filter(preg_split('/\s+/u', trim($nombres)) ?: []));
    $apellido = cuenta_normalizar_token($apellidoPaterno);
    if ($apellido === '' || empty($nombresParts)) {
        return '';
    }

    $initials = '';
    foreach ($nombresParts as $part) {
        $initials .= cuenta_normalizar_token(mb_substr($part, 0, 1));
    }
    $local = $initials . $apellido;
    if ($local !== '' && !cuenta_local_part_ocupado($pdo, $local)) {
        return $local;
    }

    $firstName = (string) ($nombresParts[0] ?? '');
    $restInitials = '';
    for ($i = 1, $c = count($nombresParts); $i < $c; $i++) {
        $restInitials .= cuenta_normalizar_token(mb_substr($nombresParts[$i], 0, 1));
    }

    $lenMax = mb_strlen($firstName);
    for ($len = 2; $len <= $lenMax; $len++) {
        $prefix = cuenta_normalizar_token(mb_substr($firstName, 0, $len)) . $restInitials;
        $candidate = $prefix . $apellido;
        if ($candidate !== '' && !cuenta_local_part_ocupado($pdo, $candidate)) {
            return $candidate;
        }
    }

    $suffix = 2;
    while (cuenta_local_part_ocupado($pdo, $local . $suffix)) {
        $suffix++;
    }

    return $local . $suffix;
}

function cuenta_email_personal(PDO $pdo, string $nombres, string $apellidoPaterno): string
{
    $local = cuenta_generar_local_part_personal($pdo, $nombres, $apellidoPaterno);

    return $local !== '' ? ($local . '@' . cuenta_dominio_email()) : '';
}

/** Primer token del campo apellido(s) como apellido paterno para el correo. */
function cuenta_apellido_paterno_desde_campo(string $apellidos): string
{
    $parts = array_values(array_filter(preg_split('/\s+/u', trim($apellidos)) ?: []));

    return (string) ($parts[0] ?? '');
}

function cuenta_local_part_ocupado(PDO $pdo, string $localPart): bool
{
    $localPart = cuenta_normalizar_token($localPart);
    if ($localPart === '') {
        return true;
    }
    $email = $localPart . '@' . cuenta_dominio_email();

    $st = $pdo->prepare('SELECT id_usuario FROM usuarios WHERE LOWER(email) = ? OR LOWER(username) = ? LIMIT 1');
    $st->execute([$email, $localPart]);
    if ($st->fetchColumn()) {
        return true;
    }

    if (function_exists('google_enabled') && google_enabled() && function_exists('google_usuario_existe')) {
        $g = google_usuario_existe($email);
        if (!empty($g['ok']) && !empty($g['existe'])) {
            return true;
        }
    }

    return false;
}

/**
 * Crea o verifica usuario Google; no falla si Google no está configurado.
 *
 * @return array{ok:bool,message:string,email?:string,creado?:bool,omitido?:bool}
 */
function cuenta_google_asegurar(string $nombre, string $apellido, string $email, bool $soloVerificar = false): array
{
    $email = strtolower(trim($email));
    if ($email === '') {
        return ['ok' => false, 'message' => 'Correo institucional vacío'];
    }

    if (!function_exists('google_enabled') || !google_enabled()) {
        return ['ok' => true, 'message' => 'Google no configurado (omitido)', 'email' => $email, 'omitido' => true];
    }

    if (!function_exists('google_usuario_existe')) {
        return ['ok' => false, 'message' => 'Helper de Google no disponible'];
    }

    $existe = google_usuario_existe($email);
    if (empty($existe['ok'])) {
        return ['ok' => false, 'message' => (string) ($existe['message'] ?? 'No se pudo consultar Google')];
    }

    if (!empty($existe['existe'])) {
        return ['ok' => true, 'message' => 'Cuenta Google existente', 'email' => $email, 'creado' => false];
    }

    if ($soloVerificar) {
        return [
            'ok' => false,
            'message' => 'El correo ' . $email . ' no existe en Google Workspace. Desmarque "Ya tiene cuenta Google" para crearla.',
        ];
    }

    if (!function_exists('google_crear_usuario')) {
        return ['ok' => false, 'message' => 'Helper de Google no disponible'];
    }

    $res = google_crear_usuario([
        'nombre' => $nombre,
        'apellido' => $apellido,
        'email_solicitado' => $email,
        'password_inicial' => cuenta_password_inicial(),
    ]);
    if (empty($res['ok'])) {
        return $res;
    }

    return [
        'ok' => true,
        'message' => (string) ($res['message'] ?? 'Usuario creado en Google'),
        'email' => (string) ($res['email'] ?? $email),
        'creado' => true,
    ];
}

/**
 * Provisión Google + actualización de email del alumno antes de HAY/Moodle.
 *
 * @return array{ok:bool,message:string,email?:string}
 */
function cuenta_externa_preparar_alumno(PDO $pdo, int $idAlumno, int $idPlantel): array
{
    $st = $pdo->prepare(
        'SELECT id_alumno, id_plantel, nombres, apellido_paterno, apellido_materno, numero_control, email
         FROM alumnos WHERE id_alumno = ? AND id_plantel = ? LIMIT 1'
    );
    $st->execute([$idAlumno, $idPlantel]);
    $al = $st->fetch(PDO::FETCH_ASSOC);
    if (!$al) {
        return ['ok' => false, 'message' => 'Alumno no encontrado'];
    }

    $nc = trim((string) ($al['numero_control'] ?? ''));
    if ($nc === '') {
        return ['ok' => false, 'message' => 'El alumno no tiene número de control'];
    }

    $username = cuenta_username_alumno_login($nc, '', $al, $pdo);
    $email = cuenta_email_alumno($nc, null, $pdo, $al);
    $nombre = trim((string) ($al['nombres'] ?? ''));
    $apellido = trim((string) (($al['apellido_paterno'] ?? '') . ' ' . ($al['apellido_materno'] ?? '')));

    // Renombrar correos legacy (NC@, gNC@, etc.) → apellido+nc@.
    $legacyCandidates = cuenta_emails_legacy_alumno($al, (string) ($al['email'] ?? ''));
    if (
        function_exists('google_enabled') && google_enabled()
        && function_exists('google_usuario_existe')
        && function_exists('google_renombrar_usuario')
    ) {
        foreach ($legacyCandidates as $emailViejo) {
            $emailViejo = strtolower(trim((string) $emailViejo));
            if ($emailViejo === '' || $emailViejo === strtolower($email)) {
                continue;
            }
            $ex = google_usuario_existe($emailViejo);
            if (empty($ex['ok']) || empty($ex['existe'])) {
                continue;
            }
            $ren = google_renombrar_usuario($emailViejo, $email);
            if (!empty($ren['ok'])) {
                break;
            }
        }
    }

    $google = cuenta_google_asegurar($nombre, $apellido, $email, false);
    if (empty($google['ok'])) {
        return $google;
    }

    $pdo->prepare('UPDATE alumnos SET email = ? WHERE id_alumno = ?')->execute([$email, $idAlumno]);

    $msgs = [(string) ($google['message'] ?? 'Correo institucional listo')];
    $moodleOk = true;
    $moodleError = null;

    if (function_exists('moodle_user_ensure_alumno')) {
        $moodle = moodle_user_ensure_alumno($pdo, $idAlumno, $idPlantel);
        if (empty($moodle['ok'])) {
            $moodleOk = false;
            $moodleError = $moodle;
            $msgs[] = 'Moodle pendiente: ' . (string) ($moodle['message'] ?? 'No se pudo crear usuario');
        } else {
            $msgs[] = (string) ($moodle['message'] ?? 'Moodle OK');
        }
    }

    return [
        'ok' => true,
        'message' => implode(' · ', array_filter($msgs)),
        'email' => $email,
        'username' => $username,
        'moodle_ok' => $moodleOk,
        'moodle_error' => $moodleError,
    ];
}

/**
 * Provisión Google + Moodle para personal recién registrado.
 *
 * @return array{ok:bool,message:string,email?:string}
 */
function cuenta_externa_provisionar_staff(
    PDO $pdo,
    int $idUsuario,
    bool $yaTieneGoogle,
    ?string $emailOverride = null,
    ?string $passwordPlain = null
): array {
    $st = $pdo->prepare(
        'SELECT id_usuario, nombre, apellido, username, email FROM usuarios WHERE id_usuario = ? LIMIT 1'
    );
    $st->execute([$idUsuario]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) {
        return ['ok' => false, 'message' => 'Usuario no encontrado'];
    }

    $email = strtolower(trim($emailOverride ?: (string) ($u['email'] ?? '')));
    if ($email === '') {
        return ['ok' => false, 'message' => 'Correo institucional vacío'];
    }

    $google = cuenta_google_asegurar(
        trim((string) ($u['nombre'] ?? '')),
        trim((string) ($u['apellido'] ?? '')),
        $email,
        $yaTieneGoogle
    );
    if (empty($google['ok'])) {
        return $google;
    }

    $msgs = [(string) ($google['message'] ?? '')];
    $moodleOk = true;
    $moodleError = null;
    $pass = ($passwordPlain !== null && $passwordPlain !== '')
        ? $passwordPlain
        : cuenta_password_inicial();

    if (function_exists('moodle_user_ensure_staff')) {
        $moodle = moodle_user_ensure_staff($pdo, $idUsuario, $pass);
        if (empty($moodle['ok'])) {
            // No bloquear el alta en HAY: Moodle puede fallar por política/duplicado.
            $moodleOk = false;
            $moodleError = $moodle;
            $msgs[] = 'Moodle pendiente: ' . (string) ($moodle['message'] ?? 'No se pudo crear usuario');
        } else {
            $msgs[] = (string) ($moodle['message'] ?? 'Moodle OK');
        }
    }

    return [
        'ok' => true,
        'message' => implode(' · ', array_filter($msgs)),
        'email' => $email,
        'moodle_ok' => $moodleOk,
        'moodle_error' => $moodleError,
    ];
}

<?php
/**
 * Vincular cuentas Google / Moodle existentes con HAY y unificar username.
 */

function cuenta_digital_ensure_schema(PDO $pdo): void
{
    if (function_exists('alumno_ensure_schema')) {
        alumno_ensure_schema($pdo);
    }
    if (function_exists('usuario_ensure_schema')) {
        usuario_ensure_schema($pdo);
    }
    if (function_exists('plantel_ensure_column')) {
        plantel_ensure_column($pdo, 'usuarios', 'moodle_user_id', 'INT UNSIGNED NULL', 'id_alumno');
    }
}

function cuenta_digital_puede_gestionar_staff(): bool
{
    if (function_exists('rbac_tiene_acceso_total') && rbac_tiene_acceso_total()) {
        return true;
    }

    return function_exists('rbac_cap') && rbac_cap('admin_usuarios');
}

function cuenta_digital_sanitize_username(string $username): string
{
    return function_exists('moodle_sanitize_username')
        ? moodle_sanitize_username($username)
        : strtolower(preg_replace('/[^a-z0-9._-]/', '', trim($username)));
}

/** @return array{ok:bool,message?:string,user?:array} */
function cuenta_digital_moodle_resolver(string $ref): array
{
    $ref = trim($ref);
    if ($ref === '') {
        return ['ok' => false, 'message' => 'Indique username, correo o ID Moodle'];
    }
    if (!function_exists('moodle_user_find_by_field')) {
        return ['ok' => false, 'message' => 'Moodle no disponible'];
    }

    if (ctype_digit($ref)) {
        $idM = (int) $ref;
        if ($idM > 0 && function_exists('moodle_user_get_by_id')) {
            $byId = moodle_user_get_by_id($idM);
            if (!empty($byId['ok'])) {
                return $byId;
            }
        }
    }

    $tries = [];
    if (str_contains($ref, '@')) {
        $tries[] = ['field' => 'email', 'value' => strtolower($ref)];
    }
    $tries[] = ['field' => 'username', 'value' => cuenta_digital_sanitize_username($ref)];
    if (ctype_digit($ref)) {
        $tries[] = ['field' => 'idnumber', 'value' => $ref];
    }

    foreach ($tries as $try) {
        if ($try['value'] === '') {
            continue;
        }
        $find = moodle_user_find_by_field($try['field'], $try['value']);
        if (!empty($find['users'][0])) {
            return [
                'ok' => true,
                'user' => $find['users'][0],
                'message' => 'Encontrado por ' . $try['field'],
            ];
        }
    }

    return ['ok' => false, 'message' => 'Usuario Moodle no encontrado para: ' . $ref];
}

/** @return array{ok:bool,message?:string,existe?:bool,email?:string} */
function cuenta_digital_google_verificar(string $email): array
{
    $email = strtolower(trim($email));
    if ($email === '' || !str_contains($email, '@')) {
        return ['ok' => false, 'message' => 'Correo Google inválido'];
    }
    if (!function_exists('google_usuario_existe')) {
        return ['ok' => false, 'message' => 'Google no configurado'];
    }

    return google_usuario_existe($email);
}

/**
 * Busca cuentas externas sin guardar (preview).
 *
 * @return array<string, mixed>
 */
function cuenta_digital_buscar_externas(string $googleEmail = '', string $moodleRef = ''): array
{
    $out = ['ok' => true, 'google' => null, 'moodle' => null];

    $googleEmail = strtolower(trim($googleEmail));
    if ($googleEmail !== '') {
        $g = cuenta_digital_google_verificar($googleEmail);
        $out['google'] = [
            'email' => $googleEmail,
            'existe' => !empty($g['existe']),
            'ok' => !empty($g['ok']),
            'message' => !empty($g['existe'])
                ? 'Cuenta Google encontrada'
                : ((string) ($g['message'] ?? 'No encontrada en Google Workspace')),
        ];
    }

    $moodleRef = trim($moodleRef);
    if ($moodleRef !== '') {
        $m = cuenta_digital_moodle_resolver($moodleRef);
        $u = (array) ($m['user'] ?? []);
        $out['moodle'] = [
            'ok' => !empty($m['ok']),
            'message' => (string) ($m['message'] ?? ''),
            'id' => (int) ($u['id'] ?? 0) ?: null,
            'username' => (string) ($u['username'] ?? ''),
            'email' => (string) ($u['email'] ?? ''),
            'firstname' => (string) ($u['firstname'] ?? ''),
            'lastname' => (string) ($u['lastname'] ?? ''),
        ];
    }

    return $out;
}

/** @return array{ok:bool,message:string} */
function cuenta_digital_hay_username_disponible(PDO $pdo, string $username, int $exceptIdUsuario = 0): array
{
    $username = cuenta_digital_sanitize_username($username);
    if ($username === '') {
        return ['ok' => false, 'message' => 'Username vacío o inválido'];
    }
    $st = $pdo->prepare('SELECT id_usuario FROM usuarios WHERE username = ? AND id_usuario <> ? LIMIT 1');
    $st->execute([$username, max(0, $exceptIdUsuario)]);
    if ($st->fetchColumn()) {
        return ['ok' => false, 'message' => 'El username «' . $username . '» ya está en uso en HAY'];
    }

    return ['ok' => true, 'message' => 'Disponible', 'username' => $username];
}

/** @return array{ok:bool,message:string,detalle?:array} */
function cuenta_digital_unificar_username(
    PDO $pdo,
    int $idUsuario,
    string $usernameDeseado,
    bool $actualizarMoodle = true,
    ?int $idMoodle = null,
    bool $actualizarEmail = false
): array {
    $usernameDeseado = cuenta_digital_sanitize_username($usernameDeseado);
    if ($usernameDeseado === '') {
        return ['ok' => false, 'message' => 'Username inválido'];
    }

    $disp = cuenta_digital_hay_username_disponible($pdo, $usernameDeseado, $idUsuario);
    if (empty($disp['ok'])) {
        return $disp;
    }

    $st = $pdo->prepare('SELECT id_usuario, username, email, moodle_user_id, id_alumno FROM usuarios WHERE id_usuario = ? LIMIT 1');
    $st->execute([$idUsuario]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) {
        return ['ok' => false, 'message' => 'Usuario HAY no encontrado'];
    }

    $emailNuevo = null;
    if ($actualizarEmail && function_exists('cuenta_dominio_email')) {
        $emailNuevo = $usernameDeseado . '@' . cuenta_dominio_email();
        $stEmail = $pdo->prepare('SELECT id_usuario FROM usuarios WHERE LOWER(email) = ? AND id_usuario <> ? LIMIT 1');
        $stEmail->execute([strtolower($emailNuevo), $idUsuario]);
        if ($stEmail->fetchColumn()) {
            return ['ok' => false, 'message' => 'El correo «' . $emailNuevo . '» ya está en uso en HAY'];
        }
    }

    $detalle = ['hay' => ['ok' => true, 'de' => $u['username'], 'a' => $usernameDeseado]];
    if ($emailNuevo !== null) {
        $pdo->prepare('UPDATE usuarios SET username = ?, email = ? WHERE id_usuario = ?')
            ->execute([$usernameDeseado, $emailNuevo, $idUsuario]);
        $detalle['hay']['email_de'] = $u['email'] ?? '';
        $detalle['hay']['email_a'] = $emailNuevo;
        if (!empty($u['id_alumno'])) {
            $pdo->prepare('UPDATE alumnos SET email = ? WHERE id_alumno = ?')
                ->execute([$emailNuevo, (int) $u['id_alumno']]);
        }
    } else {
        $pdo->prepare('UPDATE usuarios SET username = ? WHERE id_usuario = ?')->execute([$usernameDeseado, $idUsuario]);
    }

    $idM = $idMoodle ?? (int) ($u['moodle_user_id'] ?? 0);
    if ($actualizarMoodle && $idM > 0 && function_exists('moodle_user_update_fields')) {
        $fields = ['username' => $usernameDeseado];
        if ($emailNuevo !== null) {
            $fields['email'] = $emailNuevo;
        }
        $upd = moodle_user_update_fields($idM, $fields);
        $detalle['moodle'] = $upd;
        if (empty($upd['ok'])) {
            return [
                'ok' => false,
                'message' => 'HAY actualizado pero Moodle falló: ' . ($upd['message'] ?? ''),
                'detalle' => $detalle,
            ];
        }
    }

    return [
        'ok' => true,
        'message' => 'Username unificado: ' . $usernameDeseado,
        'username' => $usernameDeseado,
        'email' => $emailNuevo,
        'detalle' => $detalle,
    ];
}

/**
 * Aplica login con letra de plantel a HAY + Moodle + Google para un alumno.
 * No modifica numero_control.
 *
 * @return array<string, mixed>
 */
function cuenta_digital_aplicar_login_plantel(
    PDO $pdo,
    int $idAlumno,
    int $idPlantel,
    bool $dryRun = false
): array {
    cuenta_digital_ensure_schema($pdo);

    $st = $pdo->prepare(
        'SELECT a.id_alumno, a.id_plantel, a.numero_control, a.email AS alumno_email, a.id_usuario, a.moodle_user_id,
                u.username, u.email AS hay_email, u.moodle_user_id AS user_moodle_id
         FROM alumnos a
         LEFT JOIN usuarios u ON u.id_usuario = a.id_usuario
         WHERE a.id_alumno = ? AND a.id_plantel = ?
         LIMIT 1'
    );
    $st->execute([$idAlumno, $idPlantel]);
    $al = $st->fetch(PDO::FETCH_ASSOC);
    if (!$al) {
        return ['ok' => false, 'message' => 'Alumno no encontrado'];
    }

    $nc = trim((string) ($al['numero_control'] ?? ''));
    if ($nc === '') {
        return ['ok' => false, 'message' => 'Sin número de control'];
    }

    $slug = function_exists('cuenta_plantel_slug_desde')
        ? cuenta_plantel_slug_desde($pdo, $idPlantel)
        : '';
    if ($slug === '' || !function_exists('cuenta_username_alumno_login')) {
        return ['ok' => false, 'message' => 'Plantel sin letra de login configurada'];
    }

    $usernameNuevo = cuenta_username_alumno_login($nc, $slug);
    $emailNuevo = function_exists('cuenta_email_alumno')
        ? cuenta_email_alumno($nc, $slug)
        : ($usernameNuevo . '@' . (function_exists('cuenta_dominio_email') ? cuenta_dominio_email() : 'cncm.edu.mx'));

    $sinHay = empty($al['id_usuario']);
    $usernameActual = $sinHay
        ? '(sin HAY)'
        : trim((string) ($al['username'] ?? ''));
    $emailActual = strtolower(trim((string) (($al['hay_email'] ?? '') ?: ($al['alumno_email'] ?? ''))));
    $idMoodle = (int) (($al['moodle_user_id'] ?? 0) ?: ($al['user_moodle_id'] ?? 0));
    $yaOk = !$sinHay
        && strcasecmp($usernameActual, $usernameNuevo) === 0
        && ($emailActual === '' || strcasecmp($emailActual, $emailNuevo) === 0);

    $plan = [
        'id_alumno' => $idAlumno,
        'numero_control' => $nc,
        'plantel_slug' => $slug,
        'username_de' => $usernameActual,
        'username_a' => $usernameNuevo,
        'email_de' => $emailActual,
        'email_a' => $emailNuevo,
        'moodle_user_id' => $idMoodle,
        'crear_hay' => $sinHay,
        'ya_actualizado' => $yaOk,
    ];

    if ($yaOk) {
        return [
            'ok' => true,
            'message' => 'Ya tiene login con prefijo de plantel',
            'skip' => true,
            'plan' => $plan,
        ];
    }

    if ($dryRun) {
        $msg = $sinHay
            ? ('Dry-run: crearía HAY ' . $usernameNuevo . ' + renombraría Moodle/Google')
            : ('Dry-run: se renombraría a ' . $usernameNuevo);

        return [
            'ok' => true,
            'message' => $msg,
            'dry_run' => true,
            'plan' => $plan,
        ];
    }

    $detalle = [];
    $dominio = function_exists('cuenta_dominio_email') ? cuenta_dominio_email() : 'cncm.edu.mx';
    $ncToken = function_exists('cuenta_nc_sin_letra_login')
        ? cuenta_nc_sin_letra_login($nc)
        : preg_replace('/\D+/', '', $nc);

    // 1) Google: renombrar correo legacy (NC@) → letra+NC@ antes de crear HAY.
    $google = ['ok' => true, 'message' => 'Google omitido', 'omitido' => true];
    if (function_exists('google_enabled') && google_enabled()) {
        $emailViejoCandidates = array_values(array_unique(array_filter([
            $emailActual,
            function_exists('cuenta_email_alumno') ? cuenta_email_alumno($nc) : '',
            $ncToken !== '' ? (strtolower($ncToken) . '@' . $dominio) : '',
            strtolower($nc) . '@' . $dominio,
        ])));
        $destinoOk = false;
        if (function_exists('google_usuario_existe')) {
            $exDest = google_usuario_existe($emailNuevo);
            if (!empty($exDest['ok']) && !empty($exDest['existe'])) {
                $google = ['ok' => true, 'message' => 'Google destino ya existe', 'email' => $emailNuevo];
                $destinoOk = true;
            }
        }
        if (!$destinoOk) {
            $renamed = false;
            foreach ($emailViejoCandidates as $emailViejo) {
                $emailViejo = strtolower(trim((string) $emailViejo));
                if ($emailViejo === '' || $emailViejo === strtolower($emailNuevo)) {
                    continue;
                }
                if (!function_exists('google_usuario_existe')) {
                    break;
                }
                $ex = google_usuario_existe($emailViejo);
                if (empty($ex['ok']) || empty($ex['existe'])) {
                    continue;
                }
                if (!function_exists('google_renombrar_usuario')) {
                    break;
                }
                $google = google_renombrar_usuario($emailViejo, $emailNuevo);
                if (!empty($google['ok'])) {
                    $renamed = true;
                    break;
                }
                // Seguir con otros candidatos legacy; no cortar en el primer fallo.
            }
            if (!$renamed && function_exists('cuenta_google_asegurar')) {
                $stN = $pdo->prepare('SELECT nombres, apellido_paterno, apellido_materno FROM alumnos WHERE id_alumno = ? LIMIT 1');
                $stN->execute([$idAlumno]);
                $nom = $stN->fetch(PDO::FETCH_ASSOC) ?: [];
                $google = cuenta_google_asegurar(
                    trim((string) ($nom['nombres'] ?? '')),
                    trim((string) (($nom['apellido_paterno'] ?? '') . ' ' . ($nom['apellido_materno'] ?? ''))),
                    $emailNuevo,
                    false
                );
            }
        }
    }
    $detalle['google'] = $google;
    $okGoogle = !empty($google['ok']) || !empty($google['omitido']);
    if (!$okGoogle) {
        return [
            'ok' => false,
            'message' => 'Google falló: ' . ($google['message'] ?? ''),
            'plan' => $plan,
            'detalle' => $detalle,
        ];
    }

    // 2) Sin HAY: renombrar Moodle por ID (no requiere viewdetails) y fijar email.
    //    Con HAY: cuenta_digital_unificar_username sincroniza HAY+Moodle.
    if ($sinHay) {
        $moodle = ['ok' => true, 'message' => 'Moodle omitido', 'omitido' => true];
        if ($idMoodle > 0 && function_exists('moodle_user_update_fields') && function_exists('moodle_enabled') && moodle_enabled()) {
            $moodle = moodle_user_update_fields($idMoodle, [
                'username' => $usernameNuevo,
                'email' => $emailNuevo,
            ]);
        }
        $detalle['moodle'] = $moodle;
        if (empty($moodle['ok']) && empty($moodle['omitido'])) {
            return [
                'ok' => false,
                'message' => 'Moodle falló: ' . ($moodle['message'] ?? ''),
                'plan' => $plan,
                'detalle' => $detalle,
            ];
        }

        $pdo->prepare('UPDATE alumnos SET email = ? WHERE id_alumno = ?')->execute([$emailNuevo, $idAlumno]);

        if (!function_exists('usuario_crear_cuenta_alumno')) {
            return [
                'ok' => false,
                'message' => 'No se puede crear cuenta HAY (helper ausente)',
                'plan' => $plan,
                'detalle' => $detalle,
            ];
        }
        $cre = usuario_crear_cuenta_alumno($pdo, $idAlumno, $idPlantel);
        $detalle['hay_crear'] = $cre;
        if (empty($cre['ok']) && empty($cre['vinculado'])) {
            return [
                'ok' => false,
                'message' => 'HAY falló: ' . ($cre['message'] ?? 'no se pudo crear'),
                'plan' => $plan,
                'detalle' => $detalle,
            ];
        }
    } else {
        $idUsuario = (int) $al['id_usuario'];
        $uni = cuenta_digital_unificar_username(
            $pdo,
            $idUsuario,
            $usernameNuevo,
            true,
            $idMoodle > 0 ? $idMoodle : null,
            true
        );
        $detalle['hay_moodle'] = $uni;
        if (empty($uni['ok'])) {
            return [
                'ok' => false,
                'message' => (string) ($uni['message'] ?? 'Falló actualización HAY/Moodle'),
                'plan' => $plan,
                'detalle' => $detalle,
            ];
        }
    }

    return [
        'ok' => true,
        'message' => ($sinHay ? 'Cuenta creada/actualizada a ' : 'Login actualizado a ') . $usernameNuevo,
        'plan' => $plan,
        'detalle' => $detalle,
        'username' => $usernameNuevo,
        'email' => $emailNuevo,
    ];
}

/**
 * Candidatos a renombrar en un plantel (username = NC sin letra).
 *
 * @return list<array<string,mixed>>
 */
function cuenta_digital_candidatos_prefijo_plantel(PDO $pdo, int $idPlantel, int $limit = 0): array
{
    $slug = function_exists('cuenta_plantel_slug_desde')
        ? cuenta_plantel_slug_desde($pdo, $idPlantel)
        : '';
    $letra = function_exists('cuenta_letra_plantel') ? cuenta_letra_plantel($slug) : '';
    if ($letra === '' || !function_exists('cuenta_username_alumno_login')) {
        return [];
    }

    $st = $pdo->prepare(
        'SELECT a.id_alumno, a.numero_control, a.email AS alumno_email, a.id_usuario, a.moodle_user_id,
                u.username, u.email AS hay_email
         FROM alumnos a
         LEFT JOIN usuarios u ON u.id_usuario = a.id_usuario
         WHERE a.id_plantel = ?
           AND a.numero_control IS NOT NULL AND TRIM(a.numero_control) <> \'\'
         ORDER BY a.id_alumno ASC'
    );
    $st->execute([$idPlantel]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $nc = trim((string) ($row['numero_control'] ?? ''));
        $esperado = strtolower(cuenta_username_alumno_login($nc, $slug));
        if ($esperado === '') {
            continue;
        }

        $ncToken = function_exists('cuenta_nc_sin_letra_login')
            ? strtolower(cuenta_nc_sin_letra_login($nc))
            : strtolower((string) preg_replace('/\D+/', '', $nc));
        $user = strtolower(trim((string) ($row['username'] ?? '')));
        $emailHay = strtolower(trim((string) ($row['hay_email'] ?? '')));
        $emailAlum = strtolower(trim((string) ($row['alumno_email'] ?? '')));
        $emailLocalHay = strtolower((string) explode('@', $emailHay, 2)[0]);
        $emailLocalAlum = strtolower((string) explode('@', $emailAlum, 2)[0]);
        $idMoodle = (int) ($row['moodle_user_id'] ?? 0);
        $sinHay = empty($row['id_usuario']);

        if (!$sinHay && $user === $esperado) {
            // Ya tiene HAY con prefijo; solo incluir si el email institucional sigue legacy.
            if ($emailLocalHay === $esperado || ($emailLocalHay === '' && $emailLocalAlum === $esperado)) {
                continue;
            }
            if ($emailLocalHay !== $ncToken && $emailLocalAlum !== $ncToken) {
                continue;
            }
        }

        if ($sinHay) {
            // Sin cuenta HAY: candidatos con Moodle ligado o email institucional = NC / letra+NC.
            $emailLegacy = ($emailLocalAlum === $ncToken || $emailLocalAlum === strtolower($nc));
            $emailPrefijo = ($emailLocalAlum === $esperado);
            if ($idMoodle <= 0 && !$emailLegacy && !$emailPrefijo) {
                continue;
            }
        } else {
            // Con HAY: solo si username o email local aún lucen como NC crudo.
            if (
                $user !== $ncToken
                && $user !== strtolower($nc)
                && $emailLocalHay !== $ncToken
                && $emailLocalAlum !== $ncToken
            ) {
                continue;
            }
        }

        $out[] = $row;
        if ($limit > 0 && count($out) >= $limit) {
            break;
        }
    }

    return $out;
}

/**
 * Bulk dry-run o aplicación de prefijo de plantel.
 *
 * @return array<string, mixed>
 */
function cuenta_digital_bulk_prefijo_plantel(
    PDO $pdo,
    int $idPlantel,
    bool $dryRun = true,
    int $limit = 0
): array {
    $slug = function_exists('cuenta_plantel_slug_desde')
        ? cuenta_plantel_slug_desde($pdo, $idPlantel)
        : '';
    $candidatos = cuenta_digital_candidatos_prefijo_plantel($pdo, $idPlantel, $limit);
    $resultados = [];
    $ok = 0;
    $fail = 0;
    $skip = 0;

    foreach ($candidatos as $c) {
        $idAl = (int) ($c['id_alumno'] ?? 0);
        $res = cuenta_digital_aplicar_login_plantel($pdo, $idAl, $idPlantel, $dryRun);
        $resultados[] = array_merge(['id_alumno' => $idAl], $res);
        if (!empty($res['skip'])) {
            $skip++;
        } elseif (!empty($res['ok'])) {
            $ok++;
        } else {
            $fail++;
        }
    }

    return [
        'ok' => $fail === 0,
        'message' => sprintf(
            '%s plantel %s: %d candidatos · %d ok · %d omitidos · %d error',
            $dryRun ? 'Dry-run' : 'Aplicado',
            $slug !== '' ? $slug : (string) $idPlantel,
            count($candidatos),
            $ok,
            $skip,
            $fail
        ),
        'dry_run' => $dryRun,
        'plantel_slug' => $slug,
        'id_plantel' => $idPlantel,
        'total' => count($candidatos),
        'ok_count' => $ok,
        'skip_count' => $skip,
        'fail_count' => $fail,
        'resultados' => $resultados,
    ];
}

/**
 * Vincula Google y/o Moodle existentes a un alumno.
 *
 * @param array{google_email?:string,moodle_ref?:string,username_unificado?:string,sync_moodle_username?:bool} $opts
 * @return array<string, mixed>
 */
function cuenta_digital_vincular_alumno(PDO $pdo, int $idAlumno, int $idPlantel, array $opts): array
{
    if (!function_exists('cuenta_alumno_puede_gestionar') || !cuenta_alumno_puede_gestionar()) {
        return ['ok' => false, 'message' => 'No autorizado'];
    }

    cuenta_digital_ensure_schema($pdo);

    $st = $pdo->prepare(
        'SELECT id_alumno, id_plantel, numero_control, nombres, apellido_paterno, apellido_materno, email, id_usuario, moodle_user_id
         FROM alumnos WHERE id_alumno = ? AND id_plantel = ? LIMIT 1'
    );
    $st->execute([$idAlumno, $idPlantel]);
    $al = $st->fetch(PDO::FETCH_ASSOC);
    if (!$al) {
        return ['ok' => false, 'message' => 'Alumno no encontrado'];
    }

    $msgs = [];
    $detalle = [];

    $googleEmail = strtolower(trim((string) ($opts['google_email'] ?? '')));
    if ($googleEmail !== '') {
        $g = cuenta_digital_google_verificar($googleEmail);
        if (empty($g['ok']) || empty($g['existe'])) {
            return ['ok' => false, 'message' => 'Google: ' . ($g['message'] ?? 'cuenta no encontrada')];
        }
        $pdo->prepare('UPDATE alumnos SET email = ? WHERE id_alumno = ?')->execute([$googleEmail, $idAlumno]);
        $idU = (int) ($al['id_usuario'] ?? 0);
        if ($idU > 0) {
            $pdo->prepare('UPDATE usuarios SET email = ? WHERE id_usuario = ?')->execute([$googleEmail, $idU]);
        }
        $detalle['google'] = ['ok' => true, 'email' => $googleEmail];
        $msgs[] = 'Google vinculado (' . $googleEmail . ')';
    }

    $moodleRef = trim((string) ($opts['moodle_ref'] ?? ''));
    $idMoodle = 0;
    if ($moodleRef !== '') {
        $m = cuenta_digital_moodle_resolver($moodleRef);
        if (empty($m['ok'])) {
            return ['ok' => false, 'message' => 'Moodle: ' . ($m['message'] ?? 'no encontrado')];
        }
        $mu = (array) ($m['user'] ?? []);
        $idMoodle = (int) ($mu['id'] ?? 0);
        if ($idMoodle <= 0) {
            return ['ok' => false, 'message' => 'Moodle sin ID válido'];
        }
        if (function_exists('moodle_user_id_save')) {
            moodle_user_id_save($pdo, $idAlumno, $idMoodle);
        } else {
            $pdo->prepare('UPDATE alumnos SET moodle_user_id = ? WHERE id_alumno = ?')->execute([$idMoodle, $idAlumno]);
        }
        $detalle['moodle'] = [
            'ok' => true,
            'id' => $idMoodle,
            'username' => (string) ($mu['username'] ?? ''),
            'email' => (string) ($mu['email'] ?? ''),
        ];
        $msgs[] = 'Moodle vinculado (#' . $idMoodle . ', user ' . ($mu['username'] ?? '') . ')';
    } else {
        $idMoodle = (int) ($al['moodle_user_id'] ?? 0);
    }

    $usernameUnificado = trim((string) ($opts['username_unificado'] ?? ''));
    $syncMoodle = !empty($opts['sync_moodle_username']);
    if ($usernameUnificado !== '') {
        $idU = (int) ($al['id_usuario'] ?? 0);
        if ($idU <= 0 && function_exists('usuario_crear_cuenta_alumno')) {
            $cre = usuario_crear_cuenta_alumno($pdo, $idAlumno, $idPlantel);
            if (!empty($cre['ok']) || !empty($cre['vinculado'])) {
                $idU = (int) ($cre['id_usuario'] ?? 0);
                $st->execute([$idAlumno, $idPlantel]);
                $al = $st->fetch(PDO::FETCH_ASSOC) ?: $al;
            }
        }
        if ($idU <= 0) {
            return ['ok' => false, 'message' => 'Primero cree la cuenta HAY del alumno'];
        }
        $uni = cuenta_digital_unificar_username($pdo, $idU, $usernameUnificado, $syncMoodle, $idMoodle > 0 ? $idMoodle : null);
        $detalle['unificar'] = $uni;
        if (empty($uni['ok'])) {
            return array_merge($uni, ['detalle' => $detalle]);
        }
        $msgs[] = $uni['message'];
    } elseif ($syncMoodle && $idMoodle > 0) {
        $idU = (int) ($al['id_usuario'] ?? 0);
        if ($idU > 0) {
            $stU = $pdo->prepare('SELECT username FROM usuarios WHERE id_usuario = ? LIMIT 1');
            $stU->execute([$idU]);
            $hayUser = (string) ($stU->fetchColumn() ?: '');
            if ($hayUser !== '' && function_exists('moodle_user_update_fields')) {
                $upd = moodle_user_update_fields($idMoodle, ['username' => $hayUser]);
                $detalle['moodle_sync'] = $upd;
                if (!empty($upd['ok'])) {
                    $msgs[] = 'Moodle username = ' . $hayUser;
                }
            }
        }
    }

    return [
        'ok' => true,
        'message' => $msgs !== [] ? implode(' · ', $msgs) : 'Vinculación completada',
        'detalle' => $detalle,
        'estado' => function_exists('cuenta_alumno_estado')
            ? cuenta_alumno_estado($pdo, $idAlumno, $idPlantel)
            : null,
    ];
}

/**
 * Vincula Google y/o Moodle existentes a un usuario del personal.
 *
 * @param array{google_email?:string,moodle_ref?:string,username_unificado?:string,sync_moodle_username?:bool} $opts
 * @return array<string, mixed>
 */
function cuenta_digital_vincular_staff(PDO $pdo, int $idUsuario, array $opts): array
{
    if (!cuenta_digital_puede_gestionar_staff()) {
        return ['ok' => false, 'message' => 'No autorizado'];
    }

    cuenta_digital_ensure_schema($pdo);

    $st = $pdo->prepare(
        'SELECT id_usuario, nombre, apellido, username, email, moodle_user_id, id_alumno
         FROM usuarios WHERE id_usuario = ? LIMIT 1'
    );
    $st->execute([$idUsuario]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) {
        return ['ok' => false, 'message' => 'Usuario no encontrado'];
    }

    $msgs = [];
    $detalle = [];

    $googleEmail = strtolower(trim((string) ($opts['google_email'] ?? '')));
    if ($googleEmail !== '') {
        $g = cuenta_digital_google_verificar($googleEmail);
        if (empty($g['ok']) || empty($g['existe'])) {
            return ['ok' => false, 'message' => 'Google: ' . ($g['message'] ?? 'cuenta no encontrada')];
        }
        $pdo->prepare('UPDATE usuarios SET email = ? WHERE id_usuario = ?')->execute([$googleEmail, $idUsuario]);
        $detalle['google'] = ['ok' => true, 'email' => $googleEmail];
        $msgs[] = 'Google vinculado (' . $googleEmail . ')';
    }

    $moodleRef = trim((string) ($opts['moodle_ref'] ?? ''));
    $idMoodle = 0;
    if ($moodleRef !== '') {
        $m = cuenta_digital_moodle_resolver($moodleRef);
        if (empty($m['ok'])) {
            return ['ok' => false, 'message' => 'Moodle: ' . ($m['message'] ?? 'no encontrado')];
        }
        $mu = (array) ($m['user'] ?? []);
        $idMoodle = (int) ($mu['id'] ?? 0);
        $pdo->prepare('UPDATE usuarios SET moodle_user_id = ? WHERE id_usuario = ?')->execute([$idMoodle, $idUsuario]);
        $detalle['moodle'] = [
            'ok' => true,
            'id' => $idMoodle,
            'username' => (string) ($mu['username'] ?? ''),
        ];
        $msgs[] = 'Moodle vinculado (#' . $idMoodle . ')';
    } else {
        $idMoodle = (int) ($u['moodle_user_id'] ?? 0);
    }

    $usernameUnificado = trim((string) ($opts['username_unificado'] ?? ''));
    $syncMoodle = !empty($opts['sync_moodle_username']);
    if ($usernameUnificado !== '') {
        $uni = cuenta_digital_unificar_username($pdo, $idUsuario, $usernameUnificado, $syncMoodle, $idMoodle > 0 ? $idMoodle : null);
        $detalle['unificar'] = $uni;
        if (empty($uni['ok'])) {
            return array_merge($uni, ['detalle' => $detalle]);
        }
        $msgs[] = $uni['message'];
    } elseif ($syncMoodle && $idMoodle > 0) {
        $hayUser = cuenta_digital_sanitize_username((string) ($u['username'] ?? ''));
        if ($hayUser !== '' && function_exists('moodle_user_update_fields')) {
            $upd = moodle_user_update_fields($idMoodle, ['username' => $hayUser]);
            $detalle['moodle_sync'] = $upd;
            if (!empty($upd['ok'])) {
                $msgs[] = 'Moodle username = ' . $hayUser;
            }
        }
    }

    return [
        'ok' => true,
        'message' => $msgs !== [] ? implode(' · ', $msgs) : 'Vinculación completada',
        'detalle' => $detalle,
        'estado' => cuenta_digital_estado_staff($pdo, $idUsuario),
    ];
}

/** Estado de cuentas del personal. */
function cuenta_digital_estado_staff(PDO $pdo, int $idUsuario): array
{
    cuenta_digital_ensure_schema($pdo);

    $st = $pdo->prepare(
        'SELECT id_usuario, nombre, apellido, username, email, moodle_user_id, suspendido, rol
         FROM usuarios WHERE id_usuario = ? LIMIT 1'
    );
    $st->execute([$idUsuario]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) {
        return ['ok' => false, 'message' => 'Usuario no encontrado'];
    }

    $email = strtolower(trim((string) ($u['email'] ?? '')));
    $passInicial = function_exists('cuenta_password_inicial') ? cuenta_password_inicial() : 'Cncm*1234';

    $googleCfg = function_exists('google_config_status') ? google_config_status() : ['ok' => false];
    $googleActivo = false;
    $googleMsg = '';
    if (!empty($googleCfg['ok']) && $email !== '') {
        $gEx = google_usuario_existe($email);
        $googleActivo = !empty($gEx['existe']);
        $googleMsg = $googleActivo ? 'Cuenta Google vinculada' : 'Correo en HAY pero no encontrado en Google';
    } elseif (empty($googleCfg['ok'])) {
        $googleMsg = (string) ($googleCfg['message'] ?? 'Google no configurado');
    } else {
        $googleMsg = 'Sin correo institucional en HAY';
    }

    $idMoodle = (int) ($u['moodle_user_id'] ?? 0);
    $moodleUsername = null;
    $moodleEmail = null;
    $moodleMsg = 'Sin Moodle vinculado';
    if ($idMoodle > 0 && function_exists('moodle_user_get_by_id')) {
        $mf = moodle_user_get_by_id($idMoodle);
        if (!empty($mf['ok'])) {
            $mu = (array) ($mf['user'] ?? []);
            $moodleUsername = (string) ($mu['username'] ?? '');
            $moodleEmail = (string) ($mu['email'] ?? '');
            $moodleMsg = 'Moodle #' . $idMoodle;
        } else {
            $moodleMsg = 'ID guardado #' . $idMoodle . ' (API no devolvió datos)';
        }
    } elseif (function_exists('moodle_enabled') && moodle_enabled() && $email !== '') {
        $m = cuenta_digital_moodle_resolver($email);
        if (!empty($m['ok'])) {
            $mu = (array) ($m['user'] ?? []);
            $idMoodle = (int) ($mu['id'] ?? 0);
            $moodleUsername = (string) ($mu['username'] ?? '');
            $moodleMsg = 'Detectado por correo (no vinculado en HAY)';
        }
    }

    return [
        'ok' => true,
        'tipo' => 'staff',
        'id_usuario' => $idUsuario,
        'puede_gestionar' => cuenta_digital_puede_gestionar_staff(),
        'password_inicial' => $passInicial,
        'google' => [
            'configurado' => !empty($googleCfg['ok']),
            'activo' => $googleActivo,
            'email' => $email !== '' ? $email : null,
            'mensaje' => $googleMsg,
        ],
        'hay' => [
            'activo' => true,
            'id_usuario' => $idUsuario,
            'username' => (string) ($u['username'] ?? ''),
            'email' => $email,
            'suspendido' => !empty($u['suspendido']),
            'mensaje' => 'Cuenta portal HAY',
        ],
        'moodle' => [
            'configurado' => function_exists('moodle_enabled') && moodle_enabled(),
            'activo' => $idMoodle > 0,
            'id_moodle' => $idMoodle > 0 ? $idMoodle : null,
            'username' => $moodleUsername,
            'email' => $moodleEmail,
            'mensaje' => $moodleMsg,
            'vinculado_en_hay' => (int) ($u['moodle_user_id'] ?? 0) > 0,
        ],
    ];
}

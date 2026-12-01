<?php
/*
 * Altos del Paracao 2 · API del sistema del sereno
 * Guarda lotes, pagos, gastos y configuración en MySQL (Hostinger) u otra base compatible con PDO.
 * Las tablas se crean solas la primera vez que se usa.
 */
declare(strict_types=1);

// Nunca mostrar errores internos al navegador (podrían revelar rutas o datos de la base)
ini_set('display_errors', '0');
ini_set('log_errors', '1');
set_exception_handler(function (Throwable $e) {
    error_log('[sereno] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json; charset=utf-8'); }
    echo json_encode(['error' => 'Error interno del servidor. Probá de nuevo.']);
    exit;
});

if (!file_exists(__DIR__ . '/config.php')) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'El sistema todavía no está configurado. Entrá a setup.php en esta misma dirección para conectar la base de datos.']);
    exit;
}
require __DIR__ . '/config.php';

const TOTAL_LOTES = 195;
const ESTADOS = ['si', 'no', 'nd'];
/* Estados iniciales de la primera versión (numeración mal leída de la foto), para corregir lotes que nadie editó */
const V1_SI = [3,11,47,50,51,52,53,54,55,57,58,59,60,61,62,67,71,78,85,86,87,88,96,102,103,109,110,112,114,115,125,128,129,130,131,132,136,138,150,153,159,160,161,164,170,173,193,195];
const V1_NO = [7,9,15,69,81,44,45,116,91,93,99,100,101,105,135,140,141,143,145,146,151,154,155,166,167,168,172,174,175,177,178,182,183,184,185,188,189,190,194];
/* Estado inicial según el plano en papel (amarillo = aportan, X = viven y no aportan, resto = sin habitar). */
const INI_SI = [3,11,49,52,53,54,55,56,57,58,59,60,61,62,63,67,71,78,85,86,87,88,96,102,103,109,110,111,112,114,115,125,129,130,131,132,134,136,138,153,159,160,161,164,170,173,193,195];
const INI_NO = [5,9,15,69,81,90,93,94,95,97,98,99,105,44,45,116,135,137,139,140,142,145,146,150,152,154,155,158,167,168,169,47,172,174,175,177,181,182,183,184,187,188,189,190,194];

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

function out($data, int $code = 200): void { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
function fail(string $msg, int $code = 400): void { out(['error' => $msg], $code); }

/* ---------- Tarea programada (cron.php) ---------- */
if (PHP_SAPI === 'cli') { if (defined('SERENO_CRON')) { (($_SERVER['argv'][1] ?? '') === 'cierre') ? cronCierre() : cronRecordatorios(); } exit; }

/* ---------- Sesión ---------- */
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
const INACTIVIDAD = 4 * 3600; // la sesión se cierra sola tras 4 horas sin uso
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('paracao_sess');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
if (isset($_SESSION['user']) && time() - (int)($_SESSION['t'] ?? 0) > INACTIVIDAD) { $_SESSION = []; session_regenerate_id(true); }
$_SESSION['t'] = time();

// Solo pedidos POST hechos por la propia página (protección contra CSRF)
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_REQ'] ?? '') !== '1') fail('Pedido no válido.', 405);
$origen = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origen !== '' && parse_url($origen, PHP_URL_HOST) !== parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) fail('Origen no permitido.', 403);
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 2 * 1024 * 1024) fail('El pedido es demasiado grande.', 413);
$in = json_decode(file_get_contents('php://input', false, null, 0, 2 * 1024 * 1024) ?: '{}', true);
if (!is_array($in)) $in = [];
$a = (string)($_GET['a'] ?? '');

/* ---------- Base de datos ---------- */
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $dsn = defined('DB_DSN') && DB_DSN ? DB_DSN : 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    try {
        $pdo = new PDO($dsn, defined('DB_USER') ? DB_USER : null, defined('DB_PASS') ? DB_PASS : null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (Throwable $e) {
        fail('No se pudo conectar a la base de datos. Revisá config.php.', 500);
    }
    migrate($pdo);
    return $pdo;
}

function migrate(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS lotes (n INT PRIMARY KEY, st VARCHAR(2) NOT NULL DEFAULT 'nd', vecinos TEXT, nota TEXT, actualizado VARCHAR(19))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS pagos (id VARCHAR(24) PRIMARY KEY, lote INT NOT NULL, mes CHAR(7) NOT NULL, fecha DATE NOT NULL, monto DECIMAL(12,2) NOT NULL, nota VARCHAR(255), creado_por VARCHAR(60), creado VARCHAR(19))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS gastos (id VARCHAR(24) PRIMARY KEY, fecha DATE NOT NULL, concepto VARCHAR(255) NOT NULL, cat VARCHAR(60), monto DECIMAL(12,2) NOT NULL, creado_por VARCHAR(60), creado VARCHAR(19))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS config (k VARCHAR(40) PRIMARY KEY, v VARCHAR(255))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS usuarios (usuario VARCHAR(60) PRIMARY KEY, hash VARCHAR(255) NOT NULL, rol VARCHAR(10) NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS cargos (id VARCHAR(24) PRIMARY KEY, lote INT NOT NULL, mes CHAR(7) NOT NULL, monto DECIMAL(12,2) NOT NULL, creado_por VARCHAR(60), creado VARCHAR(19), UNIQUE (lote, mes))");
    try { $pdo->query('SELECT rol FROM lotes LIMIT 1'); } catch (Throwable $e) { $pdo->exec("ALTER TABLE lotes ADD COLUMN rol VARCHAR(10) NOT NULL DEFAULT 'vecino'"); }
    $pdo->exec("CREATE TABLE IF NOT EXISTS envios (id VARCHAR(24) PRIMARY KEY, fecha VARCHAR(19) NOT NULL, lote INT, email VARCHAR(190), tipo VARCHAR(20) NOT NULL, ok INT NOT NULL, detalle VARCHAR(255))");
    try { $pdo->query('SELECT email FROM lotes LIMIT 1'); } catch (Throwable $e) { $pdo->exec('ALTER TABLE lotes ADD COLUMN email VARCHAR(190)'); }
    $pdo->exec("CREATE TABLE IF NOT EXISTS intentos (ip VARCHAR(64) PRIMARY KEY, n INT NOT NULL, desde INT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS auditoria (id VARCHAR(24) PRIMARY KEY, fecha VARCHAR(19) NOT NULL, usuario VARCHAR(60), ip VARCHAR(64), accion VARCHAR(40) NOT NULL, detalle VARCHAR(255))");

    if ((int)$pdo->query('SELECT COUNT(*) FROM lotes')->fetchColumn() === 0) {
        $st = $pdo->prepare('INSERT INTO lotes (n, st, vecinos, nota, actualizado) VALUES (?,?,?,?,?)');
        for ($n = 1; $n <= TOTAL_LOTES; $n++) {
            $st->execute([$n, in_array($n, INI_SI, true) ? 'si' : (in_array($n, INI_NO, true) ? 'no' : 'nd'), '', '', ahora()]);
        }
    }
    // Cuenta corriente: la primera vez, las cuotas que antes se calculaban (desde el mes de inicio) pasan a ser cargos reales
    if ($pdo->query("SELECT v FROM config WHERE k = 'cc_v1'")->fetchColumn() === false) {
        $cq = (float)($pdo->query("SELECT v FROM config WHERE k = 'cuota'")->fetchColumn() ?: 0);
        $ini = (string)($pdo->query("SELECT v FROM config WHERE k = 'inicio'")->fetchColumn() ?: '');
        $c = 0;
        if ($cq > 0 && esMes($ini) && $ini <= date('Y-m') && (int)$pdo->query('SELECT COUNT(*) FROM cargos')->fetchColumn() === 0) {
            $ins = $pdo->prepare('INSERT INTO cargos (id, lote, mes, monto, creado_por, creado) VALUES (?,?,?,?,?,?)');
            $ls = $pdo->query("SELECT n FROM lotes WHERE st = 'si'")->fetchAll(PDO::FETCH_COLUMN);
            for ($m = $ini; $m <= date('Y-m'); $m = addMes($m, 1)) foreach ($ls as $n) { $ins->execute([uid(), (int)$n, $m, $cq, 'migración', ahora()]); $c++; }
        }
        $pdo->prepare('REPLACE INTO config (k, v) VALUES (?,?)')->execute(['cc_v1', date('Y-m-d H:i:s') . " ($c cargos)"]);
    }
    // Plano v2: corrige los estados iniciales que quedaron en el número equivocado, solo en lotes sin pagos y sin editar
    $v = $pdo->query("SELECT v FROM config WHERE k = 'plano_v2'")->fetchColumn();
    if ($v === false) {
        $pag = []; foreach ($pdo->query('SELECT DISTINCT lote FROM pagos') as $r) $pag[(int)$r['lote']] = true;
        $up = $pdo->prepare('UPDATE lotes SET st = ? WHERE n = ? AND st = ?'); $c = 0;
        for ($n = 1; $n <= TOTAL_LOTES; $n++) {
            if (!empty($pag[$n])) continue;
            $viejo = in_array($n, V1_SI, true) ? 'si' : (in_array($n, V1_NO, true) ? 'no' : 'nd');
            $nuevo = in_array($n, INI_SI, true) ? 'si' : (in_array($n, INI_NO, true) ? 'no' : 'nd');
            if ($viejo !== $nuevo) { $up->execute([$nuevo, $n, $viejo]); $c += $up->rowCount(); }
        }
        $pdo->prepare('REPLACE INTO config (k, v) VALUES (?,?)')->execute(['plano_v2', date('Y-m-d H:i:s') . " ($c lotes)"]);
    }
    // Crea los usuarios de tesorería que falten (nunca pisa una clave ya cambiada)
    $admins = defined('ADMINS') ? ADMINS : [];
    if (defined('ADMIN_USER') && defined('ADMIN_PASS')) $admins[ADMIN_USER] = ADMIN_PASS;
    $existe = $pdo->prepare('SELECT COUNT(*) FROM usuarios WHERE LOWER(usuario) = LOWER(?)');
    $alta = $pdo->prepare('INSERT INTO usuarios (usuario, hash, rol) VALUES (?,?,?)');
    foreach ($admins as $usr => $pwd) {
        $existe->execute([$usr]);
        if ((int)$existe->fetchColumn() === 0) $alta->execute([$usr, password_hash((string)$pwd, PASSWORD_DEFAULT), strcasecmp($usr, 'Tesorera') === 0 ? 'tesoreria' : 'admin']);
    }
    $pdo->exec("UPDATE usuarios SET rol = 'tesoreria' WHERE LOWER(usuario) = 'tesorera' AND rol = 'admin'");
}

function ahora(): string { return date('Y-m-d H:i:s'); }
function uid(): string { return bin2hex(random_bytes(8)); }
function esMes($v): bool { return is_string($v) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $v) === 1; }
function esFecha($v): bool { return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && checkdate((int)substr($v,5,2), (int)substr($v,8,2), (int)substr($v,0,4)); }
function esLote($n): bool { return is_numeric($n) && (int)$n >= 1 && (int)$n <= TOTAL_LOTES; }
function addMes(string $m, int $k): string { [$y, $mm] = array_map('intval', explode('-', $m)); $t = $y * 12 + $mm - 1 + $k; return sprintf('%04d-%02d', intdiv($t, 12), $t % 12 + 1); }
function txt($v, int $max): string { return mb_substr(trim((string)$v), 0, $max); }

function ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? '?'), 0, 64); }
function registrar(string $accion, string $detalle = ''): void {
    db()->prepare('INSERT INTO auditoria (id, fecha, usuario, ip, accion, detalle) VALUES (?,?,?,?,?,?)')
        ->execute([uid(), ahora(), yo()['name'] ?? null, ip(), $accion, mb_substr($detalle, 0, 255)]);
}
/* Límite de intentos de ingreso: 8 errores por IP cada 15 minutos */
const MAX_INTENTOS = 8; const VENTANA = 900;
function bloqueado(): bool {
    $st = db()->prepare('SELECT n, desde FROM intentos WHERE ip = ?'); $st->execute([ip()]); $r = $st->fetch();
    return $r && time() - (int)$r['desde'] < VENTANA && (int)$r['n'] >= MAX_INTENTOS;
}
function sumarIntento(): void {
    $st = db()->prepare('SELECT n, desde FROM intentos WHERE ip = ?'); $st->execute([ip()]); $r = $st->fetch();
    $nuevo = !$r || time() - (int)$r['desde'] >= VENTANA;
    db()->prepare('REPLACE INTO intentos (ip, n, desde) VALUES (?,?,?)')->execute([ip(), $nuevo ? 1 : (int)$r['n'] + 1, $nuevo ? time() : (int)$r['desde']]);
}
const ROLES_LOTE = ['vecino', 'tesoreria', 'admin'];
function rolLote(int $n): string { $st = db()->prepare('SELECT rol FROM lotes WHERE n = ?'); $st->execute([$n]); $r = (string)$st->fetchColumn(); return in_array($r, ROLES_LOTE, true) ? $r : 'vecino'; }
function rolSesion(string $rolLote): string { return $rolLote === 'vecino' ? 'consulta' : $rolLote; }
function hashLote(int $n): string { $st = db()->prepare("SELECT hash FROM usuarios WHERE usuario = ? AND rol = 'consulta'"); $st->execute([(string)$n]); return (string)$st->fetchColumn(); }
function claveLoteOk(int $n, string $pwd): bool {
    $h = hashLote($n);
    if ($h !== '') return password_verify($pwd, $h);                 // el lote ya tiene su propia clave
    if (rolLote($n) !== 'vecino') return false;                       // un lote con rol de tesorería o admin nunca entra con la clave inicial
    return hash_equals(strtolower($n . CONSULTA_SUFIJO), strtolower($pwd)); // clave inicial: número + sufijo
}

/* Usuario de la sesión. Para los lotes, el rol se vuelve a leer en cada pedido (si el admin lo cambia, rige al instante). */
function yo(): ?array {
    $u = $_SESSION['user'] ?? null;
    if ($u && !empty($u['lote']) && PHP_SAPI !== 'cli') {
        $r = rolSesion(rolLote((int)$u['lote']));
        if ($r !== $u['rol']) { $u['rol'] = $r; $_SESSION['user'] = $u; }
    }
    return $u;
}
function esEquipo(?array $u): bool { return $u && in_array($u['rol'], ['admin', 'tesoreria'], true); }
/* Tesorería y administración: cargar pagos, gastos, lotes, cuota y recordatorios */
function soloEquipo(): void { $u = yo(); if (!$u) fail('Tenés que ingresar.', 401); if (!esEquipo($u)) fail('Solo la tesorería puede hacer cambios.', 403); }
/* Solo administración: configuración de correo, registros, actividad y respaldos */
function soloAdmin(): void { $u = yo(); if (!$u) fail('Tenés que ingresar.', 401); if ($u['rol'] !== 'admin') fail('Solo el administrador puede hacer esto.', 403); }

/* ---------- Correo ---------- */
function cfgGet(string $k, string $def = ''): string { $st = db()->prepare('SELECT v FROM config WHERE k = ?'); $st->execute([$k]); $v = $st->fetchColumn(); return $v === false ? $def : (string)$v; }
function cfgSet(string $k, string $v): void { db()->prepare('REPLACE INTO config (k, v) VALUES (?,?)')->execute([$k, $v]); }
function esCorreo($v): bool { return is_string($v) && strlen($v) <= 190 && !preg_match('/[\r\n]/', $v) && filter_var($v, FILTER_VALIDATE_EMAIL) !== false; }
function remitente(): string { $r = cfgGet('remitente'); return esCorreo($r) ? $r : 'sereno@lnx.com.ar'; }
function plata(float $n): string { return ($n < 0 ? '-' : '') . '$' . number_format(abs($n), 0, ',', '.'); }
function nombreMes(string $m): string { $n = ['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre']; return $n[(int)substr($m, 5, 2) - 1] . ' ' . substr($m, 0, 4); }
function saludo(string $vecinos): string { $p = trim(explode("\n", trim($vecinos))[0]); return $p !== '' ? $p : 'vecino/a'; }
function urlSitio(): string { return cfgGet('url', ''); }

/* ---- Gmail: la contraseña de aplicación se guarda cifrada con una clave derivada de config.php ---- */
function claveCifrado(): string { return hash('sha256', 'sereno|' . (defined('DB_PASS') ? DB_PASS : '') . '|' . (defined('DB_NAME') ? DB_NAME : '') . '|' . __DIR__, true); }
function cifrar(string $t): string { $iv = random_bytes(12); $c = openssl_encrypt($t, 'aes-256-gcm', claveCifrado(), OPENSSL_RAW_DATA, $iv, $tag); return base64_encode($iv . $tag . $c); }
function descifrar(string $b): string { $r = base64_decode($b, true); if ($r === false || strlen($r) < 29) return ''; $p = openssl_decrypt(substr($r, 28), 'aes-256-gcm', claveCifrado(), OPENSSL_RAW_DATA, substr($r, 0, 12), substr($r, 12, 16)); return $p === false ? '' : $p; }
function gmailUsuario(): string { $u = cfgGet('gmail_usuario'); return esCorreo($u) ? $u : ''; }
function gmailClave(): string { $c = cfgGet('gmail_clave'); return $c === '' ? '' : descifrar($c); }

/* Cliente SMTP mínimo (Gmail: SSL 465, con respaldo STARTTLS 587). Devuelve '' si salió bien o el error. */
function smtpEnviar(string $user, string $pass, string $to, string $mensaje): string {
    $host = defined('SMTP_HOST') ? SMTP_HOST : 'smtp.gmail.com';
    $intentos = defined('SMTP_PORT') ? [[defined('SMTP_MODO') ? SMTP_MODO : 'ssl', SMTP_PORT]] : [['ssl', 465], ['tls', 587]];
    $err = 'No se pudo conectar con el servidor de correo.';
    foreach ($intentos as [$modo, $port]) {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
        $fp = @stream_socket_client(($modo === 'ssl' ? 'ssl://' : 'tcp://') . "$host:$port", $en, $es, 15, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) { $err = "No se pudo conectar a $host:$port."; continue; }
        stream_set_timeout($fp, 20);
        $leer = function () use ($fp): string { $r = ''; while (($l = fgets($fp, 1024)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $r; };
        $cmd = function (string $c, string $espera) use ($fp, $leer): bool { if ($c !== '') fwrite($fp, $c . "\r\n"); $r = $leer(); return strncmp($r, $espera, 3) === 0; };
        $paso = 'saludo';
        $ok = $cmd('', '220');
        if ($ok) { $paso = 'EHLO'; $ok = $cmd('EHLO sereno.local', '250'); }
        if ($ok && $modo === 'tls') {
            $paso = 'STARTTLS'; $ok = $cmd('STARTTLS', '220') && stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) && $cmd('EHLO sereno.local', '250');
        }
        if ($ok) { $paso = 'usuario o contraseña de aplicación de Gmail'; $ok = $cmd('AUTH LOGIN', '334') && $cmd(base64_encode($user), '334') && $cmd(base64_encode($pass), '235'); }
        if ($ok) { $paso = 'remitente'; $ok = $cmd("MAIL FROM:<$user>", '250'); }
        if ($ok) { $paso = 'destinatario'; $ok = $cmd("RCPT TO:<$to>", '250'); }
        if ($ok) { $paso = 'envío'; $ok = $cmd('DATA', '354') && $cmd(preg_replace('/^\./m', '..', $mensaje) . "\r\n.", '250'); }
        @fwrite($fp, "QUIT\r\n"); fclose($fp);
        return $ok ? '' : "Falló en el paso: $paso.";
    }
    return $err;
}

function enviarCorreo(string $to, string $asunto, string $texto, string $tipo, int $lote = 0, ?string &$error = null, ?string $html = null): bool {
    if (!esCorreo($to)) { $error = 'Correo no válido.'; return false; }
    $texto .= "\n\n--\nTesorería Altos del Paracao 2\n";
    $limite = 'b' . uid();
    $cuerpoTxt = rtrim(chunk_split(base64_encode(str_replace("\n", "\r\n", str_replace("\r\n", "\n", $texto))), 76, "\r\n"));
    $tipoCont = $html === null ? "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64" : "Content-Type: multipart/alternative; boundary=\"$limite\"";
    $cuerpo = $html === null ? $cuerpoTxt
        : "--$limite\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n$cuerpoTxt\r\n"
        . "--$limite\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . rtrim(chunk_split(base64_encode($html), 76, "\r\n")) . "\r\n--$limite--";
    $nombre = '=?UTF-8?B?' . base64_encode('Tesorería Altos del Paracao 2') . '?=';
    $asuntoEnc = mb_encode_mimeheader($asunto, 'UTF-8', 'B');
    $gu = gmailUsuario(); $gp = $gu ? gmailClave() : '';
    if ($gu && $gp) {
        $host = preg_replace('/[^a-z0-9.-]/i', '', substr(strrchr($gu, '@'), 1));
        $msg = "Date: " . date('r') . "\r\nFrom: $nombre <$gu>\r\nTo: <$to>\r\nReply-To: $gu\r\nSubject: $asuntoEnc\r\n"
             . "Message-ID: <" . uid() . "@$host>\r\nMIME-Version: 1.0\r\n$tipoCont\r\n\r\n" . $cuerpo;
        $error = smtpEnviar($gu, $gp, $to, $msg);
        $ok = $error === '';
    } else {
        $from = remitente();
        $hd = "From: $nombre <$from>\r\nReply-To: $from\r\nMIME-Version: 1.0\r\n$tipoCont\r\n";
        $ok = @mail($to, $asuntoEnc, $cuerpo, $hd, '-f' . $from);
        $error = $ok ? '' : 'El hosting no pudo enviar el correo (configurá Gmail).';
    }
    db()->prepare('INSERT INTO envios (id, fecha, lote, email, tipo, ok, detalle) VALUES (?,?,?,?,?,?,?)')
        ->execute([uid(), ahora(), $lote ?: null, $to, $tipo, $ok ? 1 : 0, mb_substr($ok ? $asunto : $error, 0, 255)]);
    return $ok;
}

/* Cuenta corriente: cargos (cuotas generadas) menos pagos. Devuelve por lote: meses con cuota sin pago y saldo. */
function cuentas(?string $hasta = null): array {
    $hasta = $hasta ?? '9999-12';
    $c = []; $st = db()->prepare('SELECT lote, mes, monto FROM cargos WHERE mes <= ? ORDER BY mes'); $st->execute([$hasta]);
    foreach ($st as $r) { $n = (int)$r['lote']; $c[$n]['cargos'][$r['mes']] = ($c[$n]['cargos'][$r['mes']] ?? 0) + (float)$r['monto']; }
    $st = db()->prepare('SELECT lote, mes, monto FROM pagos WHERE mes <= ?'); $st->execute([$hasta]);
    foreach ($st as $r) { $n = (int)$r['lote']; $c[$n]['pagos'][$r['mes']] = true; $c[$n]['pagado'] = ($c[$n]['pagado'] ?? 0) + (float)$r['monto']; }
    $out = [];
    foreach ($c as $n => $x) {
        $cargado = array_sum($x['cargos'] ?? []);
        $adeuda = array_values(array_filter(array_keys($x['cargos'] ?? []), fn($m) => empty($x['pagos'][$m])));
        $det = []; foreach ($adeuda as $m) $det[$m] = $x['cargos'][$m];
        $out[$n] = ['cargado' => $cargado, 'pagado' => $x['pagado'] ?? 0, 'saldo' => ($x['pagado'] ?? 0) - $cargado, 'meses' => $adeuda, 'detalle' => $det];
    }
    return $out;
}
/* Lotes que aportan y deben (saldo negativo), con su correo */
function deudores(): array {
    $cc = cuentas(); $out = [];
    foreach (db()->query("SELECT n, vecinos, email FROM lotes WHERE st = 'si' ORDER BY n") as $r) {
        $x = $cc[(int)$r['n']] ?? null;
        if ($x && $x['saldo'] < 0) $out[] = ['lote' => (int)$r['n'], 'vecinos' => (string)$r['vecinos'], 'email' => (string)$r['email'], 'meses' => $x['meses'] ?: [], 'detalle' => $x['detalle'], 'monto' => -$x['saldo']];
    }
    return $out;
}
function textoRecordatorio(array $d): string {
    $k = count($d['meses']);
    return "Hola " . saludo($d['vecinos']) . ":\n\n"
        . "Te escribimos de la tesorería del barrio Altos del Paracao 2 por el aporte al sereno del lote {$d['lote']}.\n\n"
        . ($k ? "Según nuestros registros " . ($k === 1 ? 'queda pendiente 1 mes' : "quedan pendientes $k meses") . ": " . implode(', ', array_map('nombreMes', $d['meses'])) . ".\n" : "Según nuestros registros tenés saldo pendiente.\n")
        . "Total pendiente: " . plata($d['monto']) . " (cuota mensual " . plata((float)cfgGet('cuota', '0')) . ").\n\n"
        . "Si ya pagaste, respondé este correo y lo corregimos.\n"
        . "\n¡Gracias por cuidar el barrio!";
}
function recienteEnviado(int $lote, int $dias): bool {
    $st = db()->prepare("SELECT COUNT(*) FROM envios WHERE lote = ? AND tipo IN ('recordatorio','automatico') AND ok = 1 AND fecha >= ?");
    $st->execute([$lote, date('Y-m-d H:i:s', time() - $dias * 86400)]);
    return (int)$st->fetchColumn() > 0;
}
function cronRecordatorios(): void {
    $dia = (int)cfgGet('dia_auto', '0');
    if ($dia < 1 || (int)date('j') < $dia || cfgGet('ultimo_auto') === date('Y-m')) return;
    $n = 0;
    foreach (deudores() as $d) {
        if (!esCorreo($d['email']) || recienteEnviado($d['lote'], 20)) continue;
        [$html, $txt] = correoRecordatorio($d);
        if (enviarCorreo($d['email'], "Recordatorio: aporte al sereno · lote {$d['lote']}", $txt, 'automatico', $d['lote'], $e, $html)) $n++;
        usleep(300000);
    }
    cfgSet('ultimo_auto', date('Y-m'));
    registrar('recordatorio_auto', "$n correos enviados");
}

/* ---------- Correos con diseño (sin links): tarjetas HTML + texto plano ---------- */
function h(string $t): string { return htmlspecialchars($t, ENT_QUOTES, 'UTF-8'); }
function pagoAlias(): string { return cfgGet('pago_alias', 'ALTOSDELPARACAO.2'); }
function pagoTitular(): string { return cfgGet('pago_titular', 'PAMELA ANAHÍ CADOPPI'); }
function pagoWhatsapp(): string { return cfgGet('pago_whatsapp', '351-2560644'); }
/* Link de WhatsApp (wa.me) con el mensaje ya escrito. Número argentino: 549 + característica + número */
function linkWhatsapp(int $lote): string {
    $d = preg_replace('/\D/', '', pagoWhatsapp());
    if ($d === '') return '';
    $d = ltrim($d, '0');
    if (strlen($d) === 10) $d = '549' . $d; elseif (strlen($d) === 12 && strpos($d, '54') === 0) $d = '549' . substr($d, 2);
    return 'https://wa.me/' . $d . '?text=' . rawurlencode("Hola, te envío el comprobante de pago del sereno del lote $lote.");
}
function tarjetaPago(int $lote = 0): string {
    if (pagoAlias() === '') return '';
    return '<div style="border:2px dashed #7fc08f;border-radius:14px;padding:16px;margin-top:16px;background:#fbfdf9">'
        . '<div style="font-size:13px;color:#5d7a6b;letter-spacing:.3px">PARA PAGAR POR TRANSFERENCIA</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:15px;margin-top:8px">'
        . '<tr><td style="padding:4px 0;color:#5d7a6b;width:90px">Alias</td><td style="padding:4px 0;font-size:20px;font-weight:bold;letter-spacing:.5px">' . h(pagoAlias()) . '</td></tr>'
        . (pagoTitular() !== '' ? '<tr><td style="padding:4px 0;color:#5d7a6b">Titular</td><td style="padding:4px 0;font-weight:bold">' . h(pagoTitular()) . '</td></tr>' : '')
        . '</table>'
        . (linkWhatsapp($lote) !== ''
            ? '<div style="margin-top:14px"><a href="' . h(linkWhatsapp($lote)) . '" style="display:inline-block;background:#25a244;color:#ffffff;text-decoration:none;font-weight:bold;font-size:15px;padding:12px 18px;border-radius:12px">Enviar comprobante por WhatsApp</a>'
              . '<div style="font-size:13px;color:#5d7a6b;margin-top:6px">Al ' . h(pagoWhatsapp()) . '. Se abre WhatsApp con el mensaje listo para enviar.</div></div>'
            : '<div style="font-size:13px;color:#5d7a6b;margin-top:8px">Cuando transfieras, respondé este correo con el comprobante.</div>')
        . '</div>';
}
function textoPago(int $lote = 0): string { return pagoAlias() === '' ? '' : "\nPara pagar por transferencia:\nAlias: " . pagoAlias() . (pagoTitular() !== '' ? "\nTitular: " . pagoTitular() : '') . "\n" . (linkWhatsapp($lote) !== '' ? "Enviá el comprobante por WhatsApp al " . pagoWhatsapp() . ": " . linkWhatsapp($lote) . "\n" : ''); }
function cuotaActual(): float { return (float)cfgGet('cuota', '0'); }
function saldoInicial(): ?array { $v = json_decode(cfgGet('saldo_inicial', ''), true); return is_array($v) && esFecha($v['fecha'] ?? '') ? ['monto' => (float)$v['monto'], 'fecha' => $v['fecha'], 'por' => (string)($v['por'] ?? '')] : null; }

/* Situación de un lote al cierre del mes $m según su cuenta corriente */
function situacionLote(int $n, string $m): array {
    $x = cuentas($m)[$n] ?? ['saldo' => 0, 'meses' => [], 'detalle' => []];
    return ['meses' => $x['saldo'] < 0 ? $x['meses'] : [], 'detalle' => $x['saldo'] < 0 ? $x['detalle'] : [], 'monto' => max(0, -$x['saldo'])];
}
/* Números del barrio para el mes $m */
function balanceMes(string $m): array {
    $q = fn(string $sql, array $p) => (function () use ($sql, $p) { $st = db()->prepare($sql); $st->execute($p); return (float)$st->fetchColumn(); })();
    $desde = "$m-01"; $hasta = date('Y-m-t', strtotime($desde));
    $ing = $q('SELECT COALESCE(SUM(monto),0) FROM pagos WHERE fecha BETWEEN ? AND ?', [$desde, $hasta]);
    $gas = $q('SELECT COALESCE(SUM(monto),0) FROM gastos WHERE fecha BETWEEN ? AND ?', [$desde, $hasta]);
    $si = saldoInicial();
    $caja = ($si && $si['fecha'] <= $hasta ? $si['monto'] : 0) + $q('SELECT COALESCE(SUM(monto),0) FROM pagos WHERE fecha <= ?', [$hasta]) - $q('SELECT COALESCE(SUM(monto),0) FROM gastos WHERE fecha <= ?', [$hasta]);
    $cats = []; $st = db()->prepare('SELECT cat, SUM(monto) t FROM gastos WHERE fecha BETWEEN ? AND ? GROUP BY cat ORDER BY t DESC'); $st->execute([$desde, $hasta]);
    foreach ($st as $r) $cats[] = [(string)$r['cat'], (float)$r['t']];
    $ap = (int)db()->query("SELECT COUNT(*) FROM lotes WHERE st = 'si'")->fetchColumn();
    $hab = (int)db()->query("SELECT COUNT(*) FROM lotes WHERE st IN ('si','no')")->fetchColumn();
    $st = db()->prepare('SELECT COUNT(DISTINCT lote) FROM pagos WHERE mes = ?'); $st->execute([$m]); $pagaron = (int)$st->fetchColumn();
    $st = db()->prepare('SELECT COUNT(*) FROM cargos WHERE mes = ?'); $st->execute([$m]); $conCuota = (int)$st->fetchColumn(); if ($conCuota) $ap = $conCuota;
    return compact('ing', 'gas', 'caja', 'cats', 'ap', 'hab', 'pagaron') + ['res' => $ing - $gas];
}

function plantilla(string $titulo, string $sub, string $cuerpo): string {
    return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"></head>'
        . '<body style="margin:0;padding:0;background:#eef6ef;font-family:Arial,Helvetica,sans-serif;color:#1e3a2f">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef6ef"><tr><td align="center" style="padding:24px 12px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fbfdf9;border:1px solid #c7dccb;border-radius:18px;overflow:hidden">'
        . '<tr><td style="background:#2f6b4f;padding:22px 26px;color:#ffffff">'
        . '<div style="font-size:13px;letter-spacing:.5px;opacity:.85">ALTOS DEL PARACAO 2 · SERENO</div>'
        . '<div style="font-size:24px;font-weight:bold;margin-top:4px">' . h($titulo) . '</div>'
        . ($sub !== '' ? '<div style="font-size:14px;opacity:.9;margin-top:2px">' . h($sub) . '</div>' : '')
        . '</td></tr><tr><td style="padding:22px 26px">' . $cuerpo . '</td></tr>'
        . '<tr><td style="padding:14px 26px 22px;font-size:12px;color:#5d7a6b;border-top:1px solid #dcebdf">Tesorería Altos del Paracao 2 · Si tenés dudas o ya pagaste, respondé este correo.</td></tr>'
        . '</table></td></tr></table></body></html>';
}
function tarjetaDeuda(int $n, array $s): string {
    if ($s['monto'] <= 0) return '<div style="background:#e3f2e6;border-radius:14px;padding:18px;text-align:center">'
        . '<div style="font-size:14px;color:#5d7a6b">Lote ' . $n . '</div><div style="font-size:26px;font-weight:bold;color:#2f7d4f;margin-top:4px">✓ Estás al día</div>'
        . '<div style="font-size:14px;color:#5d7a6b;margin-top:4px">¡Gracias por cuidar el barrio!</div></div>';
    $filas = ''; $det = $s['detalle'] ?? []; $suma = 0.0;
    $fila = fn($l, $v) => '<tr><td style="padding:7px 0;border-bottom:1px dashed #eeb0a8">' . h($l) . '</td><td align="right" style="padding:7px 0;border-bottom:1px dashed #eeb0a8">' . h(plata($v)) . '</td></tr>';
    foreach ($s['meses'] as $i => $m) { $v = (float)($det[$m] ?? cuotaActual()); $suma += $v; if ($i < 12) $filas .= $fila('Cuota ' . nombreMes($m), $v); }
    if (count($s['meses']) > 12) $filas .= '<tr><td colspan="2" style="padding:7px 0;color:#5d7a6b">y ' . (count($s['meses']) - 12) . ' meses más (incluidos en el total)</td></tr>';
    $dif = round($s['monto'] - $suma, 2);
    if ($dif > 0) $filas .= $fila('Saldo de meses pagados en parte', $dif);
    if ($dif < 0) $filas .= $fila('Pagos a cuenta', $dif);
    return '<div style="background:#fbdcd8;border-radius:14px;padding:18px">'
        . '<div style="font-size:14px;color:#7a4440">Lote ' . $n . ' · ' . count($s['meses']) . (count($s['meses']) === 1 ? ' mes pendiente' : ' meses pendientes') . '</div>'
        . '<div style="font-size:30px;font-weight:bold;color:#b94a40;margin:4px 0 10px">' . h(plata($s['monto'])) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;color:#1e3a2f">' . $filas
        . '<tr><td style="padding:9px 0 0;font-weight:bold">Total a pagar</td><td align="right" style="padding:9px 0 0;font-weight:bold">' . h(plata($s['monto'])) . '</td></tr></table></div>';
}
function tarjetaBalance(string $m, array $b): string {
    $celda = fn($l, $v, $c = '#1e3a2f') => '<td width="50%" style="padding:6px"><div style="background:#e3f2e6;border-radius:12px;padding:12px"><div style="font-size:12px;color:#5d7a6b">' . h($l) . '</div><div style="font-size:20px;font-weight:bold;color:' . $c . '">' . h($v) . '</div></div></td>';
    $cats = '';
    foreach ($b['cats'] as [$c, $t]) $cats .= '<tr><td style="padding:5px 0;border-bottom:1px solid #dcebdf">' . h($c) . '</td><td align="right" style="padding:5px 0;border-bottom:1px solid #dcebdf">' . h(plata($t)) . '</td></tr>';
    $pct = $b['ap'] ? round($b['pagaron'] / $b['ap'] * 100) : 0;
    return '<div style="font-size:16px;font-weight:bold;margin:22px 0 6px">Cómo cerró el barrio en ' . h(nombreMes($m)) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>' . $celda('Ingresos', plata($b['ing'])) . $celda('Gastos', plata($b['gas'])) . '</tr><tr>'
        . $celda('Resultado del mes', plata($b['res']), $b['res'] < 0 ? '#b94a40' : '#2f7d4f') . $celda('Saldo en caja', plata($b['caja'])) . '</tr></table>'
        . '<div style="font-size:14px;color:#5d7a6b;margin:10px 0 4px">Pagaron ' . $b['pagaron'] . ' de ' . $b['ap'] . ' casas que aportan</div>'
        . '<div style="background:#dcebdf;border-radius:6px;height:10px"><div style="background:#7fc08f;border-radius:6px;height:10px;width:' . min(100, $pct) . '%"></div></div>'
        . ($cats ? '<div style="font-size:14px;font-weight:bold;margin:16px 0 4px">En qué se gastó</div><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px">' . $cats . '</table>' : '');
}
function correoCierre(int $n, string $vecinos, string $m): array {
    $s = situacionLote($n, $m); $b = balanceMes($m);
    $html = plantilla('Cierre de ' . nombreMes($m), 'Resumen del mes y tu cuenta',
        '<p style="margin:0 0 14px;font-size:15px">Hola ' . h(saludo($vecinos)) . ', te compartimos el cierre del mes del aporte al sereno.</p>' . tarjetaDeuda($n, $s) . ($s['monto'] > 0 ? tarjetaPago($n) : '') . tarjetaBalance($m, $b));
    $txt = "Hola " . saludo($vecinos) . ":\n\nCierre de " . nombreMes($m) . " · Lote $n\n"
        . ($s['meses'] ? "Pendiente: " . plata($s['monto']) . " (" . implode(', ', array_map('nombreMes', $s['meses'])) . ")\n" : "Estás al día. ¡Gracias!\n")
        . "\nEl barrio en " . nombreMes($m) . ": ingresos " . plata($b['ing']) . ", gastos " . plata($b['gas']) . ", saldo en caja " . plata($b['caja']) . ".\n"
        . "Pagaron {$b['pagaron']} de {$b['ap']} casas que aportan." . ($s['monto'] > 0 ? "\n" . textoPago($n) : '');
    return [$html, $txt];
}
function correoRecordatorio(array $d): array {
    $s = ['meses' => $d['meses'], 'detalle' => $d['detalle'] ?? [], 'monto' => $d['monto']];
    $html = plantilla('Recordatorio de aporte', 'Lote ' . $d['lote'],
        '<p style="margin:0 0 14px;font-size:15px">Hola ' . h(saludo($d['vecinos'])) . ', según nuestros registros tenés meses pendientes del aporte al sereno.</p>' . tarjetaDeuda($d['lote'], $s)
        . tarjetaPago($d['lote'])
        . '<p style="margin:16px 0 0;font-size:14px;color:#5d7a6b">Si ya pagaste, respondé este correo y lo corregimos.</p>');
    return [$html, textoRecordatorio($d) . "\n" . textoPago($d['lote'])];
}
function correoRecibo(int $n, string $vecinos, array $meses, float $total, string $fecha): array {
    $filas = ''; foreach ($meses as $m) $filas .= '<tr><td style="padding:6px 0;border-bottom:1px dashed #7fc08f">' . h(ucfirst(nombreMes($m))) . '</td><td align="right" style="padding:6px 0;border-bottom:1px dashed #7fc08f">✓ pagado</td></tr>';
    $html = plantilla('¡Recibimos tu pago!', 'Lote ' . $n,
        '<p style="margin:0 0 14px;font-size:15px">Hola ' . h(saludo($vecinos)) . ', registramos tu pago del aporte al sereno. ¡Gracias!</p>'
        . '<div style="background:#e3f2e6;border-radius:14px;padding:18px"><div style="font-size:14px;color:#5d7a6b">Total pagado · ' . h(date('d/m/Y', strtotime($fecha))) . '</div>'
        . '<div style="font-size:30px;font-weight:bold;color:#2f7d4f;margin:4px 0 10px">' . h(plata($total)) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px">' . $filas . '</table></div>');
    $txt = "Hola " . saludo($vecinos) . ":\n\nRegistramos tu pago del aporte al sereno del lote $n.\n\nMeses: " . implode(', ', array_map('nombreMes', $meses)) . "\nTotal: " . plata($total) . "\nFecha de cobro: " . date('d/m/Y', strtotime($fecha)) . "\n\n¡Gracias!";
    return [$html, $txt];
}
/* Aportantes con correo (los únicos que reciben cierres) */
function aportantesConCorreo(): array {
    return array_values(array_filter(db()->query("SELECT n, vecinos, email FROM lotes WHERE st = 'si' ORDER BY n")->fetchAll(), fn($r) => esCorreo((string)$r['email'])));
}
function enviarCierre(string $m, string $tipo): array {
    $ok = 0; $mal = 0;
    foreach (aportantesConCorreo() as $r) {
        [$html, $txt] = correoCierre((int)$r['n'], (string)$r['vecinos'], $m);
        enviarCorreo((string)$r['email'], 'Cierre de ' . nombreMes($m) . ' · lote ' . $r['n'], $txt, $tipo, (int)$r['n'], $e, $html) ? $ok++ : $mal++;
        usleep(250000);
    }
    return [$ok, $mal];
}
function cronCierre(): void {
    if (cfgGet('cierre_on', '1') !== '1' || date('j') !== date('t') || cfgGet('ultimo_cierre') === date('Y-m')) return;
    [$ok, $mal] = enviarCierre(date('Y-m'), 'cierre');
    cfgSet('ultimo_cierre', date('Y-m'));
    registrar('cierre_auto', nombreMes(date('Y-m')) . ": $ok enviados" . ($mal ? ", $mal fallidos" : ''));
}

/* ---------- Estado completo (filtrado según el usuario) ---------- */
function estado(array $u): array {
    $pdo = db();
    $lotes = [];
    $conClave = []; foreach ($pdo->query("SELECT usuario FROM usuarios WHERE rol = 'consulta'") as $r) $conClave[(int)$r['usuario']] = true;
    foreach ($pdo->query('SELECT n, st, vecinos, nota, email, rol FROM lotes ORDER BY n') as $r) {
        $propio = esEquipo($u) || (int)$r['n'] === (int)$u['lote'];
        $lotes[(int)$r['n']] = ['st' => $r['st'], 'vecinos' => (string)$r['vecinos'], 'nota' => $propio ? (string)$r['nota'] : '', 'email' => $propio ? (string)$r['email'] : ''];
        if ($u['rol'] === 'admin') $lotes[(int)$r['n']] += ['rol' => in_array($r['rol'], ROLES_LOTE, true) ? $r['rol'] : 'vecino', 'clave' => !empty($conClave[(int)$r['n']])];
    }
    $cargos = [];
    foreach ($pdo->query('SELECT lote, mes, monto FROM cargos ORDER BY mes, lote') as $r)
        if (esEquipo($u) || (int)$r['lote'] === (int)$u['lote']) $cargos[] = ['lote' => (int)$r['lote'], 'mes' => $r['mes'], 'monto' => (float)$r['monto']];
    $pagos = [];
    foreach ($pdo->query('SELECT id, lote, mes, fecha, monto, nota FROM pagos ORDER BY fecha, lote') as $r) {
        $propio = esEquipo($u) || (int)$r['lote'] === (int)$u['lote'];
        $pagos[] = $propio
            ? ['id' => $r['id'], 'lote' => (int)$r['lote'], 'mes' => $r['mes'], 'fecha' => $r['fecha'], 'monto' => (float)$r['monto'], 'nota' => (string)$r['nota']]
            : ['id' => '', 'lote' => null, 'mes' => $r['mes'], 'fecha' => $r['fecha'], 'monto' => (float)$r['monto'], 'nota' => ''];
    }
    $gastos = [];
    foreach ($pdo->query('SELECT id, fecha, concepto, cat, monto FROM gastos ORDER BY fecha') as $r) {
        $gastos[] = ['id' => esEquipo($u) ? $r['id'] : '', 'fecha' => $r['fecha'], 'concepto' => $r['concepto'], 'cat' => (string)$r['cat'], 'monto' => (float)$r['monto']];
    }
    $cfg = ['cuota' => 0, 'inicio' => date('Y-m')];
    foreach ($pdo->query('SELECT k, v FROM config') as $r) {
        if ($r['k'] === 'cuota') $cfg['cuota'] = (float)$r['v'];
        if ($r['k'] === 'inicio' && esMes($r['v'])) $cfg['inicio'] = $r['v'];
    }
    if (esEquipo($u)) $cfg += ['con_correo' => count(aportantesConCorreo()), 'gmail_ok' => gmailUsuario() !== '' && cfgGet('gmail_clave') !== ''];
    if ($u['rol'] === 'admin') $cfg += ['gmail_usuario' => gmailUsuario(), 'gmail_ok' => gmailUsuario() !== '' && cfgGet('gmail_clave') !== '', 'remitente' => remitente(), 'dia_auto' => (int)cfgGet('dia_auto', '0'), 'aviso_pago' => cfgGet('aviso_pago', '1') === '1', 'ultimo_auto' => cfgGet('ultimo_auto'), 'cierre_on' => cfgGet('cierre_on', '1') === '1', 'pago_alias' => pagoAlias(), 'pago_titular' => pagoTitular(), 'pago_whatsapp' => pagoWhatsapp(), 'ultimo_cierre' => cfgGet('ultimo_cierre'), 'con_correo' => count(aportantesConCorreo())];
    $cfg['saldo_inicial'] = saldoInicial();
    return ['lotes' => $lotes, 'pagos' => $pagos, 'gastos' => $gastos, 'cargos' => $cargos, 'cfg' => $cfg];
}

/* ---------- Acciones ---------- */
switch ($a) {
    case 'me':
        out(['user' => yo()]);

    case 'login':
        $usr = trim((string)($in['u'] ?? ''));
        $pwd = (string)($in['p'] ?? '');
        if (bloqueado()) fail('Demasiados intentos fallidos. Esperá 15 minutos y probá de nuevo.', 429);
        if (mb_strlen($usr) > 60 || strlen($pwd) > 200) fail('Usuario o clave incorrectos.', 401);
        $user = null;
        if (ctype_digit($usr) && esLote($usr)) {
            if (claveLoteOk((int)$usr, $pwd)) $user = ['name' => 'Lote ' . (int)$usr, 'rol' => rolSesion(rolLote((int)$usr)), 'lote' => (int)$usr];
        } else {
            foreach (db()->query("SELECT usuario, hash, rol FROM usuarios WHERE rol IN ('admin','tesoreria')") as $r) {
                if (strcasecmp($r['usuario'], $usr) === 0 && password_verify($pwd, $r['hash'])) {
                    $user = ['name' => $r['usuario'], 'rol' => $r['rol'], 'lote' => null];
                }
            }
        }
        if (!$user) { sumarIntento(); registrar('ingreso_fallido', mb_substr($usr, 0, 60)); usleep(700000); fail('Usuario o clave incorrectos.', 401); }
        db()->prepare('DELETE FROM intentos WHERE ip = ?')->execute([ip()]);
        session_regenerate_id(true);
        $_SESSION = ['user' => $user, 't' => time()];
        if (esEquipo($user)) {
            registrar('ingreso');
            $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
            if (preg_match('/^[a-z0-9.-]+(:\d+)?$/i', $_SERVER['HTTP_HOST'] ?? '')) cfgSet('url', ($GLOBALS['https'] ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . $dir . '/');
        }
        out(['user' => $user]);

    case 'logout':
        if (yo()) registrar('salida');
        $_SESSION = [];
        session_destroy();
        out(['ok' => true]);

    case 'state':
        $u = yo(); if (!$u) fail('Tenés que ingresar.', 401);
        out(estado($u));

    case 'lote_save':
        soloEquipo();
        if (!esLote($in['n'] ?? null) || !in_array($in['st'] ?? '', ESTADOS, true)) fail('Datos del lote no válidos.');
        $mail = trim((string)($in['email'] ?? ''));
        if ($mail !== '' && !esCorreo($mail)) fail('El correo no es válido.');
        $n = (int)$in['n'];
        db()->prepare('UPDATE lotes SET st = ?, vecinos = ?, nota = ?, email = ?, actualizado = ? WHERE n = ?')
            ->execute([$in['st'], txt($in['vecinos'] ?? '', 2000), txt($in['nota'] ?? '', 500), $mail, ahora(), $n]);
        registrar('lote_editado', "Lote $n → " . $in['st']);
        // Rol del lote y clave propia: solo el administrador
        if (yo()['rol'] === 'admin' && isset($in['rol'])) {
            $rol = (string)$in['rol']; $clave = (string)($in['clave'] ?? '');
            if (!in_array($rol, ROLES_LOTE, true)) fail('Rol no válido.');
            if ($clave !== '' && (mb_strlen($clave) < 8 || strlen($clave) > 200)) fail('La clave del lote tiene que tener al menos 8 caracteres.');
            if ($clave !== '' && hash_equals(strtolower($n . CONSULTA_SUFIJO), strtolower($clave))) fail('Elegí una clave distinta de la inicial.');
            if ($rol !== 'vecino' && $clave === '' && hashLote($n) === '') fail('Para darle rol de ' . ($rol === 'admin' ? 'administrador' : 'tesorería') . ' a este lote, poné una clave propia (la inicial no sirve para este rol).');
            if ($clave !== '') db()->prepare('REPLACE INTO usuarios (usuario, hash, rol) VALUES (?,?,?)')->execute([(string)$n, password_hash($clave, PASSWORD_DEFAULT), 'consulta']);
            $antes = rolLote($n);
            db()->prepare('UPDATE lotes SET rol = ? WHERE n = ?')->execute([$rol, $n]);
            if ($antes !== $rol) registrar('rol_lote', "Lote $n: $antes → $rol");
            if ($clave !== '') registrar('clave_lote', "Lote $n: clave asignada por el admin");
        }
        out(estado(yo()));

    case 'pago_add':
        soloEquipo();
        $n = $in['lote'] ?? null; $mes = $in['mes'] ?? ''; $k = (int)($in['k'] ?? 1); $monto = (float)($in['monto'] ?? 0); $fecha = $in['fecha'] ?? '';
        if (!esLote($n)) fail('Revisá el número de lote.');
        if (!esMes($mes)) fail('Elegí de qué mes es el pago.');
        if ($monto <= 0 || $monto > 1e9) fail('Poné el monto.');
        if (!esFecha($fecha)) fail('Poné la fecha de cobro.');
        $k = max(1, min(12, $k));
        $pdo = db(); $pdo->beginTransaction();
        $st = $pdo->prepare('INSERT INTO pagos (id, lote, mes, fecha, monto, nota, creado_por, creado) VALUES (?,?,?,?,?,?,?,?)');
        for ($i = 0; $i < $k; $i++) $st->execute([uid(), (int)$n, addMes($mes, $i), $fecha, $monto, txt($in['nota'] ?? '', 255), yo()['name'], ahora()]);
        $pdo->prepare("UPDATE lotes SET st = 'si', actualizado = ? WHERE n = ? AND st <> 'si'")->execute([ahora(), (int)$n]);
        $pdo->commit();
        registrar('pago_registrado', "Lote $n · $k mes(es) desde $mes · $" . number_format($monto * $k, 0, ',', '.'));
        if (cfgGet('aviso_pago', '1') === '1') {
            $st = db()->prepare('SELECT vecinos, email FROM lotes WHERE n = ?'); $st->execute([(int)$n]); $l = $st->fetch();
            if ($l && esCorreo((string)$l['email'])) {
                $ms = []; for ($i = 0; $i < $k; $i++) $ms[] = addMes($mes, $i);
                [$html, $txt] = correoRecibo((int)$n, (string)$l['vecinos'], $ms, $monto * $k, $fecha);
                enviarCorreo((string)$l['email'], "Recibimos tu pago · lote $n", $txt, 'aviso_pago', (int)$n, $e, $html);
            }
        }
        out(estado(yo()));

    case 'pago_del':
        soloEquipo();
        $st = db()->prepare('SELECT lote, mes, monto FROM pagos WHERE id = ?'); $st->execute([(string)($in['id'] ?? '')]); $p = $st->fetch();
        db()->prepare('DELETE FROM pagos WHERE id = ?')->execute([(string)($in['id'] ?? '')]);
        if ($p) registrar('pago_borrado', "Lote {$p['lote']} · {$p['mes']} · $" . number_format((float)$p['monto'], 0, ',', '.'));
        out(estado(yo()));

    case 'gasto_add':
        soloEquipo();
        $monto = (float)($in['monto'] ?? 0); $fecha = $in['fecha'] ?? ''; $con = txt($in['concepto'] ?? '', 255);
        if ($con === '' || $monto <= 0 || $monto > 1e9 || !esFecha($fecha)) fail('Completá concepto, monto y fecha.');
        db()->prepare('INSERT INTO gastos (id, fecha, concepto, cat, monto, creado_por, creado) VALUES (?,?,?,?,?,?,?)')
            ->execute([uid(), $fecha, $con, txt($in['cat'] ?? 'Otros', 60), $monto, yo()['name'], ahora()]);
        registrar('gasto_cargado', "$con · $" . number_format($monto, 0, ',', '.'));
        out(estado(yo()));

    case 'gasto_del':
        soloEquipo();
        $st = db()->prepare('SELECT concepto, monto FROM gastos WHERE id = ?'); $st->execute([(string)($in['id'] ?? '')]); $g = $st->fetch();
        db()->prepare('DELETE FROM gastos WHERE id = ?')->execute([(string)($in['id'] ?? '')]);
        if ($g) registrar('gasto_borrado', "{$g['concepto']} · $" . number_format((float)$g['monto'], 0, ',', '.'));
        out(estado(yo()));

    case 'cfg_save':
        soloEquipo();
        $pdo = db(); $st = $pdo->prepare('REPLACE INTO config (k, v) VALUES (?,?)');
        if (isset($in['cuota'])) $st->execute(['cuota', (string)max(0, (float)$in['cuota'])]);
        if (isset($in['inicio']) && esMes($in['inicio'])) $st->execute(['inicio', $in['inicio']]);
        registrar('config', 'Cuota/inicio: ' . json_encode(array_intersect_key($in, ['cuota' => 1, 'inicio' => 1])));
        out(estado(yo()));

    case 'cargo_generar':
        soloEquipo();
        $m = (string)($in['mes'] ?? '');
        if (!esMes($m)) fail('Elegí el mes.');
        if (isset($in['monto'])) { $v = (float)$in['monto']; if ($v <= 0 || $v > 1e9) fail('Poné el valor de la cuota.'); cfgSet('cuota', (string)$v); }
        $cq = cuotaActual();
        if ($m > addMes(date('Y-m'), 1)) fail('Solo se puede generar hasta el mes que viene.');
        if ($cq <= 0) fail('Primero cargá el valor de la cuota.');
        $pdo = db(); $pdo->beginTransaction();
        $ya = $pdo->prepare('SELECT COUNT(*) FROM cargos WHERE lote = ? AND mes = ?');
        $ins = $pdo->prepare('INSERT INTO cargos (id, lote, mes, monto, creado_por, creado) VALUES (?,?,?,?,?,?)');
        $nuevos = 0; $yaTenian = 0;
        foreach ($pdo->query("SELECT n FROM lotes WHERE st = 'si' ORDER BY n")->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $ya->execute([(int)$n, $m]);
            if ((int)$ya->fetchColumn()) { $yaTenian++; continue; }
            $ins->execute([uid(), (int)$n, $m, $cq, yo()['name'], ahora()]); $nuevos++;
        }
        $upd = $pdo->prepare('UPDATE cargos SET monto = ? WHERE mes = ? AND monto <> ?'); $upd->execute([$cq, $m, $cq]); $cambiados = $upd->rowCount();
        $pdo->commit();
        registrar('cuota_generada', nombreMes($m) . ": $nuevos lotes × " . plata($cq) . ($yaTenian ? " ($yaTenian ya la tenían)" : ''));
        out(['ok' => true, 'nuevos' => $nuevos, 'ya' => $yaTenian, 'cambiados' => $cambiados, 'estado' => estado(yo())]);

    case 'cargo_anular':
        soloEquipo();
        $m = (string)($in['mes'] ?? '');
        if (!esMes($m)) fail('Elegí el mes.');
        $st = db()->prepare('DELETE FROM cargos WHERE mes = ?'); $st->execute([$m]);
        registrar('cuota_anulada', nombreMes($m) . ': ' . $st->rowCount() . ' cargos borrados');
        out(estado(yo()));

    case 'saldo_inicial':
        soloEquipo();
        $ya = saldoInicial();
        if ($ya && yo()['rol'] !== 'admin') fail('El saldo de inicio ya se cargó. Solo el administrador puede corregirlo.', 403);
        if (!empty($in['borrar'])) { if (yo()['rol'] !== 'admin') fail('Solo el administrador puede borrarlo.', 403); cfgSet('saldo_inicial', ''); registrar('saldo_inicial', 'Borrado'); out(estado(yo())); }
        $monto = (float)($in['monto'] ?? 0); $fecha = (string)($in['fecha'] ?? '');
        if (!is_numeric($in['monto'] ?? null) || abs($monto) > 1e10) fail('Poné el monto del fondo.');
        if (!esFecha($fecha)) fail('Poné la fecha del saldo.');
        cfgSet('saldo_inicial', json_encode(['monto' => $monto, 'fecha' => $fecha, 'por' => yo()['name']]));
        registrar('saldo_inicial', plata($monto) . ' al ' . date('d/m/Y', strtotime($fecha)) . ($ya ? ' (corregido)' : ''));
        out(estado(yo()));

    case 'import':
        soloAdmin();
        $lotes = $in['lotes'] ?? null; $caja = $in['caja'] ?? [];
        if (!is_array($lotes)) fail('El respaldo no es válido.');
        $pdo = db(); $pdo->beginTransaction();
        $sl = $pdo->prepare('UPDATE lotes SET st = ?, vecinos = ?, nota = ?, email = ?, actualizado = ? WHERE n = ?');
        foreach ($lotes as $n => $l) {
            if (!esLote($n) || !is_array($l)) continue;
            $mail = trim((string)($l['email'] ?? ''));
            $sl->execute([in_array($l['st'] ?? '', ESTADOS, true) ? $l['st'] : 'nd', txt($l['vecinos'] ?? '', 2000), txt($l['nota'] ?? '', 500), esCorreo($mail) ? $mail : '', ahora(), (int)$n]);
        }
        if (isset($caja['pagos']) && is_array($caja['pagos'])) {
            $pdo->exec('DELETE FROM pagos');
            $sp = $pdo->prepare('INSERT INTO pagos (id, lote, mes, fecha, monto, nota, creado_por, creado) VALUES (?,?,?,?,?,?,?,?)');
            foreach ($caja['pagos'] as $p) if (is_array($p) && esLote($p['lote'] ?? null) && esMes($p['mes'] ?? '') && esFecha($p['fecha'] ?? '') && (float)($p['monto'] ?? 0) > 0)
                $sp->execute([uid(), (int)$p['lote'], $p['mes'], $p['fecha'], (float)$p['monto'], txt($p['nota'] ?? '', 255), yo()['name'], ahora()]);
        }
        if (isset($caja['gastos']) && is_array($caja['gastos'])) {
            $pdo->exec('DELETE FROM gastos');
            $sg = $pdo->prepare('INSERT INTO gastos (id, fecha, concepto, cat, monto, creado_por, creado) VALUES (?,?,?,?,?,?,?)');
            foreach ($caja['gastos'] as $g) if (is_array($g) && esFecha($g['fecha'] ?? '') && (float)($g['monto'] ?? 0) > 0)
                $sg->execute([uid(), $g['fecha'], txt($g['concepto'] ?? 'Gasto', 255), txt($g['cat'] ?? 'Otros', 60), (float)$g['monto'], yo()['name'], ahora()]);
        }
        if (isset($caja['cargos']) && is_array($caja['cargos'])) {
            $pdo->exec('DELETE FROM cargos');
            $sk = $pdo->prepare('INSERT INTO cargos (id, lote, mes, monto, creado_por, creado) VALUES (?,?,?,?,?,?)'); $vistos = [];
            foreach ($caja['cargos'] as $k) if (is_array($k) && esLote($k['lote'] ?? null) && esMes($k['mes'] ?? '') && (float)($k['monto'] ?? 0) > 0 && empty($vistos[$k['lote'] . $k['mes']])) {
                $vistos[$k['lote'] . $k['mes']] = 1; $sk->execute([uid(), (int)$k['lote'], $k['mes'], (float)$k['monto'], yo()['name'], ahora()]);
            }
        }
        if (isset($caja['cfg']['saldo_inicial']['fecha']) && esFecha($caja['cfg']['saldo_inicial']['fecha']))
            $pdo->prepare('REPLACE INTO config (k, v) VALUES (?,?)')->execute(['saldo_inicial', json_encode(['monto' => (float)$caja['cfg']['saldo_inicial']['monto'], 'fecha' => $caja['cfg']['saldo_inicial']['fecha'], 'por' => yo()['name']])]);
        if (isset($caja['cfg']) && is_array($caja['cfg'])) {
            $sc = $pdo->prepare('REPLACE INTO config (k, v) VALUES (?,?)');
            if (isset($caja['cfg']['cuota'])) $sc->execute(['cuota', (string)max(0, (float)$caja['cfg']['cuota'])]);
            if (esMes($caja['cfg']['inicio'] ?? '')) $sc->execute(['inicio', $caja['cfg']['inicio']]);
        }
        $pdo->commit();
        registrar('respaldo_cargado', 'Se reemplazaron los datos con un respaldo');
        out(estado(yo()));

    case 'clave':
        $u = yo(); if (!$u) fail('Tenés que ingresar.', 401);
        $actual = (string)($in['actual'] ?? ''); $nueva = (string)($in['nueva'] ?? '');
        if (mb_strlen($nueva) < 8 || strlen($nueva) > 200) fail('La clave nueva tiene que tener al menos 8 caracteres.');
        if (bloqueado()) fail('Demasiados intentos fallidos. Esperá 15 minutos.', 429);
        if (esEquipo($u) && empty($u['lote'])) {
            $ok = false;
            foreach (db()->query("SELECT usuario, hash FROM usuarios WHERE rol IN ('admin','tesoreria')") as $r)
                if (strcasecmp($r['usuario'], $u['name']) === 0 && password_verify($actual, $r['hash'])) $ok = true;
            if (!$ok) { sumarIntento(); fail('La clave actual no es correcta.', 403); }
            db()->prepare("UPDATE usuarios SET hash = ? WHERE usuario = ? AND rol IN ('admin','tesoreria')")->execute([password_hash($nueva, PASSWORD_DEFAULT), $u['name']]);
        } else {
            $n = (int)$u['lote'];
            if (!claveLoteOk($n, $actual)) { sumarIntento(); fail('La clave actual no es correcta.', 403); }
            if (rolLote($n) !== 'vecino' && hashLote($n) === '') fail('Pedile al administrador una clave para tu lote.');
            if (hash_equals(strtolower($n . CONSULTA_SUFIJO), strtolower($nueva))) fail('Elegí una clave distinta de la inicial.');
            db()->prepare('REPLACE INTO usuarios (usuario, hash, rol) VALUES (?,?,?)')->execute([(string)$n, password_hash($nueva, PASSWORD_DEFAULT), 'consulta']);
        }
        registrar('clave_cambiada');
        out(['ok' => true]);

    case 'clave_reset':
        soloEquipo();
        if (!esLote($in['lote'] ?? null)) fail('Lote no válido.');
        if (rolLote((int)$in['lote']) !== 'vecino' && yo()['rol'] !== 'admin') fail('Ese lote tiene un rol especial: solo el administrador puede cambiar su clave.', 403);
        db()->prepare("DELETE FROM usuarios WHERE usuario = ? AND rol = 'consulta'")->execute([(string)(int)$in['lote']]);
        registrar('clave_restablecida', 'Lote ' . (int)$in['lote']);
        out(['ok' => true]);

    case 'mi_correo':
        $u = yo(); if (!$u) fail('Tenés que ingresar.', 401);
        if ($u['rol'] !== 'consulta' || !$u['lote']) fail('Solo para vecinos.', 403);
        $mail = trim((string)($in['email'] ?? ''));
        if ($mail !== '' && !esCorreo($mail)) fail('El correo no es válido.');
        db()->prepare('UPDATE lotes SET email = ?, actualizado = ? WHERE n = ?')->execute([$mail, ahora(), (int)$u['lote']]);
        registrar('correo_vecino', $mail === '' ? 'Borró su correo' : 'Cargó su correo');
        out(estado($u));

    case 'correo_cfg':
        soloAdmin();
        if (isset($in['remitente'])) { if (!esCorreo($in['remitente'])) fail('El correo remitente no es válido.'); cfgSet('remitente', (string)$in['remitente']); }
        if (isset($in['dia_auto'])) cfgSet('dia_auto', (string)max(0, min(28, (int)$in['dia_auto'])));
        if (isset($in['aviso_pago'])) cfgSet('aviso_pago', $in['aviso_pago'] ? '1' : '0');
        if (isset($in['cierre_on'])) cfgSet('cierre_on', $in['cierre_on'] ? '1' : '0');
        if (isset($in['pago_alias'])) cfgSet('pago_alias', txt($in['pago_alias'], 60));
        if (isset($in['pago_titular'])) cfgSet('pago_titular', txt($in['pago_titular'], 100));
        if (isset($in['pago_whatsapp'])) cfgSet('pago_whatsapp', preg_replace('/[^0-9 +\-]/', '', txt($in['pago_whatsapp'], 30)));
        registrar('config_correo', json_encode(array_intersect_key($in, ['remitente' => 1, 'dia_auto' => 1, 'aviso_pago' => 1, 'cierre_on' => 1, 'pago_alias' => 1, 'pago_titular' => 1, 'pago_whatsapp' => 1])));
        out(estado(yo()));

    case 'correo_prueba':
        soloAdmin();
        $to = trim((string)($in['to'] ?? ''));
        if (!esCorreo($to)) fail('Poné un correo válido.');
        $e = '';
        $ok = enviarCorreo($to, 'Prueba del sistema del sereno', "Este es un correo de prueba del sistema del sereno de Altos del Paracao 2.\nSi lo recibiste, los recordatorios funcionan.", 'prueba', 0, $e);
        out(['ok' => $ok, 'msg' => $ok ? "Correo de prueba enviado a $to. Revisá la bandeja (y spam)." : "No se pudo enviar. $e"]);

    case 'gmail_cfg':
        soloAdmin();
        $gu = trim((string)($in['usuario'] ?? '')); $gp = preg_replace('/\s+/', '', (string)($in['clave'] ?? ''));
        if ($gu === '') { cfgSet('gmail_usuario', ''); cfgSet('gmail_clave', ''); registrar('gmail', 'Quitó la cuenta de Gmail'); out(estado(yo())); }
        if (!esCorreo($gu)) fail('El correo de Gmail no es válido.');
        if ($gp !== '' && !preg_match('/^[a-zA-Z]{16}$/', $gp)) fail('La contraseña de aplicación son 16 letras (los espacios no importan).');
        if ($gp === '' && cfgGet('gmail_clave') === '') fail('Falta la contraseña de aplicación.');
        if (!function_exists('openssl_encrypt')) fail('El servidor no tiene OpenSSL.', 500);
        cfgSet('gmail_usuario', $gu);
        if ($gp !== '') cfgSet('gmail_clave', cifrar($gp));
        registrar('gmail', "Configuró $gu");
        out(estado(yo()));

    case 'correo_ejemplo':
        soloAdmin();
        $m = esMes($in['mes'] ?? '') ? $in['mes'] : date('Y-m');
        $ap = aportantesConCorreo(); $r = $ap[0] ?? (db()->query("SELECT n, vecinos FROM lotes WHERE st = 'si' ORDER BY n LIMIT 1")->fetch() ?: ['n' => 1, 'vecinos' => 'Vecino de ejemplo']);
        if (($in['tipo'] ?? '') === 'recordatorio') {
            $dd = deudores(); if ($dd) { [$html] = correoRecordatorio($dd[0]); out(['html' => $html, 'lote' => $dd[0]['lote']]); }
            $s = situacionLote((int)$r['n'], date('Y-m'));
            [$html] = correoRecordatorio(['lote' => (int)$r['n'], 'vecinos' => (string)$r['vecinos'], 'meses' => $s['meses'] ?: [date('Y-m')], 'monto' => $s['monto'] ?: cuotaActual()]);
        } else [$html] = correoCierre((int)$r['n'], (string)$r['vecinos'], $m);
        out(['html' => $html, 'lote' => (int)$r['n']]);

    case 'cierre_enviar':
        soloAdmin();
        $m = esMes($in['mes'] ?? '') ? $in['mes'] : date('Y-m');
        if ($m > date('Y-m')) fail('Ese mes todavía no empezó.');
        [$ok, $mal] = enviarCierre($m, 'cierre');
        registrar('cierre_manual', nombreMes($m) . ": $ok enviados" . ($mal ? ", $mal fallidos" : ''));
        out(['ok' => $ok, 'fallidos' => $mal]);

    case 'recordatorios':
        soloEquipo();
        $env = yo()['rol'] === 'admin' ? db()->query('SELECT fecha, lote, email, tipo, ok, detalle FROM envios ORDER BY fecha DESC LIMIT 60')->fetchAll() : [];
        $ds = array_map(fn($d) => $d + ['reciente' => recienteEnviado($d['lote'], 1)], deudores());
        out(['deudores' => $ds, 'envios' => $env]);

    case 'recordatorio_a':
        soloEquipo();
        $n = (int)($in['lote'] ?? 0); $to = trim((string)($in['email'] ?? ''));
        if (!esLote($n)) fail('Elegí un lote válido.');
        if (!esCorreo($to)) fail('Poné un correo válido.');
        $d = null; foreach (deudores() as $x) if ($x['lote'] === $n) $d = $x;
        if (!$d) fail("El lote $n no tiene meses pendientes (o no figura como que aporta).");
        [$html, $txt] = correoRecordatorio($d); $e = '';
        $ok = enviarCorreo($to, "Recordatorio: aporte al sereno · lote $n", $txt, 'recordatorio', $n, $e, $html);
        registrar('recordatorio_manual', "Lote $n → $to" . ($ok ? '' : ' (falló)'));
        out(['ok' => $ok, 'msg' => $ok ? "Recordatorio del lote $n enviado a $to." : "No se pudo enviar: $e"]);

    case 'recordatorio_enviar':
        soloEquipo();
        $pedidos = array_map('intval', is_array($in['lotes'] ?? null) ? array_slice($in['lotes'], 0, 200) : []);
        $ok = 0; $mal = 0; $salt = 0;
        foreach (deudores() as $d) {
            if (!in_array($d['lote'], $pedidos, true) || !esCorreo($d['email'])) continue;
            if (recienteEnviado($d['lote'], 1)) { $salt++; continue; } // evita mandar dos veces el mismo día
            [$html, $txt] = correoRecordatorio($d);
            enviarCorreo($d['email'], "Recordatorio: aporte al sereno · lote {$d['lote']}", $txt, 'recordatorio', $d['lote'], $e, $html) ? $ok++ : $mal++;
            usleep(250000);
        }
        registrar('recordatorios', "$ok enviados" . ($mal ? ", $mal fallidos" : '') . ($salt ? ", $salt ya avisados hoy" : ''));
        out(['ok' => $ok, 'fallidos' => $mal, 'salteados' => $salt]);

    case 'auditoria':
        soloAdmin();
        $rows = db()->query('SELECT fecha, usuario, ip, accion, detalle FROM auditoria ORDER BY fecha DESC LIMIT 150')->fetchAll();
        out(['items' => $rows]);

    default:
        fail('Acción desconocida.', 404);
}

<?php
/*
 * Altos del Paracao · API del sistema del sereno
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
/* Estado inicial según el plano en papel (amarillo = aportan, X = viven y no aportan, resto = sin habitar). */
const INI_SI = [3,11,47,50,51,52,53,54,55,57,58,59,60,61,62,67,71,78,85,86,87,88,96,102,103,109,110,112,114,115,125,128,129,130,131,132,136,138,150,153,159,160,161,164,170,173,193,195];
const INI_NO = [7,9,15,69,81,44,45,116,91,93,99,100,101,105,135,140,141,143,145,146,151,154,155,166,167,168,172,174,175,177,178,182,183,184,185,188,189,190,194];

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

function out($data, int $code = 200): void { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
function fail(string $msg, int $code = 400): void { out(['error' => $msg], $code); }

/* ---------- Tarea programada (cron.php) ---------- */
if (PHP_SAPI === 'cli') { if (defined('SERENO_CRON')) cronRecordatorios(); exit; }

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
    // Crea los usuarios de tesorería que falten (nunca pisa una clave ya cambiada)
    $admins = defined('ADMINS') ? ADMINS : [];
    if (defined('ADMIN_USER') && defined('ADMIN_PASS')) $admins[ADMIN_USER] = ADMIN_PASS;
    $existe = $pdo->prepare('SELECT COUNT(*) FROM usuarios WHERE LOWER(usuario) = LOWER(?)');
    $alta = $pdo->prepare('INSERT INTO usuarios (usuario, hash, rol) VALUES (?,?,?)');
    foreach ($admins as $usr => $pwd) {
        $existe->execute([$usr]);
        if ((int)$existe->fetchColumn() === 0) $alta->execute([$usr, password_hash((string)$pwd, PASSWORD_DEFAULT), 'admin']);
    }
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
function claveLoteOk(int $n, string $pwd): bool {
    $st = db()->prepare("SELECT hash FROM usuarios WHERE usuario = ? AND rol = 'consulta'"); $st->execute([(string)$n]); $h = $st->fetchColumn();
    if ($h) return password_verify($pwd, (string)$h);               // el vecino ya eligió su propia clave
    return hash_equals(strtolower($n . CONSULTA_SUFIJO), strtolower($pwd)); // clave inicial: número + sufijo
}

function yo(): ?array { return $_SESSION['user'] ?? null; }
function soloAdmin(): void { $u = yo(); if (!$u) fail('Tenés que ingresar.', 401); if ($u['rol'] !== 'admin') fail('Solo la tesorería puede hacer cambios.', 403); }

/* ---------- Correo ---------- */
function cfgGet(string $k, string $def = ''): string { $st = db()->prepare('SELECT v FROM config WHERE k = ?'); $st->execute([$k]); $v = $st->fetchColumn(); return $v === false ? $def : (string)$v; }
function cfgSet(string $k, string $v): void { db()->prepare('REPLACE INTO config (k, v) VALUES (?,?)')->execute([$k, $v]); }
function esCorreo($v): bool { return is_string($v) && strlen($v) <= 190 && !preg_match('/[\r\n]/', $v) && filter_var($v, FILTER_VALIDATE_EMAIL) !== false; }
function remitente(): string { $r = cfgGet('remitente'); return esCorreo($r) ? $r : 'sereno@lnx.com.ar'; }
function plata(float $n): string { return '$' . number_format($n, 0, ',', '.'); }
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

function enviarCorreo(string $to, string $asunto, string $texto, string $tipo, int $lote = 0, ?string &$error = null): bool {
    if (!esCorreo($to)) { $error = 'Correo no válido.'; return false; }
    $texto .= "\n\n--\nTesorería Altos del Paracao\n" . (urlSitio() ? urlSitio() . "\n" : '');
    $nombre = '=?UTF-8?B?' . base64_encode('Tesorería Altos del Paracao') . '?=';
    $asuntoEnc = mb_encode_mimeheader($asunto, 'UTF-8', 'B');
    $gu = gmailUsuario(); $gp = $gu ? gmailClave() : '';
    if ($gu && $gp) {
        $host = preg_replace('/[^a-z0-9.-]/i', '', substr(strrchr($gu, '@'), 1));
        $msg = "Date: " . date('r') . "\r\nFrom: $nombre <$gu>\r\nTo: <$to>\r\nReply-To: $gu\r\nSubject: $asuntoEnc\r\n"
             . "Message-ID: <" . uid() . "@$host>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
             . rtrim(chunk_split(base64_encode(str_replace("\n", "\r\n", str_replace("\r\n", "\n", $texto))), 76, "\r\n"));
        $error = smtpEnviar($gu, $gp, $to, $msg);
        $ok = $error === '';
    } else {
        $from = remitente();
        $h = "From: $nombre <$from>\r\nReply-To: $from\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n";
        $ok = @mail($to, $asuntoEnc, $texto, $h, '-f' . $from);
        $error = $ok ? '' : 'El hosting no pudo enviar el correo (configurá Gmail).';
    }
    db()->prepare('INSERT INTO envios (id, fecha, lote, email, tipo, ok, detalle) VALUES (?,?,?,?,?,?,?)')
        ->execute([uid(), ahora(), $lote ?: null, $to, $tipo, $ok ? 1 : 0, mb_substr($ok ? $asunto : $error, 0, 255)]);
    return $ok;
}

/* Lotes que aportan y deben meses, con su correo */
function deudores(): array {
    $cuota = (float)cfgGet('cuota', '0'); $ini = cfgGet('inicio', date('Y-m')); $hoy = date('Y-m');
    if ($cuota <= 0 || !esMes($ini) || $ini > $hoy) return [];
    $meses = []; for ($m = $ini; $m <= $hoy && count($meses) < 600; $m = addMes($m, 1)) $meses[] = $m;
    $pag = []; $tot = [];
    foreach (db()->query('SELECT lote, mes, monto FROM pagos') as $r) { $pag[(int)$r['lote']][$r['mes']] = true; $tot[(int)$r['lote']] = ($tot[(int)$r['lote']] ?? 0) + (float)$r['monto']; }
    $out = [];
    foreach (db()->query("SELECT n, vecinos, email FROM lotes WHERE st = 'si' ORDER BY n") as $r) {
        $n = (int)$r['n']; $deuda = count($meses) * $cuota - ($tot[$n] ?? 0);
        $adeuda = array_values(array_filter($meses, fn($m) => empty($pag[$n][$m])));
        if ($deuda > 0 && $adeuda) $out[] = ['lote' => $n, 'vecinos' => (string)$r['vecinos'], 'email' => (string)$r['email'], 'meses' => $adeuda, 'monto' => $deuda];
    }
    return $out;
}
function textoRecordatorio(array $d): string {
    $k = count($d['meses']);
    return "Hola " . saludo($d['vecinos']) . ":\n\n"
        . "Te escribimos de la tesorería del barrio Altos del Paracao por el aporte al sereno del lote {$d['lote']}.\n\n"
        . "Según nuestros registros " . ($k === 1 ? 'queda pendiente 1 mes' : "quedan pendientes $k meses") . ": " . implode(', ', array_map('nombreMes', $d['meses'])) . ".\n"
        . "Total pendiente: " . plata($d['monto']) . " (cuota mensual " . plata((float)cfgGet('cuota', '0')) . ").\n\n"
        . "Si ya pagaste, respondé este correo y lo corregimos.\n"
        . (urlSitio() ? "Podés ver tu cuenta en " . urlSitio() . " (usuario: {$d['lote']}).\n" : '')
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
        if (enviarCorreo($d['email'], "Recordatorio: aporte al sereno · lote {$d['lote']}", textoRecordatorio($d), 'automatico', $d['lote'])) $n++;
        usleep(300000);
    }
    cfgSet('ultimo_auto', date('Y-m'));
    registrar('recordatorio_auto', "$n correos enviados");
}

/* ---------- Estado completo (filtrado según el usuario) ---------- */
function estado(array $u): array {
    $pdo = db();
    $lotes = [];
    foreach ($pdo->query('SELECT n, st, vecinos, nota, email FROM lotes ORDER BY n') as $r) {
        $propio = $u['rol'] === 'admin' || (int)$r['n'] === (int)$u['lote'];
        $lotes[(int)$r['n']] = ['st' => $r['st'], 'vecinos' => (string)$r['vecinos'], 'nota' => $propio ? (string)$r['nota'] : '', 'email' => $propio ? (string)$r['email'] : ''];
    }
    $pagos = [];
    foreach ($pdo->query('SELECT id, lote, mes, fecha, monto, nota FROM pagos ORDER BY fecha, lote') as $r) {
        $propio = $u['rol'] === 'admin' || (int)$r['lote'] === (int)$u['lote'];
        $pagos[] = $propio
            ? ['id' => $r['id'], 'lote' => (int)$r['lote'], 'mes' => $r['mes'], 'fecha' => $r['fecha'], 'monto' => (float)$r['monto'], 'nota' => (string)$r['nota']]
            : ['id' => '', 'lote' => null, 'mes' => $r['mes'], 'fecha' => $r['fecha'], 'monto' => (float)$r['monto'], 'nota' => ''];
    }
    $gastos = [];
    foreach ($pdo->query('SELECT id, fecha, concepto, cat, monto FROM gastos ORDER BY fecha') as $r) {
        $gastos[] = ['id' => $u['rol'] === 'admin' ? $r['id'] : '', 'fecha' => $r['fecha'], 'concepto' => $r['concepto'], 'cat' => (string)$r['cat'], 'monto' => (float)$r['monto']];
    }
    $cfg = ['cuota' => 0, 'inicio' => date('Y-m')];
    foreach ($pdo->query('SELECT k, v FROM config') as $r) {
        if ($r['k'] === 'cuota') $cfg['cuota'] = (float)$r['v'];
        if ($r['k'] === 'inicio' && esMes($r['v'])) $cfg['inicio'] = $r['v'];
    }
    if ($u['rol'] === 'admin') $cfg += ['gmail_usuario' => gmailUsuario(), 'gmail_ok' => gmailUsuario() !== '' && cfgGet('gmail_clave') !== '', 'remitente' => remitente(), 'dia_auto' => (int)cfgGet('dia_auto', '0'), 'aviso_pago' => cfgGet('aviso_pago', '1') === '1', 'ultimo_auto' => cfgGet('ultimo_auto')];
    return ['lotes' => $lotes, 'pagos' => $pagos, 'gastos' => $gastos, 'cfg' => $cfg];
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
            if (claveLoteOk((int)$usr, $pwd)) $user = ['name' => 'Lote ' . (int)$usr, 'rol' => 'consulta', 'lote' => (int)$usr];
        } else {
            foreach (db()->query("SELECT usuario, hash, rol FROM usuarios WHERE rol = 'admin'") as $r) {
                if (strcasecmp($r['usuario'], $usr) === 0 && password_verify($pwd, $r['hash'])) {
                    $user = ['name' => $r['usuario'], 'rol' => 'admin', 'lote' => null];
                }
            }
        }
        if (!$user) { sumarIntento(); registrar('ingreso_fallido', mb_substr($usr, 0, 60)); usleep(700000); fail('Usuario o clave incorrectos.', 401); }
        db()->prepare('DELETE FROM intentos WHERE ip = ?')->execute([ip()]);
        session_regenerate_id(true);
        $_SESSION = ['user' => $user, 't' => time()];
        if ($user['rol'] === 'admin') {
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
        soloAdmin();
        if (!esLote($in['n'] ?? null) || !in_array($in['st'] ?? '', ESTADOS, true)) fail('Datos del lote no válidos.');
        $mail = trim((string)($in['email'] ?? ''));
        if ($mail !== '' && !esCorreo($mail)) fail('El correo no es válido.');
        db()->prepare('REPLACE INTO lotes (n, st, vecinos, nota, email, actualizado) VALUES (?,?,?,?,?,?)')
            ->execute([(int)$in['n'], $in['st'], txt($in['vecinos'] ?? '', 2000), txt($in['nota'] ?? '', 500), $mail, ahora()]);
        registrar('lote_editado', 'Lote ' . (int)$in['n'] . ' → ' . $in['st']);
        out(estado(yo()));

    case 'pago_add':
        soloAdmin();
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
                $ms = []; for ($i = 0; $i < $k; $i++) $ms[] = nombreMes(addMes($mes, $i));
                enviarCorreo((string)$l['email'], "Recibimos tu pago · lote $n",
                    "Hola " . saludo((string)$l['vecinos']) . ":\n\nRegistramos tu pago del aporte al sereno del lote $n.\n\n"
                    . "Meses: " . implode(', ', $ms) . "\nTotal: " . plata($monto * $k) . "\nFecha de cobro: " . date('d/m/Y', strtotime($fecha)) . "\n\n¡Gracias!", 'aviso_pago', (int)$n);
            }
        }
        out(estado(yo()));

    case 'pago_del':
        soloAdmin();
        $st = db()->prepare('SELECT lote, mes, monto FROM pagos WHERE id = ?'); $st->execute([(string)($in['id'] ?? '')]); $p = $st->fetch();
        db()->prepare('DELETE FROM pagos WHERE id = ?')->execute([(string)($in['id'] ?? '')]);
        if ($p) registrar('pago_borrado', "Lote {$p['lote']} · {$p['mes']} · $" . number_format((float)$p['monto'], 0, ',', '.'));
        out(estado(yo()));

    case 'gasto_add':
        soloAdmin();
        $monto = (float)($in['monto'] ?? 0); $fecha = $in['fecha'] ?? ''; $con = txt($in['concepto'] ?? '', 255);
        if ($con === '' || $monto <= 0 || $monto > 1e9 || !esFecha($fecha)) fail('Completá concepto, monto y fecha.');
        db()->prepare('INSERT INTO gastos (id, fecha, concepto, cat, monto, creado_por, creado) VALUES (?,?,?,?,?,?,?)')
            ->execute([uid(), $fecha, $con, txt($in['cat'] ?? 'Otros', 60), $monto, yo()['name'], ahora()]);
        registrar('gasto_cargado', "$con · $" . number_format($monto, 0, ',', '.'));
        out(estado(yo()));

    case 'gasto_del':
        soloAdmin();
        $st = db()->prepare('SELECT concepto, monto FROM gastos WHERE id = ?'); $st->execute([(string)($in['id'] ?? '')]); $g = $st->fetch();
        db()->prepare('DELETE FROM gastos WHERE id = ?')->execute([(string)($in['id'] ?? '')]);
        if ($g) registrar('gasto_borrado', "{$g['concepto']} · $" . number_format((float)$g['monto'], 0, ',', '.'));
        out(estado(yo()));

    case 'cfg_save':
        soloAdmin();
        $pdo = db(); $st = $pdo->prepare('REPLACE INTO config (k, v) VALUES (?,?)');
        if (isset($in['cuota'])) $st->execute(['cuota', (string)max(0, (float)$in['cuota'])]);
        if (isset($in['inicio']) && esMes($in['inicio'])) $st->execute(['inicio', $in['inicio']]);
        registrar('config', 'Cuota/inicio: ' . json_encode(array_intersect_key($in, ['cuota' => 1, 'inicio' => 1])));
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
        if ($u['rol'] === 'admin') {
            $ok = false;
            foreach (db()->query("SELECT usuario, hash FROM usuarios WHERE rol = 'admin'") as $r)
                if (strcasecmp($r['usuario'], $u['name']) === 0 && password_verify($actual, $r['hash'])) $ok = true;
            if (!$ok) { sumarIntento(); fail('La clave actual no es correcta.', 403); }
            db()->prepare("UPDATE usuarios SET hash = ? WHERE usuario = ? AND rol = 'admin'")->execute([password_hash($nueva, PASSWORD_DEFAULT), $u['name']]);
        } else {
            $n = (int)$u['lote'];
            if (!claveLoteOk($n, $actual)) { sumarIntento(); fail('La clave actual no es correcta.', 403); }
            if (hash_equals(strtolower($n . CONSULTA_SUFIJO), strtolower($nueva))) fail('Elegí una clave distinta de la inicial.');
            db()->prepare('REPLACE INTO usuarios (usuario, hash, rol) VALUES (?,?,?)')->execute([(string)$n, password_hash($nueva, PASSWORD_DEFAULT), 'consulta']);
        }
        registrar('clave_cambiada');
        out(['ok' => true]);

    case 'clave_reset':
        soloAdmin();
        if (!esLote($in['lote'] ?? null)) fail('Lote no válido.');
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
        registrar('config_correo', json_encode(array_intersect_key($in, ['remitente' => 1, 'dia_auto' => 1, 'aviso_pago' => 1])));
        out(estado(yo()));

    case 'correo_prueba':
        soloAdmin();
        $to = trim((string)($in['to'] ?? ''));
        if (!esCorreo($to)) fail('Poné un correo válido.');
        $e = '';
        $ok = enviarCorreo($to, 'Prueba del sistema del sereno', "Este es un correo de prueba del sistema del sereno de Altos del Paracao.\nSi lo recibiste, los recordatorios funcionan.", 'prueba', 0, $e);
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

    case 'recordatorios':
        soloAdmin();
        $env = db()->query('SELECT fecha, lote, email, tipo, ok FROM envios ORDER BY fecha DESC LIMIT 60')->fetchAll();
        $ds = array_map(fn($d) => $d + ['reciente' => recienteEnviado($d['lote'], 1)], deudores());
        out(['deudores' => $ds, 'envios' => $env]);

    case 'recordatorio_enviar':
        soloAdmin();
        $pedidos = array_map('intval', is_array($in['lotes'] ?? null) ? array_slice($in['lotes'], 0, 200) : []);
        $ok = 0; $mal = 0; $salt = 0;
        foreach (deudores() as $d) {
            if (!in_array($d['lote'], $pedidos, true) || !esCorreo($d['email'])) continue;
            if (recienteEnviado($d['lote'], 1)) { $salt++; continue; } // evita mandar dos veces el mismo día
            enviarCorreo($d['email'], "Recordatorio: aporte al sereno · lote {$d['lote']}", textoRecordatorio($d), 'recordatorio', $d['lote']) ? $ok++ : $mal++;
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

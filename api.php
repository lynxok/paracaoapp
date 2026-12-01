<?php
/*
 * Altos del Paracao · API del sistema del sereno
 * Guarda lotes, pagos, gastos y configuración en MySQL (Hostinger) u otra base compatible con PDO.
 * Las tablas se crean solas la primera vez que se usa.
 */
declare(strict_types=1);

if (!file_exists(__DIR__ . '/config.php')) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Falta el archivo config.php en el servidor. Copiá config.sample.php como config.php y completá los datos de la base.']);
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

function out($data, int $code = 200): void { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
function fail(string $msg, int $code = 400): void { out(['error' => $msg], $code); }

/* ---------- Sesión ---------- */
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('paracao_sess');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
session_start();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_REQ'] ?? '') !== '1') fail('Pedido no válido.', 405);
$in = json_decode(file_get_contents('php://input') ?: '{}', true);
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

function yo(): ?array { return $_SESSION['user'] ?? null; }
function soloAdmin(): void { $u = yo(); if (!$u) fail('Tenés que ingresar.', 401); if ($u['rol'] !== 'admin') fail('Solo la tesorería puede hacer cambios.', 403); }

/* ---------- Estado completo (filtrado según el usuario) ---------- */
function estado(array $u): array {
    $pdo = db();
    $lotes = [];
    foreach ($pdo->query('SELECT n, st, vecinos, nota FROM lotes ORDER BY n') as $r) {
        $propio = $u['rol'] === 'admin' || (int)$r['n'] === (int)$u['lote'];
        $lotes[(int)$r['n']] = ['st' => $r['st'], 'vecinos' => (string)$r['vecinos'], 'nota' => $propio ? (string)$r['nota'] : ''];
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
    return ['lotes' => $lotes, 'pagos' => $pagos, 'gastos' => $gastos, 'cfg' => $cfg];
}

/* ---------- Acciones ---------- */
switch ($a) {
    case 'me':
        out(['user' => yo()]);

    case 'login':
        $usr = trim((string)($in['u'] ?? ''));
        $pwd = (string)($in['p'] ?? '');
        $intentos = $_SESSION['fallos'] ?? 0;
        if ($intentos >= 5) sleep(min(5, $intentos - 3));
        $user = null;
        if (ctype_digit($usr) && esLote($usr)) {
            if (hash_equals(strtolower((string)(int)$usr . CONSULTA_SUFIJO), strtolower($pwd))) {
                $user = ['name' => 'Lote ' . (int)$usr, 'rol' => 'consulta', 'lote' => (int)$usr];
            }
        } else {
            foreach (db()->query("SELECT usuario, hash, rol FROM usuarios") as $r) {
                if (strcasecmp($r['usuario'], $usr) === 0 && password_verify($pwd, $r['hash'])) {
                    $user = ['name' => $r['usuario'], 'rol' => $r['rol'] === 'admin' ? 'admin' : 'consulta', 'lote' => null];
                }
            }
        }
        if (!$user) { $_SESSION['fallos'] = $intentos + 1; usleep(600000); fail('Usuario o clave incorrectos.', 401); }
        session_regenerate_id(true);
        $_SESSION = ['user' => $user];
        out(['user' => $user]);

    case 'logout':
        $_SESSION = [];
        session_destroy();
        out(['ok' => true]);

    case 'state':
        $u = yo(); if (!$u) fail('Tenés que ingresar.', 401);
        out(estado($u));

    case 'lote_save':
        soloAdmin();
        if (!esLote($in['n'] ?? null) || !in_array($in['st'] ?? '', ESTADOS, true)) fail('Datos del lote no válidos.');
        db()->prepare('REPLACE INTO lotes (n, st, vecinos, nota, actualizado) VALUES (?,?,?,?,?)')
            ->execute([(int)$in['n'], $in['st'], txt($in['vecinos'] ?? '', 2000), txt($in['nota'] ?? '', 500), ahora()]);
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
        out(estado(yo()));

    case 'pago_del':
        soloAdmin();
        db()->prepare('DELETE FROM pagos WHERE id = ?')->execute([(string)($in['id'] ?? '')]);
        out(estado(yo()));

    case 'gasto_add':
        soloAdmin();
        $monto = (float)($in['monto'] ?? 0); $fecha = $in['fecha'] ?? ''; $con = txt($in['concepto'] ?? '', 255);
        if ($con === '' || $monto <= 0 || $monto > 1e9 || !esFecha($fecha)) fail('Completá concepto, monto y fecha.');
        db()->prepare('INSERT INTO gastos (id, fecha, concepto, cat, monto, creado_por, creado) VALUES (?,?,?,?,?,?,?)')
            ->execute([uid(), $fecha, $con, txt($in['cat'] ?? 'Otros', 60), $monto, yo()['name'], ahora()]);
        out(estado(yo()));

    case 'gasto_del':
        soloAdmin();
        db()->prepare('DELETE FROM gastos WHERE id = ?')->execute([(string)($in['id'] ?? '')]);
        out(estado(yo()));

    case 'cfg_save':
        soloAdmin();
        $pdo = db(); $st = $pdo->prepare('REPLACE INTO config (k, v) VALUES (?,?)');
        if (isset($in['cuota'])) $st->execute(['cuota', (string)max(0, (float)$in['cuota'])]);
        if (isset($in['inicio']) && esMes($in['inicio'])) $st->execute(['inicio', $in['inicio']]);
        out(estado(yo()));

    case 'import':
        soloAdmin();
        $lotes = $in['lotes'] ?? null; $caja = $in['caja'] ?? [];
        if (!is_array($lotes)) fail('El respaldo no es válido.');
        $pdo = db(); $pdo->beginTransaction();
        $sl = $pdo->prepare('REPLACE INTO lotes (n, st, vecinos, nota, actualizado) VALUES (?,?,?,?,?)');
        foreach ($lotes as $n => $l) {
            if (!esLote($n) || !is_array($l)) continue;
            $sl->execute([(int)$n, in_array($l['st'] ?? '', ESTADOS, true) ? $l['st'] : 'nd', txt($l['vecinos'] ?? '', 2000), txt($l['nota'] ?? '', 500), ahora()]);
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
        out(estado(yo()));

    case 'clave':
        soloAdmin();
        $nueva = (string)($in['nueva'] ?? '');
        if (mb_strlen($nueva) < 8) fail('La clave nueva tiene que tener al menos 8 caracteres.');
        $ok = false;
        foreach (db()->query('SELECT usuario, hash FROM usuarios') as $r)
            if (strcasecmp($r['usuario'], yo()['name']) === 0 && password_verify((string)($in['actual'] ?? ''), $r['hash'])) $ok = true;
        if (!$ok) fail('La clave actual no es correcta.', 403);
        db()->prepare('UPDATE usuarios SET hash = ? WHERE usuario = ?')->execute([password_hash($nueva, PASSWORD_DEFAULT), yo()['name']]);
        out(['ok' => true]);

    default:
        fail('Acción desconocida.', 404);
}

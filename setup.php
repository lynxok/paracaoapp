<?php
/*
 * Configuración inicial del sistema del sereno.
 * Se usa una sola vez: pide los datos de la base MySQL, prueba la conexión y crea config.php.
 * Cuando config.php ya existe, esta página no hace nada.
 */
declare(strict_types=1);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
ini_set('display_errors', '0');

$cfg = __DIR__ . '/config.php';
if (file_exists($cfg)) { http_response_code(404); echo 'El sistema ya está configurado.'; exit; }

// Prefijo de la cuenta de Hostinger (u123456789), tomado de la ruta del servidor
$prefijo = preg_match('#/home/(u\d+)/#', __DIR__, $m) ? $m[1] : '';
$defDb = $prefijo ? $prefijo . '_sereno' : '';
$err = ''; $ok = false;
$v = fn($k, $d = '') => htmlspecialchars((string)($_POST[$k] ?? $d), ENT_QUOTES, 'UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $db = trim((string)($_POST['db'] ?? '')); $us = trim((string)($_POST['us'] ?? '')); $pw = (string)($_POST['pw'] ?? '');
    $ka = (string)($_POST['ka'] ?? ''); $kt = (string)($_POST['kt'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $db) || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $us) || $pw === '') {
        $err = 'Completá los tres datos de la base.';
    } elseif ($prefijo && (strpos($db, $prefijo . '_') !== 0 || strpos($us, $prefijo . '_') !== 0)) {
        $err = 'La base y el usuario tienen que ser de esta cuenta (empiezan con ' . $prefijo . '_).';
    } elseif (mb_strlen($ka) < 8 || mb_strlen($kt) < 8) {
        $err = 'Las claves de admin y de Tesorera tienen que tener al menos 8 caracteres.';
    } else {
        try {
            new PDO("mysql:host=localhost;dbname=$db;charset=utf8mb4", $us, $pw, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $php = "<?php\n// Creado por setup.php el " . date('Y-m-d H:i') . ". No se sube a GitHub.\n"
                 . "const DB_HOST = 'localhost';\n"
                 . 'const DB_NAME = ' . var_export($db, true) . ";\n"
                 . 'const DB_USER = ' . var_export($us, true) . ";\n"
                 . 'const DB_PASS = ' . var_export($pw, true) . ";\n\n"
                 . "// Administradores: usuario => clave inicial (se crean solos si no existen).\n"
                 . "const ADMINS = [\n    'admin'    => " . var_export($ka, true) . ",\n    'Tesorera' => " . var_export($kt, true) . ",\n];\n\n"
                 . "// Vecinos: usuario = número de lote, clave = número + este sufijo.\nconst CONSULTA_SUFIJO = 'paracao';\n\n"
                 . "date_default_timezone_set('America/Argentina/Buenos_Aires');\n";
            if (@file_put_contents($cfg, $php, LOCK_EX) === false) $err = 'No se pudo guardar config.php en el servidor (permisos de la carpeta).';
            else { @chmod($cfg, 0600); $ok = true; }
        } catch (Throwable $e) {
            $err = 'No se pudo conectar con esos datos. Revisá el nombre de la base, el usuario y la clave.';
            usleep(800000);
        }
    }
}
?><!DOCTYPE html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>Configurar · Altos del Paracao 2</title>
<link href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;700;900&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;font:16px/1.5 Nunito,system-ui,sans-serif;color:#1e3a2f;background:radial-gradient(600px 400px at 15% 20%,#d4f0dc,transparent 70%),radial-gradient(500px 380px at 85% 80%,#e6e0f7,transparent 70%),#eef6ef}
form,.card{background:#fbfdf9;border:1px solid #c7dccb;border-radius:28px;padding:32px;width:min(440px,100%);box-shadow:0 10px 30px rgba(30,58,47,.08)}
h1{font-size:30px;line-height:1.1;margin:0 0 6px;font-weight:900}p{color:#5d7a6b;margin:0 0 8px}
label{display:block;font-size:14px;font-weight:700;color:#5d7a6b;margin:14px 0 4px}
input{width:100%;min-height:44px;font:inherit;font-size:16px;border:1.5px solid #c7dccb;border-radius:12px;padding:8px 12px;background:#fff}
button,a.b{display:block;width:100%;margin-top:20px;min-height:46px;border:0;border-radius:14px;background:#2f6b4f;color:#fff;font:inherit;font-weight:800;cursor:pointer;text-align:center;line-height:46px;text-decoration:none}
.err{color:#d9665c;font-weight:700;margin-top:10px}.tip{background:#e3f2e6;border-radius:14px;padding:10px 14px;font-size:14px;color:#5d7a6b;margin-top:14px}
</style></head><body>
<?php if ($ok): ?>
<div class="card"><h1>¡Listo!</h1><p>La base de datos quedó conectada. Ya podés entrar con <b>admin</b> o <b>Tesorera</b>.</p><a class="b" href="./">Ir al sistema</a></div>
<?php else: ?>
<form method="post" autocomplete="off">
  <h1>Configurar el sistema</h1>
  <p>Datos de la base MySQL de Hostinger (hPanel → Bases de datos). Se hace una sola vez.</p>
  <label for="db">Nombre de la base</label><input id="db" name="db" value="<?= $v('db', $defDb) ?>" required>
  <label for="us">Usuario de la base</label><input id="us" name="us" value="<?= $v('us', $defDb) ?>" required>
  <label for="pw">Clave de la base</label><input id="pw" name="pw" type="password" required>
  <label for="ka">Clave para el usuario <b>admin</b></label><input id="ka" name="ka" type="password" minlength="8" required autocomplete="new-password">
  <label for="kt">Clave para el usuario <b>Tesorera</b></label><input id="kt" name="kt" type="password" minlength="8" required autocomplete="new-password">
  <?php if ($err): ?><div class="err" role="alert"><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
  <button type="submit">Conectar y guardar</button>
  <div class="tip">Después de esto, esta página se desactiva sola.</div>
</form>
<?php endif; ?>
</body></html>

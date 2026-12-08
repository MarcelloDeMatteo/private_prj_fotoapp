<?php
declare(strict_types=1);

use FotoApp\Installer;

$token = getenv('FOTOAPP_SETUP_TOKEN');
$root = dirname(__DIR__);
$configPath = $root . '/storage/data/database.json';
if (!is_string($token) || strlen($token) < 32 || file_exists($configPath) || is_link($configPath)) {
    http_response_code(404);
    exit('Einrichtung nicht verfuegbar.');
}

require_once $root . '/src/MySqlConnection.php';
require_once $root . '/src/Installer.php';
require_once $root . '/src/LocalImportRequest.php';
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
ini_set('session.use_strict_mode', '1');
session_start();
if (!isset($_SESSION['setup_csrf'])) {
    $_SESSION['setup_csrf'] = bin2hex(random_bytes(32));
}
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $provided = (string)($_POST['setup_token'] ?? '');
    $csrf = (string)($_POST['csrf'] ?? '');
    if (!hash_equals((string)$_SESSION['setup_csrf'], $csrf) || !hash_equals($token, $provided)) {
        http_response_code(403);
        $error = 'Einrichtungsschluessel oder Sitzung ungueltig.';
    } else {
        $config = [
            'host' => trim((string)($_POST['host'] ?? '')),
            'port' => trim((string)($_POST['port'] ?? '')),
            'database' => trim((string)($_POST['database'] ?? '')),
            'user' => trim((string)($_POST['user'] ?? '')),
            'password' => (string)($_POST['db_password'] ?? ''),
        ];
        try {
            if (!empty($_POST['import_local'])) {
                $package = $root . '/storage/migration/local-import';
                if (is_link($root . '/storage/migration') || is_link($package)
                    || is_link($package . '/package.json') || !is_file($package . '/package.json')) {
                    throw new RuntimeException('Das lokale Exportpaket fehlt.');
                }
            }
            (new Installer($root . '/storage', $root . '/database/mysql.sql'))->install(
                $config,
                trim((string)($_POST['admin'] ?? '')),
                (string)($_POST['admin_password'] ?? '')
            );
            unset($_SESSION['setup_csrf']);
            session_regenerate_id(true);
            if (!empty($_POST['import_local'])) {
                try {
                    FotoApp\LocalImportRequest::enqueue($root . '/storage');
                    $_SESSION['flash'] = ['type' => 'success', 'message' => 'Lokale Uebernahme gestartet. Danach mit einem uebernommenen Benutzer anmelden.'];
                } catch (RuntimeException $error) {
                    error_log('Lokaler Importauftrag nach Einrichtung fehlgeschlagen: ' . $error->getMessage());
                    $_SESSION['flash'] = ['type' => 'danger', 'message' => 'Einrichtung abgeschlossen, aber der lokale Import konnte nicht gestartet werden. Bitte unter Servermigration erneut starten.'];
                }
            }
            header('Location: index.php?route=login', true, 303);
            exit;
        } catch (Throwable $exception) {
            $message = $exception->getMessage();
            if ($config['password'] !== '') {
                $message = str_replace($config['password'], '[redacted]', $message);
            }
            error_log('Einrichtung fehlgeschlagen: ' . $message);
            http_response_code(500);
            $error = 'Einrichtung fehlgeschlagen. Server-Log pruefen. Bei teilweiser Tabellenanlage muss die Datenbank vor einem erneuten Versuch geprueft werden.';
        }
    }
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="de">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Foto-App einrichten</title></head>
<body>
<main>
    <h1>Foto-App einrichten</h1>
    <p>Eine neue, leere MySQL-Datenbank verwenden. Der MySQL-Benutzer benoetigt Rechte zum Anlegen von Tabellen.</p>
    <?php if ($error !== ''): ?><p role="alert"><?= $escape($error) ?></p><?php endif; ?>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= $escape((string)$_SESSION['setup_csrf']) ?>">
        <p><label>Einrichtungsschluessel <input name="setup_token" type="password" required autocomplete="off"></label></p>
        <p><label>MySQL-Host <input name="host" required></label></p>
        <p><label>MySQL-Port <input name="port" type="number" min="1" max="65535" value="3306" required></label></p>
        <p><label>Datenbank <input name="database" required></label></p>
        <p><label>MySQL-Benutzer <input name="user" required></label></p>
        <p><label>MySQL-Passwort <input name="db_password" type="password" required autocomplete="new-password"></label></p>
        <p><label>Administrator <input name="admin" required></label></p>
        <p><label>Administratorpasswort (mindestens 12 Zeichen) <input name="admin_password" type="password" minlength="12" required autocomplete="new-password"></label></p>
        <p><label><input type="checkbox" name="import_local" value="1"> Vorab kopiertes lokales Exportpaket automatisch übernehmen. Der hier angelegte Administrator wird dabei durch die exportierten Benutzer ersetzt.</label></p>
        <button type="submit">Einrichtung abschliessen</button>
    </form>
</main>
</body>
</html>

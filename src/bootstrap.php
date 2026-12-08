<?php
declare(strict_types=1);

namespace FotoApp;

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/PhotoStorage.php';
require_once __DIR__ . '/PhotoRepository.php';
require_once __DIR__ . '/View.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'FotoApp\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

foreach ([APP_STORAGE, APP_DATA, APP_UPLOADS, APP_MANIFESTS, APP_BRANDING, APP_STORAGE . '/logs'] as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
}

$sessionLifetimeSeconds = (int)(getenv('FOTOAPP_SESSION_LIFETIME') ?: 60 * 60 * 24 * 14);
if ($sessionLifetimeSeconds < 1800) {
    $sessionLifetimeSeconds = 1800;
}

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);

ini_set('session.gc_maxlifetime', (string)$sessionLifetimeSeconds);
ini_set('session.cookie_lifetime', (string)$sessionLifetimeSeconds);
ini_set('session.use_strict_mode', '1');

session_set_cookie_params([
    'lifetime' => $sessionLifetimeSeconds,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (session_status() === PHP_SESSION_ACTIVE) {
    $epochPath = APP_DATA . '/auth-epoch';
    if (is_link($epochPath)) {
        throw new \RuntimeException('Sitzungsmarkierung ist unsicher.');
    }
    $epoch = '';
    if (is_file($epochPath)) {
        $content = file_get_contents($epochPath);
        if ($content === false || !preg_match('/^[a-f0-9]{64}$/D', $content)) {
            throw new \RuntimeException('Sitzungsmarkierung ist ungueltig.');
        }
        $epoch = $content;
    }
    if (($_SESSION['auth_epoch'] ?? '') !== $epoch) {
        unset($_SESSION['user_id'], $_SESSION['view_mode']);
        session_regenerate_id(true);
    }
    $_SESSION['auth_epoch'] = $epoch;
}

if (session_status() === PHP_SESSION_ACTIVE && session_id() !== '') {
    setcookie(session_name(), session_id(), [
        'expires' => time() + $sessionLifetimeSeconds,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

Config::ensureDefaultFiles();
$settings = Config::load();
$configuredTimezone = trim((string)($settings['timezone'] ?? 'Europe/Zurich'));
if ($configuredTimezone === '') {
    $configuredTimezone = 'Europe/Zurich';
}

try {
    date_default_timezone_set($configuredTimezone);
} catch (\Throwable) {
    date_default_timezone_set('Europe/Zurich');
}

Database::instance();

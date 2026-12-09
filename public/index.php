<?php
declare(strict_types=1);

$bootstrapCandidates = array_values(array_filter([
    dirname(__DIR__) . '/src/bootstrap.php',
    __DIR__ . '/../src/bootstrap.php',
    (string)($_SERVER['DOCUMENT_ROOT'] ?? '') . '/../src/bootstrap.php',
    getcwd() . '/src/bootstrap.php',
]));

$bootstrapPath = null;
foreach ($bootstrapCandidates as $candidate) {
    $resolved = realpath($candidate);
    if (is_string($resolved) && $resolved !== '' && is_file($resolved)) {
        $bootstrapPath = $resolved;
        break;
    }
}

$appRoot = $bootstrapPath !== null ? dirname($bootstrapPath, 2) : dirname(__DIR__);
$logDir = $appRoot . '/storage/logs';
$logFile = $logDir . '/php-error.log';

if (is_dir(dirname($logDir)) || @mkdir(dirname($logDir), 0777, true)) {
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0777, true);
    }
    @ini_set('log_errors', '1');
    @ini_set('error_log', $logFile);
}

function render_bootstrap_error(string $message): void
{
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
    }

    echo "Foto Scan App - Startfehler\n";
    echo $message . "\n";
    echo "Details im Server-Log: storage/logs/php-error.log\n";
}

if (PHP_VERSION_ID < 80000) {
    render_bootstrap_error('Diese Anwendung benötigt mindestens PHP 8.0 (empfohlen: 8.2+). Aktuell: ' . PHP_VERSION);
    exit;
}

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if (!$error) {
        return;
    }

    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    if (!in_array((int) ($error['type'] ?? 0), $fatalTypes, true)) {
        return;
    }

    error_log(sprintf(
        'Fatal startup error: %s in %s:%d',
        (string) ($error['message'] ?? 'unknown error'),
        (string) ($error['file'] ?? 'unknown file'),
        (int) ($error['line'] ?? 0)
    ));

    render_bootstrap_error('Ein fataler Fehler ist beim Start aufgetreten.');
});

if ($bootstrapPath === null) {
    render_bootstrap_error('Bootstrap nicht gefunden. Gepruefte Pfade: ' . implode(' | ', $bootstrapCandidates));
    exit;
}

require_once $appRoot . '/src/MaintenanceGate.php';
try {
    $cutoverLock = FotoApp\MaintenanceGate::acquire($appRoot . '/storage');
} catch (RuntimeException $error) {
    error_log('Wartungssperre: ' . $error->getMessage());
    http_response_code(503);
    header('Retry-After: 60');
    exit('Die Foto-App befindet sich in Wartung. Bitte spaeter erneut versuchen.');
}

if (getenv('FOTOAPP_SETUP_TOKEN') !== false
    && !file_exists($appRoot . '/storage/data/database.json')
    && !is_link($appRoot . '/storage/data/database.json')) {
    require __DIR__ . '/setup.php';
    exit;
}

try {
    require $bootstrapPath;
} catch (\Throwable $error) {
    error_log(sprintf('Bootstrap exception: %s in %s:%d', $error->getMessage(), $error->getFile(), $error->getLine()));
    render_bootstrap_error('Die Anwendung konnte nicht initialisiert werden.');
    exit;
}

use FotoApp\Auth;
use FotoApp\PhotoRepository;
use FotoApp\PhotoStorage;
use FotoApp\View;

function resolve_logo_path(array $config): ?string
{
    $configured = trim((string)($config['branding']['logo_path'] ?? ''));
    if ($configured !== '' && is_file($configured)) {
        return $configured;
    }

    $candidates = [
        FotoApp\APP_BRANDING . '/logo.png',
        FotoApp\APP_BRANDING . '/logo.jpg',
        FotoApp\APP_BRANDING . '/logo.jpeg',
        FotoApp\APP_BRANDING . '/logo.webp',
        FotoApp\APP_BRANDING . '/logo.gif',
    ];

    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    return null;
}

$config = FotoApp\config();
$logoPath = resolve_logo_path($config);
$logoUrl = $logoPath !== null ? FotoApp\route_url('logo') : null;
$db = FotoApp\database();
$auth = new Auth($db);
$storage = new PhotoStorage($config);
$photos = new PhotoRepository();

$route = (string)($_GET['route'] ?? 'dashboard');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($route === 'login' && $method === 'POST') {
    FotoApp\verify_csrf();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($auth->attempt($username, $password)) {
        FotoApp\flash('success', 'Login erfolgreich.');
        FotoApp\redirect('dashboard');
    }

    FotoApp\flash('danger', 'Login fehlgeschlagen.');
    FotoApp\redirect('login');
}

if ($route === 'logout') {
    $auth->logout();
    FotoApp\flash('info', 'Abgemeldet.');
    FotoApp\redirect('login');
}

if ($route === 'logo') {
    $logoPath = resolve_logo_path($config);
    if ($logoPath === null) {
        http_response_code(404);
        echo 'Logo nicht gefunden';
        return;
    }

    $realLogo = realpath($logoPath) ?: '';
    $realStorage = realpath(FotoApp\APP_STORAGE) ?: '';
    if ($realLogo === '' || $realStorage === '' || !str_starts_with($realLogo, $realStorage)) {
        http_response_code(403);
        echo 'Zugriff verweigert';
        return;
    }

    $mime = 'application/octet-stream';
    if (function_exists('mime_content_type')) {
        $detectedMime = mime_content_type($realLogo);
        if (is_string($detectedMime) && $detectedMime !== '') {
            $mime = $detectedMime;
        }
    } elseif (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $detectedMime = finfo_file($finfo, $realLogo);
            finfo_close($finfo);
            if (is_string($detectedMime) && $detectedMime !== '') {
                $mime = $detectedMime;
            }
        }
    }

    if ($mime === 'application/octet-stream') {
        $ext = strtolower(pathinfo($realLogo, PATHINFO_EXTENSION));
        $mimeByExt = [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'svg' => 'image/svg+xml',
        ];
        $mime = $mimeByExt[$ext] ?? $mime;
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string) filesize($realLogo));
    readfile($realLogo);
    return;
}

if (!$auth->check() && $route !== 'login') {
    FotoApp\redirect('login');
}

if ($method === 'POST' && in_array($route, ['scan.upload', 'photo.delete', 'order.delete', 'order.delete.group', 'photo.edit', 'admin.settings'], true)) {
    $maintenanceLock = fopen(FotoApp\APP_STORAGE . '/maintenance.lock', 'c');
    if ($maintenanceLock === false || !flock($maintenanceLock, LOCK_EX | LOCK_NB)) {
        http_response_code(503);
        header('Retry-After: 60');
        exit('Wartung läuft. Bitte später erneut versuchen.');
    }
}

$user = $auth->user();

if ($route === 'mode.switch' && $method === 'POST') {
    FotoApp\verify_csrf();
    $mode = ($_POST['mode'] ?? 'scan') === 'admin' ? 'admin' : 'scan';
    if (!$auth->isAdmin()) {
        $mode = 'scan';
    }
    $_SESSION['view_mode'] = $mode;
    FotoApp\redirect('dashboard');
}

if ($route === 'order.reset' && $method === 'POST') {
    FotoApp\verify_csrf();
    unset($_SESSION['active_order_number'], $_SESSION['active_category_code']);
    FotoApp\flash('info', 'Aktiver Auftrag zurückgesetzt. Bitte neuen Auftrag scannen.');
    FotoApp\redirect('dashboard');
}

if ($route === 'login') {
    View::render('login', [
        'appName' => $config['app_name'],
        'user' => $user,
        'isAdmin' => $auth->isAdmin(),
        'logoUrl' => $logoUrl,
    ]);
    return;
}

if ($route === 'media') {
    $manifestId = (string)($_GET['manifest'] ?? '');
    $file = (string)($_GET['file'] ?? '');
    $entry = $photos->findPhoto($manifestId, $file);
    if (!$entry) {
        http_response_code(404);
        echo 'Nicht gefunden';
        return;
    }

    $storage->streamLocalFile((string) $entry['local_path'], (string) ($entry['mime_type'] ?? 'application/octet-stream'));
    return;
}

if ($route === 'scan.upload' && $method === 'POST') {
    FotoApp\verify_csrf();
    $submittedOrder = trim((string)($_POST['order_number'] ?? ''));
    $orderNumber = $submittedOrder !== '' ? $submittedOrder : trim((string)($_SESSION['active_order_number'] ?? ''));
    $submittedCategory = trim((string)($_POST['category_code'] ?? ''));
    $categoryCode = $submittedCategory !== '' ? $submittedCategory : trim((string)($_SESSION['active_category_code'] ?? ''));
    $files = $_FILES['photos'] ?? null;

    if (function_exists('FotoApp\\app_log')) {
        $routeRequestId = function_exists('FotoApp\\app_request_id')
            ? FotoApp\app_request_id()
            : (function_exists('random_bytes') ? bin2hex(random_bytes(8)) : (string)time());
        FotoApp\app_log('upload-diagnostics', [
            'event' => 'scan_upload_route_hit',
            'request_id' => $routeRequestId,
            'content_length' => (int)($_SERVER['CONTENT_LENGTH'] ?? 0),
            'post_count' => is_array($_POST) ? count($_POST) : 0,
            'files_count' => is_array($_FILES) ? count($_FILES) : 0,
            'content_type' => (string)($_SERVER['CONTENT_TYPE'] ?? ''),
        ]);
    }

    if ($orderNumber === '') {
        FotoApp\flash('danger', 'Bitte zuerst eine Auftragsnummer eingeben.');
        FotoApp\redirect('dashboard');
    }

    $result = $storage->storeUploads($orderNumber, $categoryCode, $files, $user, $config);

    if (($result['saved_count'] ?? 0) > 0) {
        try {
            $photos->saveManifest($result['manifest']);
        } catch (\Throwable $error) {
            error_log('Speichern der Foto-Metadaten fehlgeschlagen: ' . $error->getMessage());
            if ((getenv('FOTOAPP_DB_DRIVER') ?: 'sqlite') === 'mysql') {
                try {
                    $recoveryDir = FotoApp\APP_STORAGE . '/recovery';
                    if (!is_dir($recoveryDir) && !mkdir($recoveryDir, 0770, true)) {
                        throw new \RuntimeException('Wiederherstellungsverzeichnis konnte nicht erstellt werden.');
                    }
                    $path = $recoveryDir . '/manifest-' . bin2hex(random_bytes(16)) . '.json';
                    $json = json_encode($result['manifest'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    if (file_put_contents($path, $json, LOCK_EX) === false) {
                        throw new \RuntimeException('Wiederherstellungsmanifest konnte nicht gespeichert werden.');
                    }
                    error_log('Foto-Metadaten zur Wiederherstellung gespeichert: ' . $path);
                } catch (\Throwable $recoveryError) {
                    error_log('Foto-Wiederherstellung fehlgeschlagen: ' . $recoveryError->getMessage());
                }
            }
            throw $error;
        }
    }

    $_SESSION['active_order_number'] = $orderNumber;
    $_SESSION['active_category_code'] = (string)($result['manifest']['category_code'] ?? $categoryCode);

    $savedCount = (int)($result['saved_count'] ?? 0);
    $attemptedCount = (int)($result['attempted_count'] ?? 0);
    if ($savedCount > 0) {
        FotoApp\flash('success', sprintf('%d von %d Foto(s) gespeichert.', $savedCount, $attemptedCount));
    } else {
        $hint = $attemptedCount === 0
            ? 'Es ist kein Upload in PHP angekommen (moeglich: Scanner/Browser sendet kein multipart, Proxy/Firewall blockt, oder Request zu gross).'
            : 'Dateien wurden gesendet, aber beim Verarbeiten verworfen.';
        FotoApp\flash('danger', sprintf('Kein Foto gespeichert. %s', $hint));
    }

    FotoApp\redirect('dashboard');
}

if ($route === 'order.view') {
    $manifestId = (string)($_GET['manifest'] ?? '');
    if ($manifestId !== '') {
        $manifest = $photos->getManifest($manifestId);
        if (!$manifest) {
            FotoApp\flash('danger', 'Auftrag nicht gefunden.');
            FotoApp\redirect('dashboard');
        }
    } else {
        $groupOrder = trim((string)($_GET['order'] ?? ''));
        $groupCategory = trim((string)($_GET['category'] ?? ''));
        $groupUserId = (int)($_GET['user_id'] ?? 0);
        $groupDate = trim((string)($_GET['date'] ?? ''));

        if ($groupOrder === '' || $groupUserId <= 0) {
            FotoApp\flash('danger', 'Auftrag nicht gefunden.');
            FotoApp\redirect('dashboard');
        }
        if (!$auth->isAdmin() && $groupUserId !== (int)$user['id']) {
            FotoApp\flash('danger', 'Keine Berechtigung.');
            FotoApp\redirect('dashboard');
        }

        $manifests = $photos->manifestsForGroup($groupOrder, $groupCategory, $groupUserId, $groupDate !== '' ? $groupDate : null);
        if (!$manifests) {
            FotoApp\flash('danger', 'Auftrag nicht gefunden.');
            FotoApp\redirect('dashboard');
        }

        $first = $manifests[0];
        $combinedPhotos = [];
        foreach ($manifests as $entry) {
            foreach ((array)($entry['photos'] ?? []) as $photo) {
                $photo['source_manifest_id'] = (string)($entry['manifest_id'] ?? '');
                $combinedPhotos[] = $photo;
            }
        }
        usort($combinedPhotos, static fn (array $a, array $b): int => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));

        $categoryCodes = [];
        $categoryLabels = [];
        foreach ($manifests as $entry) {
            $code = (string)($entry['category_code'] ?? '');
            if ($code === '') {
                continue;
            }
            $label = (string)($entry['category_label'] ?? ($config['categories'][$code]['label'] ?? $code));
            $categoryCodes[$code] = true;
            $categoryLabels[$code] = $label;
        }
        $categoryCodeList = array_keys($categoryCodes);
        sort($categoryCodeList);

        $categoryLabelParts = [];
        foreach ($categoryCodeList as $code) {
            $categoryLabelParts[] = $code . ' - ' . ($categoryLabels[$code] ?? $code);
        }

        $displayCategoryCode = count($categoryCodeList) === 1 ? $categoryCodeList[0] : 'MIX';
        $displayCategoryLabel = count($categoryLabelParts) > 0
            ? implode(', ', $categoryLabelParts)
            : (string)($first['category_label'] ?? ($config['categories'][$groupCategory]['label'] ?? $groupCategory));

        $manifest = [
            'manifest_id' => '',
            'order_number' => $groupOrder,
            'category_code' => $displayCategoryCode,
            'category_label' => $displayCategoryLabel,
            'username' => (string)($first['username'] ?? ''),
            'user_id' => $groupUserId,
            'photos' => $combinedPhotos,
        ];
    }

    View::render('order_view', [
        'appName' => $config['app_name'],
        'user' => $user,
        'manifest' => $manifest,
        'isAdmin' => $auth->isAdmin(),
        'categories' => $config['categories'],
        'csrf' => FotoApp\csrf_token(),
        'logoUrl' => $logoUrl,
    ]);
    return;
}

if ($route === 'photo.delete' && $method === 'POST') {
    FotoApp\verify_csrf();
    $manifestId = (string)($_POST['manifest_id'] ?? '');
    $photoId = (string)($_POST['photo_id'] ?? '');
    if (!$auth->isAdmin()) {
        FotoApp\flash('danger', 'Keine Berechtigung.');
        FotoApp\redirect('dashboard');
    }
    $photos->deletePhoto($manifestId, $photoId, $storage);
    FotoApp\flash('success', 'Foto gelöscht.');
    FotoApp\redirect('order.view&manifest=' . urlencode($manifestId));
}

if ($route === 'order.delete' && $method === 'POST') {
    FotoApp\verify_csrf();
    if (!$auth->isAdmin()) {
        FotoApp\flash('danger', 'Keine Berechtigung.');
        FotoApp\redirect('dashboard');
    }

    $manifestId = (string)($_POST['manifest_id'] ?? '');
    if ($manifestId === '') {
        FotoApp\flash('danger', 'Auftrag nicht gefunden.');
        FotoApp\redirect('search');
    }

    $photos->deleteManifest($manifestId, $storage);
    FotoApp\flash('success', 'Auftrag gelöscht.');
    FotoApp\redirect('search');
}

if ($route === 'order.delete.group' && $method === 'POST') {
    FotoApp\verify_csrf();
    if (!$auth->isAdmin()) {
        FotoApp\flash('danger', 'Keine Berechtigung.');
        FotoApp\redirect('dashboard');
    }

    $groupOrder = trim((string)($_POST['order'] ?? ''));
    $groupCategory = trim((string)($_POST['category'] ?? ''));
    $groupUserId = (int)($_POST['user_id'] ?? 0);
    if ($groupOrder === '' || $groupUserId <= 0) {
        FotoApp\flash('danger', 'Auftrag nicht gefunden.');
        FotoApp\redirect('search');
    }

    $manifests = $photos->manifestsForGroup($groupOrder, $groupCategory, $groupUserId);
    if (!$manifests) {
        FotoApp\flash('danger', 'Auftrag nicht gefunden.');
        FotoApp\redirect('search');
    }

    foreach ($manifests as $entry) {
        $photos->deleteManifest((string)($entry['manifest_id'] ?? ''), $storage);
    }

    FotoApp\flash('success', sprintf('%d Auftragseintrag/-einträge gelöscht.', count($manifests)));
    FotoApp\redirect('search');
}

if ($route === 'photo.edit' && $method === 'POST') {
    FotoApp\verify_csrf();
    if (!$auth->isAdmin()) {
        FotoApp\flash('danger', 'Keine Berechtigung.');
        FotoApp\redirect('dashboard');
    }
    $manifestId = (string)($_POST['manifest_id'] ?? '');
    $photoId = (string)($_POST['photo_id'] ?? '');
    $newOrder = trim((string)($_POST['order_number'] ?? ''));
    $newCategory = trim((string)($_POST['category_code'] ?? ''));
    $photos->updatePhoto($manifestId, $photoId, $newOrder, $newCategory, $config, $storage);
    FotoApp\flash('success', 'Foto aktualisiert.');
    FotoApp\redirect('order.view&manifest=' . urlencode($manifestId));
}

if ($route === 'search') {
    $query = trim((string)($_GET['q'] ?? ''));
    $category = trim((string)($_GET['category'] ?? ''));
    $owner = trim((string)($_GET['owner'] ?? ''));
    $hasFilters = $query !== '' || $category !== '' || $owner !== '';
    $page = max(1, min(100000, (int)($_GET['page'] ?? 1)));
    $searchPage = $photos->searchPage($query, $category, $owner, $auth->isAdmin() ? null : (int) $user['id'], $page, 10);

    View::render('search', [
        'appName' => $config['app_name'],
        'user' => $user,
        'results' => $searchPage['results'],
        'hasFilters' => $hasFilters,
        'hasNext' => $searchPage['hasNext'],
        'page' => $page,
        'query' => $query,
        'category' => $category,
        'owner' => $owner,
        'categories' => $config['categories'],
        'csrf' => FotoApp\csrf_token(),
        'isAdmin' => $auth->isAdmin(),
        'logoUrl' => $logoUrl,
    ]);
    return;
}

if ($route === 'admin.users') {
    $auth->requireAdmin();
    if ($method === 'POST') {
        FotoApp\verify_csrf();
        $action = (string)($_POST['action'] ?? 'create');
        $id = (int)($_POST['user_id'] ?? 0);
        try {
            if ($action === 'create') {
                $db->createUser(trim((string)($_POST['username'] ?? '')), (string)($_POST['password'] ?? ''), (string)($_POST['role'] ?? 'user'));
                FotoApp\flash('success', 'Benutzer angelegt.');
            } elseif ($action === 'update') {
                $db->updateUser($id, trim((string)($_POST['username'] ?? '')), (string)($_POST['password'] ?? ''), (string)($_POST['role'] ?? 'user'));
                FotoApp\flash('success', 'Benutzer gespeichert.');
            } elseif ($action === 'toggle') {
                $target = $db->findUserById($id);
                if ($target) {
                    $isDisabling = (int)$target['active'] === 1;
                    $isLastActiveAdmin = $target['role'] === 'admin' && $isDisabling && $db->countActiveAdmins() <= 1;
                    if ($isLastActiveAdmin) {
                        FotoApp\flash('danger', 'Der letzte aktive Admin kann nicht deaktiviert werden.');
                    } else {
                        $db->toggleUser($id);
                        FotoApp\flash('success', 'Benutzerstatus geändert.');
                    }
                }
            } elseif ($action === 'delete') {
                if ($id === (int)$user['id']) {
                    FotoApp\flash('danger', 'Du kannst deinen eigenen Benutzer nicht löschen.');
                } else {
                    $target = $db->findUserById($id);
                    $isLastActiveAdmin = $target && $target['role'] === 'admin' && (int)$target['active'] === 1 && $db->countActiveAdmins() <= 1;
                    if ($isLastActiveAdmin) {
                        FotoApp\flash('danger', 'Der letzte aktive Admin kann nicht gelöscht werden.');
                    } else {
                        $db->deleteUser($id);
                        FotoApp\flash('success', 'Benutzer gelöscht.');
                    }
                }
            }
        } catch (\Throwable $error) {
            FotoApp\flash('danger', 'Aktion fehlgeschlagen: ' . $error->getMessage());
        }
        FotoApp\redirect('admin.users');
    }

    View::render('admin_users', [
        'appName' => $config['app_name'],
        'user' => $user,
        'users' => $db->allUsers(),
        'csrf' => FotoApp\csrf_token(),
        'logoUrl' => $logoUrl,
    ]);
    return;
}

if ($route === 'admin.categories') {
    $auth->requireAdmin();
    if ($method === 'POST') {
        FotoApp\verify_csrf();
        $action = (string)($_POST['action'] ?? '');
        $categories = (array)($config['categories'] ?? []);

        if ($action === 'create') {
            $code = strtoupper(trim((string)($_POST['code'] ?? '')));
            $label = trim((string)($_POST['label'] ?? ''));
            $isDefault = !empty($_POST['is_default']);

            if ($code === '' || $label === '') {
                FotoApp\flash('danger', 'Code und Bezeichnung sind erforderlich.');
                FotoApp\redirect('admin.categories');
            }
            if (isset($categories[$code])) {
                FotoApp\flash('danger', 'Kategorie-Code existiert bereits.');
                FotoApp\redirect('admin.categories');
            }

            if ($isDefault) {
                foreach ($categories as $existingCode => $existingCategory) {
                    $categories[$existingCode]['is_default'] = false;
                }
            }

            $categories[$code] = [
                'label' => $label,
                'is_default' => $isDefault,
            ];
            $config['categories'] = $categories;
            FotoApp\save_settings($config);
            FotoApp\flash('success', 'Kategorie angelegt.');
        } elseif ($action === 'update') {
            $originalCode = strtoupper(trim((string)($_POST['original_code'] ?? '')));
            $newCode = strtoupper(trim((string)($_POST['code'] ?? '')));
            $label = trim((string)($_POST['label'] ?? ''));
            $isDefault = !empty($_POST['is_default']);

            if ($originalCode === '' || !isset($categories[$originalCode])) {
                FotoApp\flash('danger', 'Kategorie nicht gefunden.');
                FotoApp\redirect('admin.categories');
            }
            if ($newCode === '' || $label === '') {
                FotoApp\flash('danger', 'Code und Bezeichnung sind erforderlich.');
                FotoApp\redirect('admin.categories');
            }
            if ($newCode !== $originalCode && isset($categories[$newCode])) {
                FotoApp\flash('danger', 'Neuer Kategorie-Code existiert bereits.');
                FotoApp\redirect('admin.categories');
            }

            $updatedCategory = [
                'label' => $label,
                'is_default' => $isDefault,
            ];

            if ($newCode !== $originalCode) {
                unset($categories[$originalCode]);
            }
            $categories[$newCode] = $updatedCategory;

            if ($isDefault) {
                foreach ($categories as $existingCode => $existingCategory) {
                    $categories[$existingCode]['is_default'] = ($existingCode === $newCode);
                }
            }

            $config['categories'] = $categories;
            FotoApp\save_settings($config);
            FotoApp\flash('success', 'Kategorie gespeichert.');
        } elseif ($action === 'delete') {
            $code = strtoupper(trim((string)($_POST['code'] ?? '')));
            if ($code === '' || !isset($categories[$code])) {
                FotoApp\flash('danger', 'Kategorie nicht gefunden.');
                FotoApp\redirect('admin.categories');
            }
            if (count($categories) <= 1) {
                FotoApp\flash('danger', 'Mindestens eine Kategorie muss bestehen bleiben.');
                FotoApp\redirect('admin.categories');
            }

            $wasDefault = !empty($categories[$code]['is_default']);
            unset($categories[$code]);

            if ($wasDefault) {
                $firstCode = array_key_first($categories);
                if ($firstCode !== null) {
                    $categories[$firstCode]['is_default'] = true;
                }
            }

            $config['categories'] = $categories;
            FotoApp\save_settings($config);
            FotoApp\flash('success', 'Kategorie gelöscht.');
        } else {
            FotoApp\flash('danger', 'Unbekannte Aktion.');
        }

        FotoApp\redirect('admin.categories');
    }

    View::render('admin_categories', [
        'appName' => $config['app_name'],
        'user' => $user,
        'categories' => $config['categories'],
        'csrf' => FotoApp\csrf_token(),
        'logoUrl' => $logoUrl,
    ]);
    return;
}

if (in_array($route, ['admin.migration.detect', 'admin.migration.browse'], true) && $method === 'POST') {
    $auth->requireAdmin();
    FotoApp\verify_csrf();
    header('Content-Type: application/json; charset=utf-8');
    $password = (string)($_POST['migration_password'] ?? '');
    try {
        require_once __DIR__ . '/../vendor/autoload.php';
        $connection = FotoApp\MigrationConfig::connection([
            'protocol' => $_POST['migration_protocol'] ?? '',
            'host' => $_POST['migration_host'] ?? '',
            'port' => $_POST['migration_port'] ?? '',
            'username' => $_POST['migration_username'] ?? '',
            'password' => $password,
            'fingerprint' => $_POST['migration_fingerprint'] ?? '',
        ]);
        $password = $connection['password'];
        $source = new FotoApp\MigrationSource($connection);
        $finder = new FotoApp\MigrationPathFinder([$source, 'entries']);
        $result = $route === 'admin.migration.detect'
            ? $finder->find((string)($_POST['migration_search_root'] ?? '/'))
            : $finder->browse((string)($_POST['migration_browse_path'] ?? '/'));
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        $message = $password === '' ? $error->getMessage() : str_replace($password, '[redacted]', $error->getMessage());
        error_log('Migrationspfade: ' . $message);
        http_response_code(400);
        echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
    return;
}

if ($route === 'admin.migration' && $method === 'POST') {
    $auth->requireAdmin();
    FotoApp\verify_csrf();
    try {
        if (($_POST['action'] ?? '') === 'save-connection') {
            FotoApp\MigrationConfig::saveConnection([
                'protocol' => $_POST['migration_protocol'] ?? '',
                'host' => $_POST['migration_host'] ?? '',
                'port' => $_POST['migration_port'] ?? '',
                'username' => $_POST['migration_username'] ?? '',
                'password' => $_POST['migration_password'] ?? '',
                'fingerprint' => $_POST['migration_fingerprint'] ?? '',
            ]);
            FotoApp\flash('success', 'Verbindung gespeichert. Bitte Quellpfade pruefen; fuer SFTP ist vor der Verbindung ein Fingerprint erforderlich.');
        } elseif (($_POST['action'] ?? '') === 'save') {
            FotoApp\MigrationConfig::save([
                'enabled' => !empty($_POST['migration_enabled']),
                'protocol' => $_POST['migration_protocol'] ?? '',
                'host' => $_POST['migration_host'] ?? '',
                'port' => $_POST['migration_port'] ?? '',
                'username' => $_POST['migration_username'] ?? '',
                'password' => $_POST['migration_password'] ?? '',
                'fingerprint' => $_POST['migration_fingerprint'] ?? '',
                'storage_path' => $_POST['migration_storage_path'] ?? '',
                'uploads_path' => $_POST['migration_uploads_path'] ?? '',
                'schedule_type' => $_POST['migration_schedule_type'] ?? 'daily',
                'schedule_time' => $_POST['migration_schedule_time'] ?? '02:00',
                'schedule_date' => $_POST['migration_schedule_date'] ?? '',
                'final_cutover' => !empty($_POST['migration_final_cutover']),
                'source_stopped' => !empty($_POST['migration_source_stopped']),
                'source_backend_confirm' => !empty($_POST['migration_source_backend_confirm']),
                'user_source' => $_POST['migration_user_source'] ?? 'auto',
            ]);
            FotoApp\flash('success', 'Migrationseinstellungen gespeichert.');
        } elseif (($_POST['action'] ?? '') === 'local-import') {
            if (empty($_POST['local_import_confirm'])) {
                throw new \RuntimeException('Bitte das Ersetzen der Zieldaten bestaetigen.');
            }
            FotoApp\LocalImportRequest::enqueue(FotoApp\APP_STORAGE);
            FotoApp\flash('success', 'Lokale Uebernahme beauftragt. Sie werden danach abgemeldet.');
        } elseif (($_POST['action'] ?? '') === 'test') {
            if (empty($_POST['test_import_confirm'])) {
                throw new \RuntimeException('Bitte die Uebernahme der Testauftraege in die laufende App bestaetigen.');
            }
            $migration = FotoApp\MigrationConfig::load();
            if (empty($migration['host']) || empty($migration['password'])
                || empty($migration['storage_path']) || empty($migration['uploads_path'])) {
                throw new \RuntimeException('Bitte zuerst Verbindung und beide Quellpfade in den Migrationseinstellungen speichern.');
            }
            $lockPath = FotoApp\APP_DATA . '/migration.lock';
            $request = FotoApp\APP_DATA . '/migration-test.request';
            if (is_link($lockPath) || is_link($request)) {
                throw new \RuntimeException('Unsicherer Pfad fuer den Testauftrag.');
            }
            $migrationLock = fopen($lockPath, 'c');
            if ($migrationLock === false || !flock($migrationLock, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException('Eine Migration laeuft bereits.');
            }
            try {
                if (file_exists($request) || is_link($request)) {
                    throw new \RuntimeException('Ein Testauftrag besteht bereits.');
                }
                if (file_put_contents($request, date('c'), LOCK_EX) === false) {
                    throw new \RuntimeException('Testauftrag konnte nicht gespeichert werden.');
                }
            } finally {
                fclose($migrationLock);
            }
            FotoApp\flash('success', 'Testmigration beauftragt. Der Status erscheint nach kurzer Zeit hier.');
        } else {
            throw new \RuntimeException('Unbekannte Migrationsaktion.');
        }
    } catch (\RuntimeException|\JsonException $error) {
        error_log('Migrationseinstellungen: ' . $error->getMessage());
        FotoApp\flash('danger', $error->getMessage());
    }
    FotoApp\redirect('admin.migration');
}

if ($route === 'admin.migration.status' && $method === 'GET') {
    $auth->requireAdmin();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(FotoApp\MigrationStatus::read(FotoApp\APP_DATA), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    return;
}

if ($route === 'admin.migration' && $method === 'GET') {
    $auth->requireAdmin();
    $migrationConfig = FotoApp\MigrationConfig::load();
    $migrationStatuses = FotoApp\MigrationStatus::read(FotoApp\APP_DATA);
    View::render('admin_migration', [
        'appName' => $config['app_name'],
        'user' => $user,
        'csrf' => FotoApp\csrf_token(),
        'logoUrl' => $logoUrl,
        'migrationConfig' => $migrationConfig,
        'migrationStatuses' => $migrationStatuses,
    ]);
    return;
}

if ($route === 'admin.settings') {
    $auth->requireAdmin();
    $tab = (string)($_GET['tab'] ?? 'general');
    if (!in_array($tab, ['general', 'retention'], true)) {
        http_response_code(400);
        exit('Unbekannter Einstellungsbereich.');
    }
    if ($method === 'POST') {
        FotoApp\verify_csrf();
        if ($tab === 'retention') {
            $retentionEnabled = !empty($_POST['retention_enabled']);
            $retentionDays = filter_var($_POST['retention_days'] ?? null, FILTER_VALIDATE_INT);
            if ($retentionDays === false || $retentionDays === null || $retentionDays < 1 || $retentionDays > 36500) {
                FotoApp\flash('danger', 'Die Aufbewahrungsdauer muss zwischen 1 und 36500 Tagen liegen.');
                FotoApp\redirect('admin.settings&tab=retention');
            }
            try {
                $retentionTime = FotoApp\RetentionSchedule::time(['time' => $_POST['retention_time'] ?? null]);
            } catch (RuntimeException $error) {
                FotoApp\flash('danger', $error->getMessage());
                FotoApp\redirect('admin.settings&tab=retention');
            }
            if ($retentionEnabled && (getenv('FOTOAPP_DB_DRIVER') ?: 'sqlite') !== 'mysql') {
                FotoApp\flash('danger', 'Die automatische Löschung benötigt die MySQL-Datenbank.');
                FotoApp\redirect('admin.settings&tab=retention');
            }
            $config['retention'] = ['enabled' => $retentionEnabled, 'days' => $retentionDays, 'time' => $retentionTime];
            FotoApp\save_settings($config);
            FotoApp\flash('success', 'Einstellungen gespeichert.');
            FotoApp\redirect('admin.settings&tab=retention');
        }
        $config['app_name'] = trim((string)($_POST['app_name'] ?? $config['app_name']));
        $timerEnabled = !empty($_POST['scan_timer_enabled']);
        $timerSeconds = (int)($_POST['scan_timer_seconds'] ?? ($config['scan_timer']['seconds'] ?? 60));
        if ($timerSeconds < 5) {
            $timerSeconds = 5;
        }
        if ($timerSeconds > 3600) {
            $timerSeconds = 3600;
        }
        $config['scan_timer'] = [
            'enabled' => $timerEnabled,
            'seconds' => $timerSeconds,
        ];
        $logoFile = $_FILES['company_logo'] ?? null;
        if (is_array($logoFile) && (($logoFile['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK)) {
            $tmp = (string)($logoFile['tmp_name'] ?? '');
            if (is_uploaded_file($tmp)) {
                $mime = '';
                if (function_exists('mime_content_type')) {
                    $detectedMime = mime_content_type($tmp);
                    if (is_string($detectedMime)) {
                        $mime = $detectedMime;
                    }
                } elseif (function_exists('finfo_open')) {
                    $finfo = finfo_open(FILEINFO_MIME_TYPE);
                    if ($finfo) {
                        $detectedMime = finfo_file($finfo, $tmp);
                        finfo_close($finfo);
                        if (is_string($detectedMime)) {
                            $mime = $detectedMime;
                        }
                    }
                }

                if ($mime === '') {
                    $extensionFromName = strtolower(pathinfo((string)($logoFile['name'] ?? ''), PATHINFO_EXTENSION));
                    $mimeFromExtension = [
                        'png' => 'image/png',
                        'jpg' => 'image/jpeg',
                        'jpeg' => 'image/jpeg',
                        'webp' => 'image/webp',
                        'gif' => 'image/gif',
                    ];
                    $mime = $mimeFromExtension[$extensionFromName] ?? '';
                }

                $extensions = [
                    'image/png' => 'png',
                    'image/jpeg' => 'jpg',
                    'image/webp' => 'webp',
                    'image/gif' => 'gif',
                ];
                if (isset($extensions[$mime])) {
                    $newPath = FotoApp\APP_BRANDING . '/logo.' . $extensions[$mime];
                    $oldPath = (string)($config['branding']['logo_path'] ?? '');
                    if ($oldPath !== '' && is_file($oldPath) && $oldPath !== $newPath) {
                        unlink($oldPath);
                    }
                    move_uploaded_file($tmp, $newPath);
                    $config['branding']['logo_path'] = $newPath;
                }
            }
        }

        FotoApp\save_settings($config);
        FotoApp\flash('success', 'Einstellungen gespeichert.');
        FotoApp\redirect('admin.settings');
    }

    $retentionStatusFile = FotoApp\APP_DATA . '/retention-status.json';
    $retentionStatus = null;
    if (is_file($retentionStatusFile)) {
        $retentionStatus = json_decode((string)file_get_contents($retentionStatusFile), true);
        if (!is_array($retentionStatus)) {
            $retentionStatus = ['state' => 'invalid'];
        }
    }
    View::render('admin_settings', [
        'appName' => $config['app_name'],
        'user' => $user,
        'config' => $config,
        'csrf' => FotoApp\csrf_token(),
        'logoUrl' => $logoUrl,
        'retentionStatus' => $retentionStatus,
        'tab' => $tab,
    ]);
    return;
}

if ($route === 'admin.logs') {
    $auth->requireAdmin();

    $logPath = FotoApp\APP_STORAGE . '/logs/upload-diagnostics.log';
    $filterRequestId = trim((string)($_GET['request_id'] ?? ''));
    $filterStatus = trim((string)($_GET['status'] ?? ''));
    $filterErrorLabel = trim((string)($_GET['error_label'] ?? ''));
    $filterIp = trim((string)($_GET['ip'] ?? ''));
    $filterFrom = trim((string)($_GET['from'] ?? ''));
    $filterTo = trim((string)($_GET['to'] ?? ''));
    $filterFailuresOnly = !empty($_GET['failures_only']);
    $export = trim((string)($_GET['export'] ?? ''));

    $fromTs = $filterFrom !== '' ? strtotime($filterFrom) : null;
    $toTs = $filterTo !== '' ? strtotime($filterTo) : null;
    if ($toTs !== null) {
        $toTs += 59;
    }

    $rows = [];
    if (is_file($logPath)) {
        $lines = file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        for ($index = count($lines) - 1; $index >= 0; $index--) {
            $line = (string)$lines[$index];
            $decoded = json_decode($line, true);
            if (!is_array($decoded)) {
                continue;
            }

            $context = is_array($decoded['context'] ?? null) ? $decoded['context'] : [];
            $timestamp = (string)($decoded['ts'] ?? '');
            $status = (string)($context['status'] ?? '');
            $event = (string)($context['event'] ?? '');
            $requestId = (string)($decoded['request_id'] ?? ($context['request_id'] ?? ''));
            $errorLabel = (string)($context['error_label'] ?? '');
            $ip = (string)($decoded['remote_addr'] ?? '');
            $userAgent = (string)($decoded['user_agent'] ?? '');
            $orderNumber = (string)($context['order_number'] ?? '');
            $username = (string)($context['username'] ?? '');
            $fileName = (string)($context['file_name'] ?? ($context['original_name'] ?? ''));
            $size = (int)($context['size'] ?? 0);

            if ($filterRequestId !== '' && stripos($requestId, $filterRequestId) === false) {
                continue;
            }
            if ($filterStatus !== '' && strcasecmp($status, $filterStatus) !== 0) {
                continue;
            }
            if ($filterErrorLabel !== '' && strcasecmp($errorLabel, $filterErrorLabel) !== 0) {
                continue;
            }
            if ($filterIp !== '' && stripos($ip, $filterIp) === false) {
                continue;
            }
            if ($filterFailuresOnly && $status !== '' && str_starts_with($status, 'failed_') === false) {
                continue;
            }

            if ($fromTs !== null || $toTs !== null) {
                $entryTs = strtotime($timestamp);
                if ($entryTs === false) {
                    continue;
                }
                if ($fromTs !== null && $entryTs < $fromTs) {
                    continue;
                }
                if ($toTs !== null && $entryTs > $toTs) {
                    continue;
                }
            }

            $rows[] = [
                'ts' => $timestamp,
                'request_id' => $requestId,
                'event' => $event,
                'status' => $status,
                'error_label' => $errorLabel,
                'order_number' => $orderNumber,
                'username' => $username,
                'ip' => $ip,
                'user_agent' => $userAgent,
                'file_name' => $fileName,
                'size' => $size,
            ];
        }
    }

    if ($export === 'csv') {
        if (!headers_sent()) {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="upload_diagnostics_export.csv"');
        }
        $out = fopen('php://output', 'w');
        if ($out !== false) {
            fputcsv($out, ['ts', 'request_id', 'event', 'status', 'error_label', 'order_number', 'username', 'ip', 'user_agent', 'file_name', 'size']);
            foreach ($rows as $row) {
                fputcsv($out, [
                    $row['ts'],
                    $row['request_id'],
                    $row['event'],
                    $row['status'],
                    $row['error_label'],
                    $row['order_number'],
                    $row['username'],
                    $row['ip'],
                    $row['user_agent'],
                    $row['file_name'],
                    (string)$row['size'],
                ]);
            }
            fclose($out);
        }
        return;
    }

    $displayRows = array_slice($rows, 0, 200);

    View::render('admin_logs', [
        'appName' => $config['app_name'],
        'user' => $user,
        'logoUrl' => $logoUrl,
        'rows' => $displayRows,
        'totalRows' => count($rows),
        'logExists' => is_file($logPath),
        'logPath' => $logPath,
        'filters' => [
            'request_id' => $filterRequestId,
            'status' => $filterStatus,
            'error_label' => $filterErrorLabel,
            'ip' => $filterIp,
            'from' => $filterFrom,
            'to' => $filterTo,
            'failures_only' => $filterFailuresOnly,
        ],
    ]);
    return;
}

$mode = $_SESSION['view_mode'] ?? 'scan';
if ($mode !== 'admin') {
    $mode = 'scan';
}

View::render($mode === 'admin' && $auth->isAdmin() ? 'dashboard_admin' : 'dashboard_scan', [
    'appName' => $config['app_name'],
    'user' => $user,
    'categories' => $config['categories'],
    'defaultCategory' => FotoApp\default_category($config),
    'recent' => $photos->recentForUser($auth->isAdmin() ? null : (int) $user['id'], !$auth->isAdmin()),
    'csrf' => FotoApp\csrf_token(),
    'isAdmin' => $auth->isAdmin(),
    'mode' => $mode,
    'logoUrl' => $logoUrl,
    'activeOrderNumber' => (string)($_SESSION['active_order_number'] ?? ''),
    'activeCategoryCode' => (string)($_SESSION['active_category_code'] ?? ''),
    'scanTimerEnabled' => !empty($config['scan_timer']['enabled']),
    'scanTimerSeconds' => (int)($config['scan_timer']['seconds'] ?? 60),
]);

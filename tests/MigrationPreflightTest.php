<?php
declare(strict_types=1);

use FotoApp\MigrationPreflight;

require __DIR__ . '/../src/MigrationPreflight.php';

$stage = sys_get_temp_dir() . '/fotoapp-preflight-' . bin2hex(random_bytes(8));
$directories = [$stage, $stage . '/storage', $stage . '/storage/data', $stage . '/storage/manifests', $stage . '/uploads'];
foreach ($directories as $directory) {
    if (!mkdir($directory)) {
        throw new RuntimeException('Testverzeichnis konnte nicht erstellt werden.');
    }
}
$database = null;
$manifestPath = $stage . '/storage/manifests/order.json';
$photoPath = $stage . '/uploads/photo.jpg';
try {
    $database = new PDO('sqlite:' . $stage . '/storage/app.sqlite');
    $database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $database->exec((string)file_get_contents(__DIR__ . '/../database/schema.sql'));
    $insert = $database->prepare('INSERT INTO users (id, username, password_hash, role, active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $insert->execute([42, 'admin', password_hash('fixture-password', PASSWORD_DEFAULT), 'admin', 1, '2026-01-01', '2026-01-01']);
    $manifest = [
        'manifest_id' => 'order',
        'user_id' => 42,
        'photos' => [['file_name' => 'photo.jpg', 'local_path' => '/old/server/uploads/photo.jpg']],
    ];
    file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
    file_put_contents($photoPath, 'fixture');
    $check = new MigrationPreflight($stage);
    if ($check->inspect() !== ['users' => 1, 'manifests' => 1, 'photos' => 1]) {
        throw new RuntimeException('Zaehler der Vorpruefung stimmen nicht.');
    }
    $jsonUser = $database->query('SELECT id, username, password_hash, role, active, created_at, updated_at FROM users')->fetch(PDO::FETCH_ASSOC);
    $jsonUser['username'] = 'json-admin';
    $usersPath = $stage . '/storage/data/users.json';
    file_put_contents($usersPath, json_encode([$jsonUser], JSON_THROW_ON_ERROR));
    try {
        $check->inspect();
        throw new RuntimeException('Abweichende Benutzerquellen wurden akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'unterschiedliche Benutzer')) {
            throw $error;
        }
    }
    if ((new MigrationPreflight($stage, 'json'))->users()[0]['username'] !== 'json-admin'
        || (new MigrationPreflight($stage, 'sqlite'))->users()[0]['username'] !== 'admin') {
        throw new RuntimeException('Auswahl der Benutzerquelle stimmt nicht.');
    }
    unlink($usersPath);
    file_put_contents($stage . '/storage/data/database.json', '{}');
    try {
        $check->inspect();
        throw new RuntimeException('MySQL-Quelle wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'MySQL-Konfiguration')) {
            throw $error;
        }
    }
    unlink($stage . '/storage/data/database.json');
    unlink($photoPath);
    try {
        $check->inspect();
        throw new RuntimeException('Fehlendes Foto wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'Fotodatei fehlt')) {
            throw $error;
        }
    }
    file_put_contents($photoPath, 'fixture');
    $manifest['user_id'] = 999;
    file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
    try {
        $check->inspect();
        throw new RuntimeException('Unbekannter Benutzer wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'unbekannten Benutzer')) {
            throw $error;
        }
    }
    echo "MigrationPreflightTest erfolgreich\n";
} finally {
    $insert = null;
    $database = null;
    foreach ([$manifestPath, $photoPath, $stage . '/storage/app.sqlite', $stage . '/storage/data/users.json', $stage . '/storage/data/database.json'] as $file) {
        if (is_file($file) && !unlink($file)) {
            throw new RuntimeException('Testdatei konnte nicht entfernt werden.');
        }
    }
    foreach (array_reverse($directories) as $directory) {
        if (is_dir($directory) && !rmdir($directory)) {
            throw new RuntimeException('Testverzeichnis konnte nicht entfernt werden.');
        }
    }
}

<?php
declare(strict_types=1);

$directory = sys_get_temp_dir() . '/fotoapp-path-test-' . bin2hex(random_bytes(8));
if (!mkdir($directory)) {
    throw new RuntimeException('Testverzeichnis konnte nicht erstellt werden.');
}

define('FotoApp\APP_UPLOADS', $directory);
require __DIR__ . '/../src/PhotoStorage.php';

try {
    $storage = new FotoApp\PhotoStorage([]);
    $original = $directory . '/photo.jpg';
    $renamed = $directory . '/renamed.jpg';
    file_put_contents($original, 'test image');

    ob_start();
    $storage->streamLocalFile('/old/server/uploads/photo.jpg', 'image/jpeg');
    $content = ob_get_clean();
    if ($content !== 'test image') {
        throw new RuntimeException('Alter Fotopfad konnte nicht gelesen werden.');
    }

    $storage->renameLocalFile('C:\old\uploads\photo.jpg', $renamed);
    if (is_file($original) || !is_file($renamed)) {
        throw new RuntimeException('Alter Fotopfad konnte nicht umbenannt werden.');
    }

    $storage->deleteLocalFile('/old/server/uploads/renamed.jpg');
    if (is_file($renamed)) {
        throw new RuntimeException('Alter Fotopfad konnte nicht geloescht werden.');
    }

    echo "PhotoStoragePathTest erfolgreich\n";
} finally {
    foreach ([$directory . '/photo.jpg', $directory . '/renamed.jpg'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($directory);
}

<?php
declare(strict_types=1);

use FotoApp\MaintenanceGate;

require __DIR__ . '/../src/MaintenanceGate.php';

$storage = sys_get_temp_dir() . '/fotoapp-gate-' . bin2hex(random_bytes(8));
if (!mkdir($storage)) {
    throw new RuntimeException('Testverzeichnis konnte nicht erstellt werden.');
}
$shared = null;
$exclusive = null;
try {
    $shared = MaintenanceGate::acquire($storage);
    try {
        $exclusive = MaintenanceGate::acquire($storage, true);
        throw new RuntimeException('Gleichzeitige Uebernahme wurde akzeptiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'Datenuebernahme laeuft')) {
            throw $error;
        }
    }
    fclose($shared);
    $shared = null;
    $exclusive = MaintenanceGate::acquire($storage, true);
    fclose($exclusive);
    $exclusive = null;
    file_put_contents($storage . '/cutover.json', '{}');
    try {
        MaintenanceGate::acquire($storage);
        throw new RuntimeException('Unterbrochene Uebernahme wurde nicht blockiert.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'muss geprueft werden')) {
            throw $error;
        }
    }
    echo "MaintenanceGateTest erfolgreich\n";
} finally {
    foreach ([$shared, $exclusive] as $lock) {
        if (is_resource($lock)) {
            fclose($lock);
        }
    }
    foreach ([$storage . '/cutover.json', $storage . '/cutover.lock'] as $file) {
        if (is_file($file) && !unlink($file)) {
            throw new RuntimeException('Testdatei konnte nicht entfernt werden.');
        }
    }
    if (!rmdir($storage)) {
        throw new RuntimeException('Testverzeichnis konnte nicht entfernt werden.');
    }
}

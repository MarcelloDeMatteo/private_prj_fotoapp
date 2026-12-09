<?php
declare(strict_types=1);
?>
<div class="card">
    <div class="card-body p-4">
        <h1 class="h4 mb-3">Einstellungen</h1>
        <nav class="nav nav-tabs mb-4" aria-label="Einstellungen">
            <a class="nav-link <?= $tab === 'general' ? 'active' : '' ?>" href="<?= htmlspecialchars(FotoApp\route_url('admin.settings&tab=general'), ENT_QUOTES, 'UTF-8') ?>">Allgemein</a>
            <a class="nav-link <?= $tab === 'retention' ? 'active' : '' ?>" href="<?= htmlspecialchars(FotoApp\route_url('admin.settings&tab=retention'), ENT_QUOTES, 'UTF-8') ?>">Foto-Aufbewahrung</a>
        </nav>
        <?php if ($tab === 'general'): ?>
            <form method="post" enctype="multipart/form-data" action="<?= htmlspecialchars(FotoApp\route_url('admin.settings&tab=general'), ENT_QUOTES, 'UTF-8') ?>" class="row g-3">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <div class="col-12 col-md-6"><label class="form-label">App Name</label><input class="form-control" name="app_name" value="<?= htmlspecialchars((string)$config['app_name'], ENT_QUOTES, 'UTF-8') ?>"></div>
                <div class="col-12 col-md-6">
                    <label class="form-label">Firmenlogo</label>
                    <input class="form-control" type="file" name="company_logo" accept="image/png,image/jpeg,image/webp,image/gif">
                    <div class="form-text">Empfohlen: transparentes PNG, Höhe ca. 40-80px.</div>
                </div>
                <div class="col-12"><hr></div>
                <div class="col-12 col-md-4">
                    <label class="form-label">Auftrag-Timer (Sekunden)</label>
                    <input class="form-control" name="scan_timer_seconds" type="number" min="5" max="3600" step="1" value="<?= (int)($config['scan_timer']['seconds'] ?? 60) ?>">
                    <div class="form-text">Gültiger Bereich: 5 bis 3600 Sekunden.</div>
                </div>
                <div class="col-12 col-md-8 d-flex align-items-end">
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="scan_timer_enabled" id="scan_timer_enabled" value="1" <?= !empty($config['scan_timer']['enabled']) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="scan_timer_enabled">Auftrag-Timer aktivieren</label>
                    </div>
                </div>
                <div class="col-12"><button class="btn btn-primary">Speichern</button></div>
            </form>
        <?php else: ?>
            <form method="post" action="<?= htmlspecialchars(FotoApp\route_url('admin.settings&tab=retention'), ENT_QUOTES, 'UTF-8') ?>" class="row g-3">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <div class="col-12 col-md-4">
                    <label class="form-label" for="retention_days">Fotos aufbewahren (Tage)</label>
                    <input class="form-control" id="retention_days" name="retention_days" type="number" min="1" max="36500" required value="<?= (int)($config['retention']['days'] ?? 200) ?>">
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label" for="retention_time">Uhrzeit (Europe/Zurich)</label>
                    <input class="form-control" id="retention_time" name="retention_time" type="time" required value="<?= htmlspecialchars((string)($config['retention']['time'] ?? '03:00'), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-12 col-md-4 d-flex align-items-end">
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="retention_enabled" id="retention_enabled" value="1" <?= !empty($config['retention']['enabled']) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="retention_enabled">Alte Fotos täglich automatisch löschen</label>
                    </div>
                </div>
                <div class="col-12">
                    <div class="form-text">Deaktiviert bis zur ausdrücklichen Aktivierung. Täglicher Lauf zur eingestellten Schweizer Uhrzeit; verpasste Läufe werden nicht nachgeholt. Auftragsdaten bleiben erhalten. Nur lokale Fotos mit bekanntem Erstellungsdatum werden gelöscht. Benötigt MySQL und den Docker-Scheduler.</div>
                    <?php if ($retentionStatus !== null): ?>
                        <div class="form-text">Letzter Lauf: <?= htmlspecialchars((string)($retentionStatus['date'] ?? 'unbekannt'), ENT_QUOTES, 'UTF-8') ?> –
                            <?= htmlspecialchars((string)($retentionStatus['state'] ?? 'unbekannt'), ENT_QUOTES, 'UTF-8') ?>
                            <?php if (isset($retentionStatus['result']['deleted_files'])): ?>
                                (<?= (int)$retentionStatus['result']['deleted_files'] ?> Dateien gelöscht,
                                <?= (int)$retentionStatus['result']['missing_files'] ?> fehlen,
                                <?= (int)$retentionStatus['result']['invalid_references'] ?> ungültige Verweise)
                            <?php endif; ?>
                            <?php if (!empty($retentionStatus['error'])): ?> – <?= htmlspecialchars((string)$retentionStatus['error'], ENT_QUOTES, 'UTF-8') ?><?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="col-12"><button class="btn btn-primary">Speichern</button></div>
            </form>
        <?php endif; ?>
    </div>
</div>

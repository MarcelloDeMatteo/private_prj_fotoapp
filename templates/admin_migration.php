<?php
declare(strict_types=1);
?>
<div class="card">
    <div class="card-body p-4">
        <h1 class="h4 mb-3">Servermigration</h1>
        <p class="text-secondary">Quellserver eintragen und speichern, danach Testmigration starten. Die Testmigration übernimmt zehn Auftragsgruppen in die laufende App; ein reiner Kopierlauf bleibt getrennt.</p>
        <div class="border rounded p-3 mb-4" aria-live="polite">
            <h2 class="h5">Migrationsstatus</h2>
            <div id="migrationStatus">
                <?php if ($migrationStatuses === []): ?>
                    <p class="mb-1">Noch kein Migrationslauf vorhanden.</p>
                <?php else: ?>
                    <?php $stateLabels = ['queued' => 'Wartet auf Scheduler', 'running' => 'Läuft', 'completed' => 'Abgeschlossen', 'failed' => 'Fehlgeschlagen', 'invalid' => 'Status ungültig']; ?>
                    <?php foreach (['test' => 'Testmigration', 'full' => 'Zeitgesteuerter Lauf', 'local' => 'Lokale Übernahme'] as $type => $label): ?>
                        <?php if (isset($migrationStatuses[$type])): $status = $migrationStatuses[$type]; ?>
                            <p class="mb-1"><strong><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>:</strong>
                                <?= htmlspecialchars($stateLabels[$status['state']] ?? (string)$status['state'], ENT_QUOTES, 'UTF-8') ?>
                                <?php if (isset($status['result']['copied'])): ?> – <?= (int)$status['result']['copied'] ?> kopiert, <?= (int)($status['result']['unchanged'] ?? 0) ?> unverändert<?php endif; ?>
                                <?php if (!empty($status['error'])): ?> – <?= htmlspecialchars((string)$status['error'], ENT_QUOTES, 'UTF-8') ?><?php endif; ?>
                            </p>
                        <?php endif; ?>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            <div id="migrationStatusError" class="text-danger small"></div>
            <div class="form-text">Die Anzeige aktualisiert sich automatisch. Die Testmigration übernimmt zehn Auftragsgruppen mit allen zugehörigen Bildern, ohne bestehende Daten zu überschreiben.</div>
        </div>
        <script>
        document.addEventListener('DOMContentLoaded', function () {
            var container = document.getElementById('migrationStatus');
            var errorMessage = document.getElementById('migrationStatusError');
            var labels = { test: 'Testmigration', full: 'Zeitgesteuerter Lauf', local: 'Lokale Übernahme' };
            var states = { queued: 'Wartet auf Scheduler', running: 'Läuft', completed: 'Abgeschlossen', failed: 'Fehlgeschlagen', invalid: 'Status ungültig' };
            var phases = { connecting: 'Verbindung wird aufgebaut', selecting: 'Aufträge werden ausgewählt', counting: 'Dateien werden gezählt', copying: 'Dateien werden kopiert', verifying: 'Daten werden geprüft', importing: 'Daten werden übernommen' };
            function timeText(value) {
                var date = new Date(value);
                return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleString('de-CH');
            }
            function render(statuses) {
                container.replaceChildren();
                var found = false;
                ['test', 'full', 'local'].forEach(function (type) {
                    var status = statuses[type];
                    if (!status || typeof status !== 'object') return;
                    found = true;
                    var line = document.createElement('p');
                    line.className = 'mb-2';
                    var heading = document.createElement('strong');
                    heading.textContent = labels[type] + ': ';
                    line.appendChild(heading);
                    var parts = [states[status.state] || 'Unbekannter Status'];
                    if (status.state === 'running' && status.phase) parts.push(phases[status.phase] || status.phase);
                    if (status.requested_at) parts.push('Beauftragt: ' + timeText(status.requested_at));
                    if (status.started_at) parts.push('Start: ' + timeText(status.started_at));
                    if (status.finished_at) parts.push('Ende: ' + timeText(status.finished_at));
                    if (status.updated_at && status.state === 'running') parts.push('Letzter Fortschritt: ' + timeText(status.updated_at));
                    if (status.result && typeof status.result.copied === 'number') {
                        parts.push(status.result.copied + ' kopiert, ' + (status.result.unchanged || 0) + ' unverändert, ' + (status.result.bytes || 0).toLocaleString('de-CH') + ' Bytes');
                    }
                    if (status.phase === 'counting' && status.result && typeof status.result.counted === 'number') {
                        parts.push(status.result.counted.toLocaleString('de-CH') + ' Dateien gezählt');
                    }
                    if (status.phase === 'selecting' && typeof status.scanned === 'number' && typeof status.scan_total === 'number') {
                        parts.push(status.scanned.toLocaleString('de-CH') + ' von ' + status.scan_total.toLocaleString('de-CH') + ' Auftragseinträgen geprüft');
                    }
                    if (status.result && typeof status.result.test_orders === 'number') {
                        parts.push(status.result.test_orders + ' Auftragsgruppen, ' + status.result.test_manifests + ' Erfassungen und ' + status.result.test_photos + ' Bilder übernommen');
                    }
                    if (typeof status.verified === 'number') parts.push(status.verified + ' Dateien geprüft');
                    if (status.result && typeof status.result.verified === 'number') parts.push(status.result.verified + ' Einträge geprüft');
                    if (status.result && status.result.import) {
                        var imported = status.result.import;
                        parts.push(imported.users + ' Benutzer, ' + imported.manifests + ' Aufträge, ' + imported.photos + ' Fotoverweise übernommen');
                        if (imported.backup) parts.push('Sicherung: ' + imported.backup);
                    }
                    if (status.notice) parts.push(status.notice);
                    if (status.error) parts.push('Fehler: ' + status.error);
                    var last = status.updated_at || status.started_at || status.requested_at;
                    if (last && Date.now() - new Date(last).getTime() > 120000 && (status.state === 'running' || status.state === 'queued')) {
                        parts.push('Seit über zwei Minuten keine neue Meldung. Scheduler und Logs prüfen; bei grossen Dateien kann die Übertragung dauern.');
                    }
                    line.appendChild(document.createTextNode(parts.join(' – ')));
                    container.appendChild(line);
                    if (status.state === 'queued' || status.state === 'running' || status.state === 'completed') {
                        var progress = document.createElement('progress');
                        progress.max = 100;
                        progress.className = 'w-100';
                        var label = 'Fortschritt noch nicht bestimmbar';
                        if (status.state === 'completed') {
                            progress.value = 100;
                            label = 'Lauf abgeschlossen: 100 %';
                        } else if (status.state === 'running' && status.phase === 'selecting'
                            && Number.isInteger(status.scan_total) && status.scan_total > 0
                            && Number.isInteger(status.scanned) && status.scanned <= status.scan_total) {
                            progress.value = Math.min(99, Math.floor(status.scanned * 100 / status.scan_total));
                            label = 'Auftragsauswahl: ' + progress.value + ' % (' + status.scanned + ' von ' + status.scan_total + ' Einträgen)';
                        } else if (status.state === 'running' && status.phase === 'copying' && status.result
                            && Number.isInteger(status.result.total) && status.result.total > 0) {
                            var processed = (status.result.copied || 0) + (status.result.unchanged || 0);
                            if (processed <= status.result.total) {
                                progress.value = Math.min(99, Math.floor(processed * 100 / status.result.total));
                                label = 'Kopierphase: ' + progress.value + ' % geschätzt (' + processed + ' von ' + status.result.total + ' Dateien)';
                            } else {
                                label = 'Quelle hat sich seit der Vorzählung verändert; Prozentwert nicht verfügbar';
                            }
                        } else if (status.state === 'running' && status.phase === 'verifying' && status.result) {
                            var total = (status.result.copied || 0) + (status.result.unchanged || 0);
                            if (total > 0 && typeof status.verified === 'number' && status.verified <= total) {
                                progress.value = Math.min(99, Math.floor(status.verified * 100 / total));
                                label = 'Prüfphase: ' + progress.value + ' % (' + status.verified + ' von ' + total + ' Dateien)';
                            }
                        }
                        progress.setAttribute('aria-label', label);
                        var detail = document.createElement('div');
                        detail.className = 'form-text mb-2';
                        detail.textContent = label;
                        container.appendChild(progress);
                        container.appendChild(detail);
                    }
                });
                if (!found) container.textContent = 'Noch kein Migrationslauf vorhanden.';
            }
            function refresh() {
                fetch(<?= json_encode(FotoApp\route_url('admin.migration.status'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>, {
                    headers: { 'Accept': 'application/json' }, cache: 'no-store'
                }).then(function (response) {
                    if (!response.ok) throw new Error('HTTP ' + response.status);
                    return response.json();
                }).then(function (data) {
                    render(data);
                    errorMessage.textContent = '';
                }).catch(function () {
                    errorMessage.textContent = 'Status konnte nicht aktualisiert werden. Anmeldung, Verbindung und Server-Logs prüfen.';
                }).finally(function () {
                    setTimeout(refresh, 5000);
                });
            }
            refresh();
        });
        </script>
        <h2 class="h5">Lokalen Export übernehmen</h2>
        <p class="text-secondary">Ein mit <code>bin/export-local.php</code> erstelltes Paket muss zuvor in <code>storage/migration/local-import</code> auf dem Ziel liegen. Die Anleitung beschreibt den Transfer.</p>
        <form method="post" action="<?= htmlspecialchars(FotoApp\route_url('admin.migration'), ENT_QUOTES, 'UTF-8') ?>" class="mb-4">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="local-import">
            <div class="form-check"><input class="form-check-input" type="checkbox" name="local_import_confirm" id="local_import_confirm" value="1" required><label class="form-check-label" for="local_import_confirm">Ich bestätige, dass die bestehenden Zielbenutzer, Aufträge, Fotos und Einstellungen nach einer Sicherung ersetzt werden.</label></div>
            <button class="btn btn-outline-primary mt-2">Lokalen Export übernehmen</button>
        </form>
        <hr>
        <h2 class="h5">Alten Server kopieren</h2>
        <form id="migrationForm" method="post" action="<?= htmlspecialchars(FotoApp\route_url('admin.migration'), ENT_QUOTES, 'UTF-8') ?>" class="row g-3">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <div class="col-md-3">
                <label class="form-label" for="migration_protocol">Protokoll</label>
                <select class="form-select" id="migration_protocol" name="migration_protocol">
                    <option value="sftp" <?= ($migrationConfig['protocol'] ?? 'sftp') === 'sftp' ? 'selected' : '' ?>>SFTP</option>
                    <option value="ftp" <?= ($migrationConfig['protocol'] ?? '') === 'ftp' ? 'selected' : '' ?>>FTP (unverschlüsselt)</option>
                </select>
            </div>
            <div class="col-md-5"><label class="form-label">Host</label><input class="form-control" name="migration_host" value="<?= htmlspecialchars((string)($migrationConfig['host'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required></div>
            <div class="col-md-2"><label class="form-label">Port</label><input class="form-control" name="migration_port" type="number" min="1" max="65535" value="<?= (int)($migrationConfig['port'] ?? 22) ?>" required><div class="form-text">SFTP meist 22, FTP meist 21.</div></div>
            <div class="col-md-6"><label class="form-label">Benutzer</label><input class="form-control" name="migration_username" value="<?= htmlspecialchars((string)($migrationConfig['username'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required></div>
            <div class="col-md-6"><label class="form-label">Passwort</label><input class="form-control" name="migration_password" type="password" autocomplete="new-password"><div class="form-text"><?= (string)($migrationConfig['password'] ?? '') !== '' ? 'Ein Passwort ist gespeichert. Leer lassen, um es beizubehalten.' : 'Noch kein Passwort gespeichert.' ?> Bei einem anderen Host oder Benutzer erneut eingeben.</div></div>
            <div class="col-12"><label class="form-label">SFTP-Hostschlüssel-Fingerprint (SHA256)</label><input class="form-control" name="migration_fingerprint" value="<?= htmlspecialchars((string)($migrationConfig['fingerprint'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"><div class="form-text">Für SFTP erforderlich. Fingerprint über einen vertrauenswürdigen zweiten Weg vom Serveradministrator beziehen. FTP überträgt Zugangsdaten unverschlüsselt.</div></div>
            <div class="col-12"><button class="btn btn-outline-primary" type="submit" name="action" value="save-connection" formnovalidate>Verbindung speichern</button><div class="form-text">Speichert nur die Verbindung, auch ohne Pfade. Das Passwort wird im Klartext mit eingeschränkten Dateirechten auf dem Server gespeichert. Beim Wechsel des Servers werden gespeicherte Pfade zurückgesetzt.</div></div>
            <div class="col-md-8"><label class="form-label" for="migration_search_root">Suchstart auf dem Quellserver</label><input class="form-control" id="migration_search_root" name="migration_search_root" value="/" placeholder="/"><div class="form-text">Die Prüfung durchsucht höchstens 100 Verzeichnisse bis zwei Ebenen unter diesem Pfad. Bei Bedarf einen engeren Startpfad angeben.</div></div>
            <div class="col-md-4 d-flex align-items-center"><button type="button" class="btn btn-outline-primary" id="detectPaths">Verbindung prüfen und Pfade suchen</button></div>
            <div class="col-12" id="pathDetection" aria-live="polite"></div>
            <div class="col-12" id="pathChoices" hidden>
                <label class="form-label" for="pathCandidate">Gefundene Quelle auswählen und bestätigen</label>
                <select class="form-select" id="pathCandidate"></select>
                <button type="button" class="btn btn-outline-primary mt-2" id="usePaths">Auswahl übernehmen</button>
            </div>
            <div class="col-12"><label class="form-label">Absoluter Quellpfad zum storage-Verzeichnis</label><div class="input-group"><input class="form-control" name="migration_storage_path" value="<?= htmlspecialchars((string)($migrationConfig['storage_path'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="/pfad/zur/app/storage" required><button type="button" class="btn btn-outline-primary" data-browse-target="migration_storage_path">Verzeichnis auswählen</button></div></div>
            <div class="col-12"><label class="form-label">Absoluter Quellpfad zu den Uploads</label><div class="input-group"><input class="form-control" name="migration_uploads_path" value="<?= htmlspecialchars((string)($migrationConfig['uploads_path'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="/pfad/zu/uploads" required><button type="button" class="btn btn-outline-primary" data-browse-target="migration_uploads_path">Verzeichnis auswählen</button></div></div>
            <div class="col-12" id="directoryBrowser" hidden>
                <div class="border rounded p-3">
                    <strong id="directoryTarget"></strong>
                    <div class="my-2">Aktuelles Verzeichnis: <code id="directoryPath"></code></div>
                    <div id="directoryMessage" class="form-text" aria-live="polite"></div>
                    <div id="directoryList" class="list-group my-2" aria-label="Unterverzeichnisse"></div>
                    <button type="button" class="btn btn-primary" id="useDirectory" disabled>Dieses Verzeichnis übernehmen</button>
                    <button type="button" class="btn btn-outline-secondary" id="closeDirectory">Schließen</button>
                </div>
            </div>
            <div class="col-md-6"><label class="form-label" for="migration_user_source">Benutzerquelle der alten App</label>
                <select class="form-select" id="migration_user_source" name="migration_user_source">
                    <option value="auto" <?= ($migrationConfig['user_source'] ?? 'auto') === 'auto' ? 'selected' : '' ?>>Automatisch prüfen</option>
                    <option value="sqlite" <?= ($migrationConfig['user_source'] ?? '') === 'sqlite' ? 'selected' : '' ?>>SQLite</option>
                    <option value="json" <?= ($migrationConfig['user_source'] ?? '') === 'json' ? 'selected' : '' ?>>users.json</option>
                </select>
                <div class="form-text">Bei unterschiedlichen Benutzerbeständen bricht die automatische Prüfung ab. Nur nach Prüfung des alten Servers die aktive Quelle auswählen.</div>
            </div>
            <div class="col-12"><hr><h2 class="h5">Zeitplanung für den vollständigen Kopierlauf</h2></div>
            <div class="col-md-4"><label class="form-label" for="schedule_type">Wiederholung</label>
                <select class="form-select" id="schedule_type" name="migration_schedule_type">
                    <option value="daily" <?= ($migrationConfig['schedule_type'] ?? 'daily') === 'daily' ? 'selected' : '' ?>>Täglich</option>
                    <option value="once" <?= ($migrationConfig['schedule_type'] ?? '') === 'once' ? 'selected' : '' ?>>Einmalig</option>
                </select>
            </div>
            <script>
            document.addEventListener('DOMContentLoaded', function () {
                var form = document.getElementById('migrationForm');
                var detect = document.getElementById('detectPaths');
                var message = document.getElementById('pathDetection');
                var choices = document.getElementById('pathChoices');
                var select = document.getElementById('pathCandidate');
                var candidates = [];
                var browser = document.getElementById('directoryBrowser');
                var directoryPath = document.getElementById('directoryPath');
                var directoryList = document.getElementById('directoryList');
                var directoryMessage = document.getElementById('directoryMessage');
                var useDirectory = document.getElementById('useDirectory');
                var browseTarget = '';
                var browseVersion = 0;
                var sourceFields = ['migration_protocol', 'migration_host', 'migration_port', 'migration_username', 'migration_password', 'migration_fingerprint', 'migration_search_root'];
                var previousProtocol = form.elements.migration_protocol.value;
                form.elements.migration_protocol.addEventListener('change', function () {
                    var port = form.elements.migration_port;
                    var previousDefault = previousProtocol === 'sftp' ? '22' : '21';
                    if (port.value === previousDefault) {
                        port.value = this.value === 'sftp' ? '22' : '21';
                    }
                    previousProtocol = this.value;
                });
                function sourceSignature() {
                    return JSON.stringify(sourceFields.map(function (name) { return form.elements[name].value; }));
                }
                function invalidateChoices() {
                    choices.hidden = true;
                    browser.hidden = true;
                    browseVersion++;
                }
                sourceFields.forEach(function (name) {
                    form.elements[name].addEventListener('input', invalidateChoices);
                    form.elements[name].addEventListener('change', invalidateChoices);
                });
                function jsonResponse(response) {
                    return response.json().catch(function () {
                        throw new Error('Ungültige Serverantwort (HTTP ' + response.status + '). Bitte Server-Logs prüfen und erneut anmelden.');
                    }).then(function (data) {
                        if (!response.ok) throw new Error(data.error || 'Anfrage fehlgeschlagen.');
                        return data;
                    });
                }
                function browse(path) {
                    var version = ++browseVersion;
                    var source = sourceSignature();
                    var body = new FormData(form);
                    body.set('migration_browse_path', path);
                    useDirectory.disabled = true;
                    directoryList.replaceChildren();
                    directoryMessage.textContent = 'Verzeichnis wird gelesen …';
                    fetch(<?= json_encode(FotoApp\route_url('admin.migration.browse'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>, {
                        method: 'POST', body: body, headers: { 'Accept': 'application/json' }
                    }).then(jsonResponse).then(function (data) {
                        if (version !== browseVersion || source !== sourceSignature()) return;
                        directoryPath.textContent = data.path;
                        directoryMessage.textContent = data.limited
                            ? 'Es werden nur die ersten 1000 Verzeichnisse angezeigt.'
                            : (data.directories.length ? 'Ein Verzeichnis öffnen oder das aktuelle übernehmen.' : 'Keine Unterverzeichnisse vorhanden.');
                        if (data.path !== '/') {
                            var parent = document.createElement('button');
                            parent.type = 'button';
                            parent.className = 'list-group-item list-group-item-action';
                            parent.textContent = '↑ Übergeordnetes Verzeichnis';
                            parent.addEventListener('click', function () {
                                browse(data.path.substring(0, data.path.lastIndexOf('/')) || '/');
                            });
                            directoryList.appendChild(parent);
                        }
                        data.directories.forEach(function (name) {
                            var button = document.createElement('button');
                            button.type = 'button';
                            button.className = 'list-group-item list-group-item-action';
                            button.textContent = '📁 ' + name;
                            button.addEventListener('click', function () {
                                browse((data.path === '/' ? '' : data.path) + '/' + name);
                            });
                            directoryList.appendChild(button);
                        });
                        useDirectory.disabled = false;
                    }).catch(function (error) {
                        if (version === browseVersion) directoryMessage.textContent = 'Verzeichnis konnte nicht gelesen werden: ' + error.message;
                    });
                }
                form.querySelectorAll('[data-browse-target]').forEach(function (button) {
                    button.addEventListener('click', function () {
                        browseTarget = button.dataset.browseTarget;
                        document.getElementById('directoryTarget').textContent = browseTarget === 'migration_storage_path' ? 'Storage-Verzeichnis auswählen' : 'Upload-Verzeichnis auswählen';
                        browser.hidden = false;
                        browse(form.elements[browseTarget].value || form.elements.migration_search_root.value || '/');
                    });
                });
                useDirectory.addEventListener('click', function () {
                    form.elements[browseTarget].value = directoryPath.textContent;
                    browser.hidden = true;
                    browseVersion++;
                });
                document.getElementById('closeDirectory').addEventListener('click', function () {
                    browser.hidden = true;
                    browseVersion++;
                });
                detect.addEventListener('click', function () {
                    var source = sourceSignature();
                    detect.disabled = true;
                    choices.hidden = true;
                    message.textContent = 'Verbindung und Quellverzeichnisse werden geprüft …';
                    fetch(<?= json_encode(FotoApp\route_url('admin.migration.detect'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>, {
                        method: 'POST',
                        body: new FormData(form),
                        headers: { 'Accept': 'application/json' }
                    }).then(jsonResponse).then(function (data) {
                        if (source !== sourceSignature()) {
                            message.textContent = 'Verbindungseinstellungen wurden geändert. Bitte erneut suchen.';
                            return;
                        }
                        candidates = data.candidates;
                        select.replaceChildren();
                        if (!candidates.length) {
                            message.textContent = 'Keine passende Quelle gefunden. Suchstart ändern oder Pfade manuell eintragen.';
                        } else {
                            var placeholder = document.createElement('option');
                            placeholder.value = '';
                            placeholder.textContent = 'Bitte auswählen';
                            select.appendChild(placeholder);
                            candidates.forEach(function (candidate, index) {
                                var option = document.createElement('option');
                                option.value = String(index);
                                option.textContent = candidate.storage_path + (candidate.uploads_path ? ' · Uploads: ' + candidate.uploads_path : ' · Uploadpfad manuell angeben');
                                select.appendChild(option);
                            });
                            choices.hidden = false;
                            message.textContent = candidates.length + ' passende Quelle(n) gefunden. Bitte auswählen und übernehmen.';
                        }
                        if (data.skipped || data.limited) {
                            message.textContent += ' Die Suche war unvollständig (nicht lesbare Verzeichnisse oder Suchlimit).';
                        }
                    }).catch(function (error) {
                        message.textContent = 'Pfadprüfung fehlgeschlagen: ' + error.message;
                    }).finally(function () {
                        detect.disabled = false;
                    });
                });
                document.getElementById('usePaths').addEventListener('click', function () {
                    if (select.value === '') {
                        message.textContent = 'Bitte zuerst eine Quelle auswählen.';
                        return;
                    }
                    var candidate = candidates[Number(select.value)];
                    form.elements.migration_storage_path.value = candidate.storage_path;
                    form.elements.migration_uploads_path.value = candidate.uploads_path;
                    message.textContent = candidate.uploads_path
                        ? 'Pfade übernommen. Bitte prüfen und Migrationseinstellungen speichern.'
                        : 'Storage-Pfad übernommen. Uploadpfad manuell eintragen und Einstellungen speichern.';
                });
            });
            </script>
            <div class="col-md-4"><label class="form-label" for="schedule_date">Datum (nur einmalig)</label><input class="form-control" id="schedule_date" name="migration_schedule_date" type="date" value="<?= htmlspecialchars((string)($migrationConfig['schedule_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></div>
            <div class="col-md-4"><label class="form-label" for="schedule_time">Uhrzeit (Europe/Zurich)</label><input class="form-control" id="schedule_time" name="migration_schedule_time" type="time" required value="<?= htmlspecialchars((string)($migrationConfig['schedule_time'] ?? '02:00'), ENT_QUOTES, 'UTF-8') ?>"></div>
            <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="migration_enabled" id="migration_enabled" value="1" <?= !empty($migrationConfig['enabled']) ? 'checked' : '' ?>><label class="form-check-label" for="migration_enabled">Zeitgesteuerten Kopierlauf aktivieren</label></div>
                <div class="form-text">Einmalige Läufe werden nach einem Ausfall beim nächsten Start nachgeholt. Tägliche Läufe werden höchstens eine Stunde nach der eingestellten Zeit nachgeholt. Ein fehlgeschlagener Lauf wird angezeigt und nicht automatisch erneut gestartet.</div>
            </div>
            <div class="col-12">
                <div class="form-check"><input class="form-check-input" type="checkbox" name="migration_final_cutover" id="migration_final_cutover" value="1" <?= !empty($migrationConfig['final_cutover']) ? 'checked' : '' ?>><label class="form-check-label" for="migration_final_cutover">Nach dem einmaligen Kopierlauf Daten endgültig übernehmen</label></div>
                <div class="form-check"><input class="form-check-input" type="checkbox" name="migration_source_stopped" id="migration_source_stopped" value="1"><label class="form-check-label" for="migration_source_stopped">Ich bestätige: Die alte App ist bereits gestoppt und bleibt bis zur Abschlussprüfung schreibgeschützt.</label></div>
                <div class="form-check"><input class="form-check-input" type="checkbox" name="migration_source_backend_confirm" id="migration_source_backend_confirm" value="1"><label class="form-check-label" for="migration_source_backend_confirm">Ich habe geprüft: Die alte App verwendet SQLite oder users.json und nicht MySQL.</label></div>
                <div class="form-text">Die Übernahme ersetzt Benutzer, Aufträge, Fotos und Einstellungen des Ziels nach einer Sicherung. Sie prüft jede Datei erneut und deaktiviert die Foto-Aufbewahrung. Ein um mehr als eine Stunde verpasster Termin wird nicht automatisch übernommen. Bestehende Sitzungen werden beendet.</div>
            </div>
            <div class="col-12"><button class="btn btn-primary" type="submit" name="action" value="save">Migrationseinstellungen speichern</button></div>
        </form>
        <form method="post" action="<?= htmlspecialchars(FotoApp\route_url('admin.migration'), ENT_QUOTES, 'UTF-8') ?>" class="mt-4">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="test">
            <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="test_import_confirm" id="test_import_confirm" value="1" required><label class="form-check-label" for="test_import_confirm">Ich bestätige die Übernahme der Testaufträge in die laufende App.</label></div>
            <button class="btn btn-outline-primary">Testmigration starten</button>
            <span class="form-text">Übernimmt zehn Auftragsgruppen samt Bildern in die App. Bestehende Aufträge und Bilder werden nicht überschrieben; bei Konflikten bricht der Test ab.</span>
        </form>
        <p class="form-text mt-3">Ein reiner Kopierlauf ist keine Abschaltfreigabe. Bei der finalen Übernahme muss die alte App bereits gestoppt sein und bis zur Abschlussprüfung gestoppt bleiben; die App kann dies nicht selbst überprüfen.</p>
    </div>
</div>

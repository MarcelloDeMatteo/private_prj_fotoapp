# Foto Scan App

Schlanke PHP-Anwendung für Handscanner und Admin-Arbeitsplätze.

## Funktionen

- Login für Admins und normale User
- Scan-Workflow: Auftragsnummer eingeben, Kategorie wählen, mehrere Fotos anhängen
- Automatische Dateinamen wie `co_[Auftragsnummer]_[Kategorie]_[laufendeNummer].jpg`
- Foto-Metadaten mit Benutzer, Zeit, Auftrag und Kategorie
- Suche und Filter nach Auftrag, Kategorie, Benutzer und Zeitraum
- Admin-Verwaltung für Benutzer, Kategorien und Systemeinstellungen
- Lokaler Speicher oder optional FTP/SFTP-Konfiguration

Die Suche lädt ohne Filter keine Aufträge. Gefilterte Ergebnisse werden in
Seiten mit höchstens 50 Auftragsgruppen angezeigt.

## Voraussetzungen

- PHP 8.2 oder neuer
- Für den produktiven SQLite-Betrieb wird die `pdo_sqlite`-Erweiterung benötigt; in dieser Umgebung läuft die App ersatzweise mit einem dateibasierten Fallback, falls SQLite nicht verfügbar ist

## Starten

Im Projektordner:

```powershell
php -S 127.0.0.1:8000 -t public
```

Dann im Browser öffnen: `http://127.0.0.1:8000`

## Starten mit Docker

Docker Desktop starten und im Projektordner ausführen:

```powershell
docker compose up -d --build
```

Die App ist unter `http://localhost:8080` erreichbar. Der Container bindet
`storage` aus dem Projektordner ein: Benutzer, Einstellungen und Fotos bleiben
beim Neustart erhalten und Änderungen wirken sich direkt auf diese Dateien aus.
Nicht gleichzeitig mit einer anderen Instanz auf dieselben Daten schreiben.
Lokale Datenbank-, Einstellungs- und Logdateien werden nicht in Git gespeichert.
Eine neue Arbeitskopie enthält daher nicht die bisherigen Benutzer und
Einstellungen; diese müssen bei Bedarf separat gesichert und übernommen werden.

Stoppen mit `docker compose down`; die gespeicherten Daten bleiben erhalten.
Nach Codeänderungen den Startbefehl erneut ausführen. Der Port ist nur lokal
freigegeben; für einen Zugriff von anderen Geräten müssen Portfreigabe und
`FOTOAPP_BASE_URL` in `compose.yaml` passend angepasst werden.

## Demo-Zugänge

Beim ersten Start werden zwei Demo-Accounts angelegt:

- Admin: `admin` / `Admin123!`
- User: `scanner` / `Scanner123!`

Bitte diese Passwörter nach dem ersten Login ändern, bevor die App produktiv genutzt wird.

## Speicher

Ohne FTP/SFTP werden Fotos lokal unter `storage/uploads` gespeichert und über die Anwendung ausgeliefert.

Wenn ein Remote-Ziel konfiguriert wird, versucht die App zusätzlich dort zu speichern.
Dieses optionale Ziel für neue Fotos ist unabhängig von der Servermigration und
muss für einen Migrationstest nicht eingerichtet werden.

## SQLite-Schema

Das SQLite-Backend für die Benutzerverwaltung ist in [database/schema.sql](database/schema.sql) definiert.

## MySQL (Vorbereitung)

MySQL ist optional und speichert Benutzer sowie Auftrags- und Fotometadaten.
Einstellungen und Fotodateien liegen weiterhin in Dateien. Die vollständige
Servermigration und ein automatischer Abgleich sind damit **nicht** umgesetzt.
Bis zur vollständigen Migration bleibt SQLite der Standard.

Für einen isolierten Test eine leere MySQL-/MariaDB-Datenbank bereitstellen und
[database/mysql.sql](database/mysql.sql) darin ausführen. Anschließend die
Umgebungsvariablen `FOTOAPP_DB_DRIVER=mysql`, `FOTOAPP_MYSQL_HOST`,
`FOTOAPP_MYSQL_PORT`, `FOTOAPP_MYSQL_DATABASE`, `FOTOAPP_MYSQL_USER` und
`FOTOAPP_MYSQL_PASSWORD` setzen. Das Passwort nicht in Git einchecken. Nur über
ein geschütztes Netzwerk bzw. eine verschlüsselte Verbindung verwenden.

Alternativ legt `php bin/create-mysql-db.php` die in
`FOTOAPP_MYSQL_DATABASE` benannte Datenbank samt Tabellen an. Der angegebene
MySQL-Benutzer benötigt dafür `CREATE`-Rechte. Eine bereits vorhandene Datenbank
wird nicht verändert. Falls die Tabellenanlage nach dem Anlegen der Datenbank
fehlschlägt, bleibt die neue Datenbank zur Prüfung bestehen. Im Docker-Container
ist der MySQL-Server des Windows-Hosts üblicherweise unter
`host.docker.internal` erreichbar. Compose kann die Variablen aus einer lokalen,
ignorierten `.env`-Datei lesen; Zugangsdaten nicht einchecken.

Die Benutzer lassen sich mit
`php bin/import-sqlite-users.php <sqlite-snapshot>` importieren. Dazu einen
konsistenten SQLite-Snapshot verwenden und die App während des Imports nicht
auf die MySQL-Zieldatenbank schreiben lassen. Der Import wird abgebrochen, wenn
die MySQL-Benutzertabelle nicht leer ist; bestehende Benutzer werden nicht
überschrieben. Benutzerpasswörter und IDs bleiben erhalten. Die Quelldatei wird
nicht geändert. Mit `php bin/import-manifests.php <snapshot-verzeichnis>` werden
die JSON-Manifeste aus einem konsistenten Snapshot in eine leere MySQL-Tabelle
importiert. Bei Fehlern wird der gesamte jeweilige Import zurückgerollt.
Fotos werden dadurch nicht kopiert. Diese beiden Importe stellen keine Freigabe
zur Abschaltung des alten Servers dar.

## Test- und Zwischenmigration

Unter **Servermigration** SFTP oder FTP, Host, Port, Benutzer,
Passwort und die absoluten Quellpfade zum `storage`-Verzeichnis der alten App
und zum separaten Upload-Verzeichnis eintragen. Das Quell-`storage` muss
`app.sqlite`, `data` und `manifests` enthalten. Für SFTP ist der SHA256-
Fingerprint des Server-Hostschlüssels erforderlich; diesen auf einem
vertrauenswürdigen zweiten Weg prüfen. FTP ist unverschlüsselt; SFTP bevorzugen.
Mit **Verbindung prüfen und Pfade suchen** kann nach der bekannten Struktur
`storage/app.sqlite`, `storage/data` und `storage/manifests` gesucht werden.
Der Suchstart ist `/` oder ein zugängliches Verzeichnis auf dem Quellserver.
Die Suche ist auf 100 Verzeichnisse und zwei Ebenen unter dem Suchstart begrenzt;
der Nutzer wählt einen Treffer aus und bestätigt ihn vor dem Speichern.
Liegt `uploads` nicht unter `storage`, muss der Uploadpfad manuell ergänzt werden.
Nicht lesbare Verzeichnisse und ein erreichtes Suchlimit werden angezeigt.
Die Migrationseinstellungen enthalten das Passwort im Klartext und werden
lokal in der ignorierten Datei `storage/data/migration-config.json` mit
eingeschränkten Dateirechten gespeichert. Den Host und dessen Backups schützen.

Nach dem Speichern startet **Testmigration starten** einen Hintergrundauftrag:
Er kopiert die SQLite-Datei und jeweils höchstens drei Dateien aus `data`,
`manifests` und den Uploads nach `storage/migration/test`. Den Status nach
kurzer Zeit durch erneutes Öffnen der Servermigration prüfen. Die Testkopie
verändert weder die aktive App noch den Quellserver.
Der Bericht liegt in `storage/data/migration-test-status.json`; zusätzliche
Fehlermeldungen des Hintergrunddiensts zeigt `docker compose logs --tail 100 migration-scheduler`.

Der optionale Kopierlauf kann täglich zu einer einstellbaren Uhrzeit oder
einmalig an einem Datum und einer Uhrzeit (Europe/Zurich) gestartet werden.
Standard ist täglich um 02:00 Uhr, deaktiviert. Der Service
`migration-scheduler` kopiert nach `storage/migration/full`.
Bereits kopierte Dateien mit gleicher Größe und Änderungszeit werden übersprungen;
gelöschte Quelldateien werden nicht automatisch aus der Zwischenablage entfernt.
Der Bericht zeigt Fortschritt oder Fehler. Größe und Änderungszeit sind keine
inhaltliche Gleichheitsprüfung. Ein einmaliger Lauf wird nach einem Ausfall beim
nächsten Start nachgeholt. Ein täglicher Lauf wird innerhalb einer Stunde nach
der eingestellten Zeit nachgeholt, danach erst am nächsten Tag. Bei der
Sommerzeitumstellung entfällt ein täglicher Lauf, wenn die gewählte Ortszeit
nicht existiert. Ein fehlgeschlagener Lauf wird angezeigt und für denselben
Termin nicht automatisch wiederholt.

**Wichtig:** Auch ein erfolgreicher Lauf ist kein konsistenter SQLite-Snapshot
und keine Freigabe, den alten Server abzuschalten. Laufende Änderungen können
zwischen den kopierten Dateien auftreten. Die Zwischenkopie wird nicht automatisch
in die aktive MySQL-Datenbank oder die aktiven Uploads übernommen. Für die spätere
Umschaltung sind ein konsistenter Datenbank-Snapshot, ein kontrollierter
Endabgleich und eine separate Überprüfung nötig. Die Importprogramme verweigern
den Import in nicht leere Tabellen.

## Foto-Aufbewahrung

Die automatische Löschung ist standardmäßig deaktiviert und lässt sich in den
Admin-Einstellungen aktivieren und auf 200 Tage oder einen anderen Zeitraum
einstellen. Sie benötigt MySQL und den Docker-Service `scheduler`. Dieser startet
den Lauf täglich um 03:00 Uhr Schweizer Zeit; wenn er zu diesem Zeitpunkt nicht
läuft, erfolgt der nächste Versuch am folgenden Tag.

Gelöscht werden nur lokale Fotos, deren Erstellungsdatum älter als die Frist ist.
Auftragsdaten bleiben erhalten. Dateien ohne gültiges Datum oder mit jüngeren
gemeinsamen Verweisen bleiben bestehen; Kopien auf FTP/SFTP werden nicht
gelöscht. Das Ergebnis wird in den Einstellungen angezeigt. Vor der Aktivierung
ein Backup erstellen und mit folgendem Befehl eine Vorschau durchführen:

```powershell
docker compose exec --user www-data fotoapp php bin/retention.php --preview
```

Während des Laufs sind schreibende Fotoaktionen kurzzeitig gesperrt. Nach einer
Unterbrechung können Dateien in `storage/retention-quarantine` verbleiben; der
nächste Lauf stoppt dann und verlangt eine manuelle Prüfung. Diese Dateien nicht
ohne Prüfung löschen.

## Hinweise zur Laufzeitumgebung

Die lokale Testumgebung hier liefert kein `pdo_sqlite` und kein `mbstring`. Deshalb ist die App auf diese fehlenden Module vorbereitet und läuft dennoch ohne Zusatzpakete.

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

Die Suche zeigt auch ohne Filter Aufträge, jeweils höchstens 10 Auftragsgruppen
pro Seite. Suchbegriff, Kategorie und Benutzer grenzen die Ergebnisse ein.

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

## Portainer-Stack und Ersteinrichtung

`compose.portainer.yaml` verwendet das Image `fotoapp:latest` für die App und
beide Scheduler. Es baut kein Image auf dem Zielserver. Die drei Dienste teilen
das persistente Volume `fotoapp_storage`; ein Löschen des Volumes löscht die
darin gespeicherten Dateien. Die Datenbank liegt separat auf dem MySQL-Server.

Im Portainer-Stack müssen `FOTOAPP_BASE_URL` und ein zufälliger, geheimer
`FOTOAPP_SETUP_TOKEN` mit mindestens 32 Zeichen gesetzt werden. Der Schlüssel
wird einmalig im Einrichtungsformular eingegeben. Ein Schlüssel kann lokal mit
`php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'` erzeugt werden. Ihn nicht
in Git speichern oder weitergeben. Optional sind `FOTOAPP_PORT`
(Standard 8080) und `FOTOAPP_BIND_IP` (127.0.0.1). Die Standardbindung erlaubt
nur Zugriff vom Docker-Host; für VPN oder ein internes Netz muss die Bindung
angepasst und durch Firewall-Regeln geschützt werden. Die Einrichtung nur über
eine vertrauenswürdige, geschützte Verbindung durchführen.

Beim ersten Aufruf fragt der Installer nach dem Einrichtungsschlüssel, einer
neuen, leeren MySQL-Datenbank auf dem vorhandenen Server und einem neuen
Administrator. Der MySQL-Benutzer benötigt Rechte zum Erstellen und Benutzen
der Tabellen. `localhost` als MySQL-Host bezeichnet innerhalb des Containers
diesen Container, nicht den Linux-Server. Der Installer erstellt keine
Datenbank und verweigert bereits befüllte Datenbanken. Schlägt die Einrichtung
nach einer teilweisen Tabellenanlage fehl, muss die Datenbank vor einem erneuten
Versuch geprüft werden. Die MySQL-Zugangsdaten werden außerhalb des Webroots im
persistenten Volume unter `storage/data/database.json` gespeichert und sind im
Klartext enthalten; den Host und Backups entsprechend schützen.

Das Image-TAR enthält weder Datenbankdaten noch Uploads. Mit
`docker load -i fotoapp.tar` wird es auf dem Linux-Docker-Host geladen;
anschließend in Portainer einen Stack mit dem Inhalt von
`compose.portainer.yaml` erstellen und die Variablen setzen. Das bereitgestellte
Image ist für `linux/amd64` gebaut; für ARM muss ein passendes Image gebaut
werden. Ein Umbenennen oder Entfernen des Stack-Volumes kann Datenverlust
verursachen.

Für einen späteren Import reicht es, den Stack zunächst zu starten und das
Einrichtungsformular offen zu lassen. Falls ein lokales Exportpaket bereits im
Zielvolume liegt, kann seine Übernahme im Formular angefordert werden. Sie
ersetzt auch den gerade angelegten Administrator; danach gelten die
Benutzerkonten des Pakets. Alternativ die Einrichtung zunächst abschließen und
den Import später unter **Servermigration** starten.

## Lokale Daten auf den Zielserver übertragen

Dieser Weg exportiert die **lokale MySQL-App**, nicht die Daten des alten
Servers. Bei einer anschließenden finalen Servermigration werden die lokalen
Benutzer, Aufträge, Fotos und Einstellungen auf dem Ziel durch die Daten des
alten Servers ersetzt, nicht zusammengeführt.

1. Zunächst getrennte, wiederherstellbare Backups der lokalen Datenbank und des
   `storage`-Verzeichnisses sowie, falls bereits Daten vorhanden sind, des
   Zielvolumes und der Ziel-MySQL-Datenbank erstellen.
2. Im lokalen Projektordner das aktuelle Image bauen und alle drei Dienste
   anhalten. Auch andere Zugriffe auf dieselbe Datenbank und dieselben Dateien
   müssen während des Exports gestoppt sein. Der folgende einmalige Container
   verwendet die MySQL-Angaben der lokalen Compose-Konfiguration:

   ```powershell
   docker compose build fotoapp
   docker compose stop fotoapp scheduler migration-scheduler
   docker compose run --rm --no-deps --user www-data fotoapp php bin/export-local.php --confirm-stopped
   ```

   Der Befehl muss erfolgreich enden und gibt den Paketpfad als `path` aus.
   Auf dem Windows-Host liegt das Paket im Projekt unter
   `storage\exports\export-...`. Es enthält Benutzer samt Passworthashes,
   Aufträge, Einstellungen und Uploads. Die Quelldatenbank-Konfiguration und
   Migrationspasswörter werden nicht exportiert. Bei fehlgeschlagenem Export
   ein unvollständiges Verzeichnis nicht importieren.
3. Das **gesamte** Exportverzeichnis einschließlich `package.json` vertraulich
   und über einen authentifizierten Kanal auf den Linux-Zielhost übertragen.
   Es enthält sensible Daten. Die Prüfsummen erkennen Beschädigungen, schützen
   aber nicht gegen absichtliche Manipulation durch Dritte.
4. Den Portainer-Stack mindestens einmal starten, damit Docker das Volume
   initialisiert. Den tatsächlichen Namen des App-Containers in Portainer oder
   mit `docker ps` ermitteln. Die folgenden Platzhalter auf dem Linux-Zielhost
   anpassen; das Importverzeichnis darf noch nicht existieren:

   ```sh
   APP_CONTAINER='<app-containername>'
   EXPORT_DIR='<absoluter-pfad-zum-übertragenen-exportverzeichnis>'
   docker exec --user www-data "$APP_CONTAINER" mkdir -p /var/www/html/storage/migration
   docker exec --user www-data "$APP_CONTAINER" mkdir /var/www/html/storage/migration/local-import
   docker cp "$EXPORT_DIR/." "$APP_CONTAINER:/var/www/html/storage/migration/local-import/"
   docker exec --user root "$APP_CONTAINER" chown -R www-data:www-data /var/www/html/storage/migration/local-import
   ```

   Nur fortfahren, wenn **alle** Befehle erfolgreich waren. Ein bereits
   vorhandenes Importverzeichnis nicht überschreiben: erst seinen Inhalt und
   laufende Aufträge prüfen. Das Paket während des Imports nicht verändern.
5. Im Installer die lokale Übernahme auswählen oder als Administrator unter
   **Servermigration → Lokalen Export übernehmen** bestätigen. Der
   `migration-scheduler` prüft das Paket und importiert es. Den Status durch
   Aktualisieren der Seite prüfen; er steht auch in
   `storage/data/migration-local-import-status.json`. Danach mit einem
   übernommenen Benutzer anmelden und Benutzer, Aufträge, Fotos und
   Einstellungen prüfen. Die automatische Foto-Aufbewahrung ist nach der
   Übernahme deaktiviert.

Die lokale App kann nach abgeschlossenem Export mit `docker compose up -d`
wieder gestartet werden. Spätere Änderungen sind nicht im exportierten
Snapshot enthalten. Exportpakete und auf den Zielhost kopierte Pakete nach
erfolgreicher Prüfung entsprechend den eigenen Sicherheits- und
Aufbewahrungsregeln behandeln.

## Demo-Zugänge (SQLite)

Beim ersten Start mit SQLite werden zwei Demo-Accounts angelegt:

- Admin: `admin` / `Admin123!`
- User: `scanner` / `Scanner123!`

Bitte diese Passwörter nach dem ersten Login ändern, bevor die App produktiv genutzt wird.
Bei der MySQL-Einrichtung wird stattdessen der im Installer angegebene
Administrator erstellt.

## Speicher

Ohne FTP/SFTP werden Fotos lokal unter `storage/uploads` gespeichert und über die Anwendung ausgeliefert.

Wenn ein Remote-Ziel konfiguriert wird, versucht die App zusätzlich dort zu speichern.
Dieses optionale Ziel für neue Fotos ist unabhängig von der Servermigration und
muss für einen Migrationstest nicht eingerichtet werden.

## SQLite-Schema

Das SQLite-Backend für die Benutzerverwaltung ist in [database/schema.sql](database/schema.sql) definiert.

## MySQL

MySQL speichert Benutzer sowie Auftrags- und Fotometadaten. Einstellungen und
Fotodateien liegen weiterhin in Dateien. Lokal bleibt SQLite der Standard,
sofern MySQL nicht ausdrücklich konfiguriert wurde. Der Portainer-Stack
verwendet MySQL.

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

## Servermigration: Test, Kopie und finale Übernahme

Unter **Servermigration** SFTP oder FTP, Host, Port, Benutzer,
Passwort und die absoluten Quellpfade zum `storage`-Verzeichnis der alten App
und zum separaten Upload-Verzeichnis eintragen. Das Quell-`storage` muss
`app.sqlite`, `data` und `manifests` enthalten. Für SFTP ist der SHA256-
Fingerprint des Server-Hostschlüssels erforderlich; diesen auf einem
vertrauenswürdigen zweiten Weg prüfen. FTP ist unverschlüsselt; SFTP bevorzugen.
SFTP nutzt üblicherweise Port 22, FTP Port 21; abweichende Ports des Servers
verwenden. Der Hostname muss **im Docker-Container** auflösbar und erreichbar
sein, nicht nur auf dem Windows-Host. Bei VPN-/internen Namen kann eine
Container-DNS- oder Netzwerk-Konfiguration nötig sein; alternativ eine
bestätigte Server-IP verwenden. Der SFTP-Fingerprint bleibt auch bei Eingabe
einer IP erforderlich.
Mit **Verbindung speichern** lassen sich die Zugangsdaten unabhängig von den
Quellpfaden speichern; sie werden nicht auf ihre Richtigkeit geprüft. Ein
SFTP-Fingerprint darf zunächst fehlen, ist aber für jede Verbindung und
Pfadauswahl erforderlich. Das Passwort wird nicht erneut angezeigt; beim
Wechsel von Server, Protokoll, Port oder Benutzer muss es erneut eingegeben
werden. Dabei werden zuvor gespeicherte Quellpfade zurückgesetzt. Eine aktive
Zeitplanung muss vor dem separaten Speichern der Verbindung deaktiviert werden.
Über **Verzeichnis auswählen** lassen sich die lesbaren Unterverzeichnisse
des Quellservers öffnen und als Storage- oder Uploadpfad übernehmen. Anschließend
**Migrationseinstellungen speichern** wählen, um beide Pfade dauerhaft zu
speichern. Die Auswahl folgt keinen symbolischen Links.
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

Nach dem Speichern die Übernahme bestätigen und **Testmigration starten** wählen.
Der Hintergrundauftrag
Er wählt zehn unterschiedliche Gruppen aus Auftragsnummer und Benutzer aus,
kopiert sämtliche zugehörigen Erfassungen und Bilder und übernimmt sie in die
aktive MySQL-App. Dafür werden alle Quellmanifeste gelesen, damit auch spätere
Erfassungen derselben Gruppen berücksichtigt werden. Das kann bei vielen
Dateien dauern. Es werden nur die ausgewählten Bilder übertragen. Die Quelle
wird nicht verändert; eine aktive Quelle ist jedoch kein konsistenter Snapshot.
Bei weniger als zehn Gruppen, fehlenden Bildern, abweichenden Benutzern oder
bereits vorhandenen Auftragsgruppen bzw. Bildern bricht der Test mit einer
Fehlermeldung ab, statt Daten zu überschreiben. Die Auftragsbenutzer müssen im
Ziel mit gleicher ID und gleichem Benutzernamen bereits vorhanden sein;
Benutzer und Einstellungen werden durch den Test nicht verändert.
Die übernommenen Testaufträge sind in der Suche sichtbar und können dort
gelöscht werden. Eine Gruppenlöschung entfernt alle Erfassungen der Gruppe.
Die Test-Zwischenkopien liegen in separaten `storage/migration/test-*`-Ordnern
und werden nicht automatisch gelöscht.
Der Status oben auf der Servermigrationsseite zeigt Warteschlange, Auswahl,
Kopie, Übernahme, Ergebnis und Fehler.
Beim Test zeigt der Prozentbalken zunächst den Anteil der gelesenen Manifeste
und danach den Fortschritt beim Kopieren der ausgewählten Bilder und Daten.
Beim vollständigen Kopierlauf wird die Zahl der Dateien vorab gezählt;
Änderungen der Quelle können diese Schätzung beeinflussen. Bei einer finalen Übernahme folgen nach der Kopie
noch Inhaltsprüfung und Datenübernahme. Erst der Status **Abgeschlossen**
zeigt 100 % für den gesamten Lauf.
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

Ein reiner Kopierlauf ist kein konsistenter Live-Snapshot und ändert die aktive
App nicht. Eine erfolgreiche Testmigration oder Zwischenkopie ist **keine**
Freigabe, den alten Server abzuschalten.

Für die **finale Übernahme**:

1. Unabhängige, wiederherstellbare Backups von Quelle und Ziel erstellen und
   freien Platz für frische Kopie, Sicherung und Ziel prüfen. Die Quelle muss
   SQLite bzw. dateibasierte Benutzer und dateibasierte Manifeste verwenden;
   eine alte App mit MySQL als aktivem Backend wird nicht unterstützt.
2. Die alte App und alle schreibenden Prozesse **vor der Bestätigung** sauber
   stoppen und bis zur Abschlussprüfung gestoppt lassen. Sicherstellen, dass
   keine anderen Prozesse SQLite, Einstellungen oder Uploads ändern. Die App
   kann diese Schreibpause über FTP/SFTP nicht selbst überprüfen.
3. In **Servermigration** Benutzerquelle, **Einmalig**, zukünftiges Datum und
   Uhrzeit (Europe/Zurich) einstellen und den Kopierlauf aktivieren. Finale
   Übernahme und beide Bestätigungen auswählen und speichern. Bei
   unterschiedlichen SQLite- und `users.json`-Benutzerbeständen bricht die
   automatische Auswahl ab; erst nach Prüfung des alten Servers die aktive
   Benutzerquelle ausdrücklich wählen.
4. Der Scheduler erstellt zum Termin eine **frische** Kopie. Er liest alle
   Quelldateien erneut für einen SHA-256-Vergleich, prüft SQLite, Benutzer,
   Manifeste und Fotoverweise und übernimmt nur bei Erfolg. Das zweite Lesen
   benötigt zusätzlich Zeit und Bandbreite. Während der Übernahme sind
   Webzugriffe gesperrt; Zielbenutzer, Aufträge, Fotos und Einstellungen werden
   ersetzt, nicht zusammengeführt. Sitzungen werden beendet und die
   Foto-Aufbewahrung deaktiviert.
5. Am Morgen Status und Fehler unter **Servermigration** prüfen; Details stehen
   in `storage/data/migration-status.json` und den Logs des
   `migration-scheduler`-Containers. `completed` bedeutet, dass die technische
   Übernahme durchgelaufen ist, ersetzt aber nicht die manuelle Prüfung:
   Benutzeranmeldung, Anzahl und Stichproben von Aufträgen und Fotos,
   Einstellungen sowie unabhängige Backups kontrollieren. Erst danach über eine
   Abschaltung des alten Servers entscheiden.

Ein finaler Termin wird höchstens eine Stunde nach dem vorgesehenen Zeitpunkt
nachgeholt; ein fehlgeschlagener Lauf wird nicht automatisch wiederholt.
Abhängig von Dateianzahl und Netzwerk kann die Übernahme wesentlich länger als
eine Stunde dauern; die Grenze betrifft nur den Start.

Vor dem Dateitausch und MySQL-Import legt die App eine Sicherung unter
`storage/recovery/cutover-...` auf **demselben Volume** an. Diese ersetzt kein
externes Backup. Bei Absturz oder unklarem Transaktionsstatus kann
`storage/cutover.json` bestehen bleiben und die App mit HTTP 503 gesperrt sein.
Den Marker nicht blind löschen und keinen neuen Import erzwingen: Datenbank,
Sicherungsordner und aktive Dateien zuerst fachkundig prüfen und aus einem
unabhängigen Backup wiederherstellen. Eine automatische Wiederherstellung
dieses Zustands ist nicht implementiert.

## Foto-Aufbewahrung

Die automatische Löschung ist standardmäßig deaktiviert und lässt sich in den
Admin-Einstellungen aktivieren und auf 200 Tage oder einen anderen Zeitraum
einstellen. Auch die tägliche Uhrzeit lässt sich dort einstellen (Standard:
03:00 Uhr Schweizer Zeit). Sie benötigt MySQL und den Docker-Service `scheduler`.
Wenn dieser zum eingestellten Zeitpunkt nicht läuft, erfolgt der nächste Versuch
am folgenden Tag.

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

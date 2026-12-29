# Updates dieses Forks

Das Admin-Dashboard fragt stabile GitHub-Releases von `juli22292/FeatherPanel` ab. Entwürfe, Vorabversionen und Tags außerhalb der Formate `vMAJOR.MINOR.PATCH` und `vMAJOR.MINOR.PATCH.BUILD` werden ignoriert. Die installierte Version steht in `APP_VERSION`. Ein Klick auf „Nach Updates suchen“ aktualisiert die Abfrage nach frühestens einer Minute; sonst werden Ergebnisse 15 Minuten zwischengespeichert.

## Installer: Neuinstallation und Umstieg vom offiziellen FeatherPanel

```bash
curl -fsSL https://raw.githubusercontent.com/juli22292/FeatherPanel/main/install.sh | sudo bash
```

Der Installer erkennt selbst, was auf dem Server ist:

| Gefunden | Was passiert |
| --- | --- |
| Kein Panel | Neuinstallation unter `/var/www/featherpanel` samt Host-Updater. Fehlt Docker, bietet er dessen Installation an. |
| Offizielles FeatherPanel (stabile Version 1.5.0 bis 1.6.0, mit Docker) | Prüfung, Rückfrage, Umstieg auf diese Version |
| Diese Version | Das Panel bleibt unverändert. Fehlt der Host-Updater oder ist er veraltet, richtet er ihn auf Rückfrage ein. |
| Alles andere | Er nennt den Grund und ändert nichts. |

Wer als `root` angemeldet ist, lässt `sudo` weg. Nur prüfen, ohne etwas zu ändern:

```bash
curl -fsSL https://raw.githubusercontent.com/juli22292/FeatherPanel/main/install.sh | sudo bash -s -- --pruefen
```

Weitere Optionen: `--ja` beantwortet alle Rückfragen mit Ja, `--port` und `--nur-lokal` gelten für Neuinstallationen. Gebraucht werden ein 64-Bit-Intel/AMD-Server mit systemd und Python ab 3.9 (Debian 11, Ubuntu 22.04 oder neuer).

### Ablauf des Umstiegs

1. Er prüft Container, Compose-Datei, Volumes, Passwörter und Speicherplatz. Eigene Host-Einträge (`extra_hosts`) aus `docker-compose.yml` oder `docker-compose.override.yml` übernimmt er, andere Anpassungen, die verloren gingen, lehnt er ab.
2. Er lädt die Images, während das Panel weiterläuft.
3. Er hält das Panel an und sichert Datenbank, Volumes, Compose-Datei und `.env` unter `/var/www/featherpanel/fork-update-backups/`. Wings und Gameserver laufen weiter.
4. Er startet diese Version mit denselben Volumes, Passwörtern und demselben Port. Eine `docker-compose.override.yml` benennt er dabei in `docker-compose.override.yml.vor-umstieg-…` um.
5. Er vergleicht die Daten, prüft die Erreichbarkeit und ersetzt den offiziellen Host-Updater.

Schlägt Schritt 3 bis 5 fehl, stellt er den alten Stand aus der Sicherung wieder her. Der Umstieg läuft als `featherpanel-fork-installer.service`: Eine getrennte SSH-Verbindung unterbricht ihn nicht, und nach einem Neustart des Servers mittendrin stellt der Dienst das alte Panel wieder her. Das Protokoll liegt unter `fork-update-backups/installer.log`.

Danach ist das Panel gesperrt, bis der Aktivierungsschlüssel eingetragen ist. Der Installer zeigt die Installations-ID, für die der Anbieter ihn ausstellt. Zurück geht es später über [Zum offiziellen FeatherPanel wechseln](#zum-offiziellen-featherpanel-wechseln).

## Ein bestehendes Panel aktualisieren

Ein bereits installiertes Panel behält seine Datenbank, Konfiguration und Docker-Volumes, wenn es mit demselben Compose-Projekt und denselben Volumes aktualisiert wird. Für Neuinstallationen und für den Umstieg vom offiziellen FeatherPanel gibt es den [Installer](#installer-neuinstallation-und-umstieg-vom-offiziellen-featherpanel).

Für die Update-Schaltfläche ab Version 1.4.3 wird einmalig ein Host-Dienst benötigt. Er läuft außerhalb der Panel-Container und hat Zugriff auf Docker, damit das Backend keinen Docker-Socket erhält. Auf einem Linux-Host mit systemd und einem bereits laufenden **Fork-Compose-Projekt `featherpanel`**:

```bash
sudo bash deploy/fork-updater/install.sh /absoluter/pfad/docker-compose.yml /absoluter/pfad/panel.env
```

Der Installer prüft die vier Fork-Images, richtet einen geheimen Token ein und startet `featherpanel-fork-updater.service` an der Docker-Host-Gateway-Adresse auf Port 9418. Danach muss der Backend-Container mit derselben Compose-Datei neu erstellt werden, damit er `DOCKER_UPDATER_TOKEN` erhält. Prüfe anschließend `systemctl status featherpanel-fork-updater.service` und die Update-Seite im Adminbereich.

Vor einem Wechsel auf v1.5.6 muss ein älterer Host-Dienst einmalig mit dem Installer aus dem Quellcode von v1.5.6 aktualisiert werden. Der aktualisierte Dienst erkennt die Versionsnummer in beiden Backend-Dateipfaden.

**Version 1.4.2 kann sich nicht selbst über die Update-Schaltfläche auf 1.4.3 bringen.** Ihr Backend blockiert Updates aus GitHub-Releases. Für diesen ersten Schritt ist eine einmalige manuelle Aktualisierung des bestehenden Compose-Projekts auf die 1.4.3-Images nötig; erst dann kann die Schaltfläche für spätere Releases genutzt werden. Nur das Veröffentlichen von 1.4.3 auf GitHub ändert eine laufende Installation nicht.

Der Dienst nimmt keine frei wählbaren Images, Tags oder Befehle vom Panel an. Er liest das höchste stabile Release aus diesem Repository, prüft die aktuell laufenden Fork-Images, lädt die vier neuen Images, sichert Datenbank und persistente Volumes unter `fork-update-backups/` neben `panel.env`, setzt `FEATHERPANEL_IMAGE_TAG` und erstellt nur die vier Anwendungscontainer neu. Datenbank und Volumes bleiben bestehen. Der Dienst meldet Fehler und Sicherungspfad mit `systemctl status` beziehungsweise `journalctl -u featherpanel-fork-updater.service`. Ein fehlgeschlagenes Update erfordert Prüfung und gegebenenfalls Wiederherstellung aus der Sicherung; es erfolgt kein automatischer Rollback.

Falls die Container-Registry ein Release nicht liefert, kann der aktualisierte Host-Dienst die vier Docker-Archive aus demselben stabilen GitHub-Release laden. Er prüft die architekturspezifischen Dateinamen, die veröffentlichte Größe, die SHA-256-Prüfsumme und den enthaltenen Image-Tag. Der Neustart beginnt erst, wenn alle vier Images geladen sind. Für Releases mit Docker-Archiven muss ein älterer Host-Dienst vor dem Update einmalig über den Installer erneuert werden.

Ab 1.4.3.1 unterstützen Dashboard und Host-Updater auch vierteilige Versionsnummern. Ein unverändertes 1.4.3 ignoriert solche Releases noch; für den ersten Klick auf 1.4.3.1 müssen dessen GitHub-Prüfung und Host-Updater einmalig angepasst werden. Die lokale Testinstallation erhält diese Kompatibilitätsanpassung vor dem Test.

## Update-Verlauf und Wiederherstellung ab 1.5.7

Ein bereits eingerichteter Fork-Updater, der Docker-Archive von GitHub laden kann, installiert 1.5.7 über **Admin → System Updates**. Um das Update auf 1.5.7 bereits aufzuzeichnen, aktualisiere den Host-Dienst vor dem Klick auf „Update“ mit der Version aus dem 1.5.7-Quellcode.

Führe den folgenden Befehl auf dem Linux-System mit der Panel-Compose-Installation aus. Er setzt ein bereits eingerichtetes Fork-Update voraus und übernimmt dessen Konfigurationsdatei und Token.

```bash
sudo bash deploy/fork-updater/install.sh --renew
```

Der Befehl wartet, falls gerade ein Update läuft. Starte `featherpanel-fork-updater.service` bei älteren Versionen des Updaters nie während eines Updates neu: Das bricht das Update ab, und die Panel-Container bleiben gestoppt.

Der Verlauf erfasst Updates, die der neue Host-Dienst ausführt, einschließlich der angewendeten Datenbankmigrationen. Die Wiederherstellung verwendet den Datenbankdump und die lokalen Projektvolumes des letzten geeigneten Updates. Sie setzt voraus, dass dessen vier frühere Images noch lokal vorhanden sind und Datenbank und Volume-Zuordnung übereinstimmen. Ältere Sicherungen ohne Manifest bleiben für eine manuelle Wiederherstellung verfügbar.

Unter **Admin → System Updates → Update-Verlauf** startet ein Administrator die Wiederherstellung nach Eingabe der Zielversion und Bestätigung seiner Sitzung. Das Panel ersetzt seinen Datenstand durch die Sicherung und startet mit dem früheren Image-Tag. Vorher erstellt der Dienst eine weitere Sicherung des aktuellen Zustands. Daten nach dem Sicherungszeitpunkt gehen beim Umschalten verloren. Der Wiederherstellungsstatus steht auch im Journal des Host-Dienstes.

## Zum offiziellen FeatherPanel wechseln

Ab 1.6.2.2 kann ein Panel dieser Version auf das öffentliche FeatherPanel umgestellt werden. Das startet immer der Betreiber selbst. Der Anbieter kann über das Admin Control Center nur einen Hinweis schicken.

### Host-Updater einmal erneuern

Der Host-Updater aktualisiert sich nicht zusammen mit dem Panel. Auf dem Linux-System mit der Panel-Installation, im Quellcode von 1.6.2.2 oder neuer:

```bash
sudo bash deploy/fork-updater/install.sh --renew
```

Ist noch kein Host-Updater eingerichtet, richtet ihn der Befehl aus „Ein bestehendes Panel aktualisieren“ ein.

Ohne Quellcode auf dem Server geht es ab 1.6.2.3 auch so (Version anpassen):

```bash
cd "$(mktemp -d)" && curl -fsSL --fail-early -O "https://raw.githubusercontent.com/juli22292/FeatherPanel/v1.6.2.5/deploy/fork-updater/{install.sh,updater.py}" && sudo bash install.sh --renew
```

### Umstellen

Im Panel unter **ServerPanel System → Aktivierung → Auf das offizielle FeatherPanel umstellen**. Ist das Panel selbst nicht mehr erreichbar, geht es auch auf dem Server:

```bash
sudo python3 /etc/featherpanel/fork-updater/updater.py --config /etc/featherpanel/fork-updater/config.json --switch-to-official
```

Der Host-Updater

1. prüft Images, Speicherplatz und die offizielle Compose-Datei und lädt die offiziellen Images. Bis hierhin ändert sich nichts,
2. sichert Datenbank, Volumes, Compose-Datei und Einstellungen unter `fork-update-backups/`,
3. entfernt Tabellen, Spalten, Mailvorlagen und Einstellungen, die es nur in dieser Version gibt,
4. startet die offiziellen Images mit der offiziellen Compose-Datei unter `/var/www/featherpanel`,
5. richtet den offiziellen Host-Updater (`featherpanel-docker-updater.service`) ein und schaltet den eigenen ab.

Schlägt Schritt 3 oder 4 fehl, stellt er den Stand aus der Sicherung wieder her. Das Panel bleibt an derselben Adresse und demselben Port erreichbar.

Nicht automatisch entfernt werden Dienste auf anderen Rechnern, weil dort laufende Seiten daran hängen können: der Reverse-Proxy-Dienst auf dem NGINX-Server und der Helfer für VM-Gastzugänge auf Proxmox-Nodes. Bestehende Proxy-Einträge laufen dort unverändert weiter.

### Zurück zu dieser Version

Solange Sicherung und alte Images noch auf dem Server liegen:

```bash
sudo python3 /etc/featherpanel/fork-updater/updater.py --config /etc/featherpanel/fork-updater/config.json --return-to-fork
```

Alles, was seit der Umstellung im offiziellen Panel geändert wurde, geht dabei verloren.

## Meldung an den Anbieter

Ein aktiviertes Panel meldet sich einmal pro Stunde bei dem Panel, das seinen Schlüssel ausgestellt hat (`report_url` in `revoked.json`). Übertragen werden Installations-ID, Aktivierungsschlüssel, Panel-Version, Zustand und dadurch die IP-Adresse des Servers. IP-Adressen werden dort 30 Tage nach der letzten Meldung gelöscht. Ist das Ziel nicht erreichbar, läuft das Panel unverändert weiter.

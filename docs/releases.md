# Eigene Releases

Versionsnummern folgen `MAJOR.MINOR.PATCH` oder `MAJOR.MINOR.PATCH.BUILD`. Git-Tags beginnen mit `v`, zum Beispiel `v1.5.6.9`. Die aktuelle Fork-Version im Quellcode ist `1.5.7.8`.

Vor einem Release müssen `backend/boot/constants.php`, `backend/cli`, `backend/storage/cron/runner.php`, `backend/scripts/export-openapi.php` und `app` dieselbe Version enthalten. Für `v1.5.6` steht in `frontendv2/package.json` die Version `1.5.6`. Bei vierteiligen Versionsnummern wird der letzte Punkt für npm durch einen Bindestrich ersetzt. Ein Release-Tag wird erst nach erfolgreichem Build und Tests erstellt. Die GitHub Action `Fork Release` verweigert ein Tag, dessen Version nicht zum Backend und Frontend passt.

Pull Requests führen mit `Fork CI` Backend-Tests, Frontend-Build, Installer- und Updater-Prüfung sowie Docker-Builds aus. Ein `vX.Y.Z`- oder `vX.Y.Z.N`-Tag führt diese Prüfung erneut aus, baut vier eigene GHCR-Images und legt ein GitHub Release an. An das Release werden das Quellcode-Archiv und die vier Docker-Image-Archive `featherpanel-<dienst>-linux-amd64-<tag>.tar.gz` angehängt, die der [Host-Updater](updates.md) für ein Update herunterlädt. Es wird kein Server automatisch aktualisiert.

Wenn GHCR oder die Release-Pipeline ausfällt, kann ein Release mit Docker-Archiven auch von Hand veröffentlicht werden. Exportiere für jede unterstützte Architektur und jeden Dienst (`backend`, `frontendv2`, `mcp`, `async-runner`) das einzelne Image `ghcr.io/juli22292/featherpanel-<dienst>:<tag>` als gzip-komprimiertes Docker-Archiv. Benenne die Datei `featherpanel-<dienst>-linux-<architektur>-<tag>.tar.gz`, wobei die Architektur `amd64` oder `arm64` ist. Hänge alle vier Archive an das Release und prüfe Downloads und Prüfsummen, bevor du es stabil veröffentlichst. Auf bestehenden Installationen wird dazu der aktualisierte [Host-Dienst](updates.md) benötigt.

Version 1.4.2 ist das erste eigene Test-Update. Es korrigiert den Seitenleisten-Button und aktiviert die selbst gehosteten Anpassungen des Forks. Diese Funktionen sind von Mythic-Premium-Abonnements getrennt; Cloud-Vorteile und Support sind nicht enthalten.

Version 1.4.3 zeigt beim Dateiupload den tatsächlichen Dateinamen an. Sie enthält den Fork-Updater für spätere Updates über die Adminseite. Der erste Wechsel von 1.4.2 zu 1.4.3 erfordert die in [Updates](updates.md) beschriebene einmalige Einrichtung.

Version 1.4.3.1 ergänzt vierteilige Release-Versionen in der GitHub-Erkennung, im Host-Updater und in der Release-Pipeline. Für ein bereits laufendes 1.4.3 sind zur Anzeige dieses ersten vierteiligen Updates einmalig kompatible Prüfkomponenten erforderlich.

Version 1.4.3.2 übernimmt die Änderungen von Upstream v1.5.0 und behält die eigene Premium-Anpassung und den GitHub-Updatepfad bei.

Version 1.5.6 übernimmt die stabilen Upstream-Releases bis v1.5.5. Die eigene Premium-Anpassung und der GitHub-Updatepfad bleiben erhalten. Der aktualisierte Host-Dienst unterstützt sowohl alte als auch neue Backend-Images.

Version 1.5.7 ergänzt SMTP-Alternativen, editierbare Vorlagen für alle automatischen Panel-E-Mails, Testversand und ein Versandprotokoll. Der Update-Verlauf mit Wiederherstellung setzt den [Host-Updater aus dieser Version](updates.md#update-verlauf-und-wiederherstellung-ab-157) voraus.

Version 1.5.7.1 stellt die große Mailvorschau wieder her und erlaubt Panel-Root die Linux-Kontoverwaltung für QEMU- und LXC-Instanzen in Serverinfo.

Version 1.5.7.2 korrigiert den Status abgeschlossener LXC-Backups und ergänzt die Prüfung und Freigabe schreibender KI-Aktionen im Chat.

Version 1.5.7.3 übernimmt das offizielle FeatherPanel v1.5.6. Sie ergänzt die Freigabe für WebSpace-KI-Aktionen und verbindet den visuellen Mail-Editor mit der bestehenden großen Vorschau und dem Versandprotokoll.

Version 1.5.7.4 übernimmt den offiziellen Plugin-Patch aus FeatherPanel v1.5.7. Die Syntaxprüfung läuft im PHP-Prozess und stellt Addons nach fälschlichen Syntaxfehlern wieder her.

Version 1.5.7.5 stellt den vollständigen Mailvorlagen-Katalog wieder her und korrigiert die Aktivierung, Neuinstallation und Statusanzeige von Plugins.

Version 1.5.7.6 zeigt bei der DNS-Prüfung verwalteter Reverse Proxys, welche Prüfung fehlschlägt und welche zusätzlichen A- oder AAAA-Einträge die Freigabe verhindern. Für die Anzeige direkt aus dem Connector wird `deploy/reverse-proxy-edge/install.sh` auf dem öffentlichen NGINX-Host erneut ausgeführt. Ohne diesen Schritt ermittelt das Panel die Adressen selbst.

Version 1.5.7.7 führt eine Aktivierungssperre ein: Das Panel verlangt einen gültigen Aktivierungsschlüssel. Ohne gültigen Schlüssel bleibt das Panel hinter einem Overlay gesperrt. Administratoren (admin.root) geben den Schlüssel direkt im Panel ein, andere Nutzer sehen einen Hinweis. Der Klartextschlüssel liegt nicht im Quellcode, nur sein SHA-256-Hash.

Version 1.5.7.8 ersetzt den gemeinsamen Aktivierungsschlüssel durch eigene Schlüssel pro Installation und signiert Releases. Schlüssel werden im eigenen Panel unter System > Aktivierung ausgestellt, sobald dort der private Lizenzschlüssel hinterlegt ist; `deploy/signing/fp-keys.py` auf dem PC bleibt als Backup, siehe `deploy/signing/README.md`. Vor dem ersten signierten Release muss das GitHub-Secret `RELEASE_SIGNING_KEY` gesetzt sein, sonst bricht der Workflow ab. Damit der Host-Updater die Signatur prüft, wird `deploy/fork-updater/install.sh` auf dem Host einmal erneut ausgeführt.

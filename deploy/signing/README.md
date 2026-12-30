# Signaturschlüssel: Aktivierung und Releases

Ab Version 1.5.7.8 gibt es zwei Ed25519-Schlüsselpaare. Die geheimen Teile liegen nur auf deinem PC (und der Release-Schlüssel zusätzlich als GitHub-Secret). Ins Repository kommen nur die öffentlichen Schlüssel.

| Schlüssel | Wofür | Öffentlicher Teil steht in |
| --------- | ----- | -------------------------- |
| `license.key` | Aktivierungsschlüssel für Kunden-Panels ausstellen | `backend/app/Services/License/PanelLicense.php` (`PUBLIC_KEY`) |
| `release.key` | Releases signieren (GitHub-Secret `RELEASE_SIGNING_KEY`) | `deploy/fork-updater/updater.py` (`RELEASE_PUBLIC_KEY`) |

`fp-keys.py` braucht nur Python 3.9 oder neuer, keine weiteren Pakete. Es läuft unter Windows, macOS und Linux.

## Einmalig einrichten

```
python fp-keys.py init
```

Das legt den Ordner `~/featherpanel-keys` mit `license.key` und `release.key` an und zeigt die beiden öffentlichen Schlüssel an.

1. Sichere den Ordner, zum Beispiel auf einem USB-Stick. Wer `license.key` hat, kann Aktivierungsschlüssel ausstellen.
2. Lege in GitHub unter Settings > Secrets and variables > Actions ein Secret `RELEASE_SIGNING_KEY` an. Der Wert ist der Inhalt von `release.key` (eine Zeile mit 64 Zeichen).
3. Trage die beiden öffentlichen Schlüssel in die Dateien aus der Tabelle ein (oder schick sie an Claude). Erst danach ein Release bauen.

`python fp-keys.py pubkeys` zeigt die öffentlichen Schlüssel jederzeit wieder an.

## Aktivierungsschlüssel im eigenen Panel ausstellen

Alle Panels laufen mit demselben Release aus diesem Fork. Ausstellen funktioniert nur in dem Panel, in dem du deinen privaten Lizenzschlüssel hinterlegst:

1. Öffne in deinem Panel System > Aktivierung.
2. Füge unter „Aktivierungsschlüssel ausstellen“ den Inhalt von `license.key` ein und klicke auf „Ausstellen aktivieren“. Das Panel nimmt nur den Schlüssel an, der zum öffentlichen Schlüssel im Release passt. In Kunden-Panels lässt sich das deshalb nicht aktivieren.
3. Danach stellst du dort Schlüssel aus, siehst alle ausgestellten Schlüssel und kannst sie sperren.

Ab Version 1.6.2.6 ist ein Schlüssel 32 Zeichen lang und beginnt mit `sp_a_`. Trägt ein Kunde ihn ein, fragt sein Panel einmal bei deinem Panel nach (`report_url` in `revoked.json`) und bekommt die signierte Lizenz für seine Installation. Beim Eintragen muss dein Panel deshalb erreichbar sein und selbst mindestens Version 1.6.2.6 haben, danach nicht mehr.

Der Schlüssel wird verschlüsselt in der Datenbank deines Panels gespeichert. `license.key` bleibt auf deinem PC als Backup: Fällt dein Panel aus, stellst du mit `fp-keys.py` weiterhin gültige Schlüssel aus. Kunden können sie ab Version 1.6.2.6 aber erst eintragen, wenn unter deiner Adresse wieder ein Panel mit deinem `license.key` läuft. Schlüssel, die du am PC ausstellst, erscheinen nicht in der Liste im Panel.

Optional: Mit einem Fine-grained GitHub-Token (nur dieses Repository, Berechtigung „Contents: Read and write“) trägt das Panel gesperrte Schlüssel selbst in `revoked.json` ein. Ohne Token sperrt das Panel den Schlüssel nur bei sich, und du trägst die Schlüssel-ID von Hand ein (siehe unten).

## Aktivierungsschlüssel am PC ausstellen (Backup)

Der Kunde sieht im gesperrten Panel (oder unter System > Aktivierung, oder mit `php cli license`) seine Installations-ID, zum Beispiel `FP-1A2B-3C4D-5E6F-7A8B`.

```
python fp-keys.py issue FP-1A2B-3C4D-5E6F-7A8B --label "Kunde GmbH"
python fp-keys.py issue FP-1A2B-3C4D-5E6F-7A8B --label "Kunde GmbH" --days 365
```

Die letzte Zeile der Ausgabe ist der Aktivierungsschlüssel (beginnt mit `FP1.`). Er funktioniert nur im Panel mit dieser Installations-ID. Ohne `--days` läuft er nicht ab. Notiere dir die angezeigte Schlüssel-ID, falls du ihn später sperren willst.

`python fp-keys.py inspect <schlüssel>` zeigt, für wen und wie lange ein Schlüssel ausgestellt wurde.

## Schlüssel sperren

Trage die Schlüssel-ID in `backend/app/Services/License/revoked.json` auf dem Branch `main` ein:

```json
{
    "revoked": ["1dbe66c2ce53b962"]
}
```

Panels laden die Liste einmal pro Stunde von GitHub (sofort mit `php cli license refresh`). Mit dem Eintrag `"legacy"` wird der gemeinsame Schlüssel aus 1.5.7.7 gesperrt, sobald alle Kunden einen eigenen Schlüssel haben.

## Signierte Releases

Der Workflow „Fork Release“ erstellt `SHA256SUMS` mit den Prüfsummen aller Release-Dateien und signiert sie als `SHA256SUMS.sig`. Fehlt das Secret `RELEASE_SIGNING_KEY`, bricht der Release ab.

Der Host-Updater installiert ein Update nur, wenn die Signatur zu `RELEASE_PUBLIC_KEY` passt und jedes Docker-Archiv genau die signierte Prüfsumme hat. Bestehende Hosts bekommen die Prüfung, wenn `deploy/fork-updater/install.sh` einmal erneut ausgeführt wird.

Hinweis: `ed25519.py` ist eine reine Python-Umsetzung von RFC 8032 und nicht gegen Timing-Angriffe gehärtet. Signiere deshalb nur auf deinem eigenen PC oder im GitHub-Workflow.

# Kuvert – Anleitung

Teil A: GitHub lädt die Seite automatisch zu Strato hoch.
Teil B: Einmal-Kuverts auf Strato einrichten (Datenbank und Konfiguration).

---

## Teil 0 – Vorab prüfen, ob Strato alles kann

1. Im Strato-Menü nachsehen (siehe Liste unten).
2. `docs/strato-check.php` herunterladen und **ohne SFTP** über den **Webspace-Explorer** im Strato-Menü
   in denselben Ordner hochladen, in dem `index.html` liegt.
3. `https://kuvert.net/strato-check.php` öffnen und optional die MySQL-Daten eintragen.
4. Ergebnis (Screenshot) an Claude schicken und dann auf **„Prüfskript löschen“** klicken.
   Das Skript sperrt sich nach 2 Stunden ohnehin selbst.

Im Strato-Menü nachsehen:
- **Paketname** (z. B. „Hosting Basic/Plus/Pro“).
- **SFTP & SSH**: Kann ich einen SFTP-Zugang anlegen? Gibt es auch „SFTP + SSH“?
- **Datenbanken**: Wie viele MySQL-Datenbanken sind enthalten, und sind noch welche frei?
- **PHP-Version** einstellbar auf 8.1 oder neuer?
- **Cronjobs** (optional, nicht zwingend nötig).

## Teil A – Automatisches Deployment GitHub → Strato

Das Prinzip: Bei jedem Push auf `main` startet GitHub den Workflow `.github/workflows/deploy.yml`.
Der führt API- und Browser-Tests aus und lädt bei Erfolg alle Dateien per **SFTP** zu Strato hoch.
Gelöscht werden auf dem Server nur Dateien, die in `.github/entfernt.txt` stehen (früher Teil des Projekts).
`config.php`, Datenbank und Logs dort bleiben unangetastet.
Auf Pull Requests laufen nur die Tests, hochgeladen wird dabei nichts.
Nicht hochgeladen werden `tests/`, `docs/`, `.github/` und `README.md`.

### A1. SFTP-Zugang bei Strato anlegen

1. Auf strato.de oben rechts **Login** → im Kunden-Login anmelden.
2. Dein Paket wählen → **Datenbanken und Webspace** → **SFTP & SSH**.
3. **Neuen Zugang anlegen**:
   - Typ: **SFTP** reicht. „SFTP + SSH“ nimmst du, wenn du später auch Befehle auf dem Server ausführen willst.
   - Passwort: ein neues, langes Passwort, nur für GitHub. Notieren.
   - Startverzeichnis: `/`, also das Hauptverzeichnis des Webspace.
4. Notiere dir aus der Übersicht:
   - **Server/Host**: entweder `ssh.strato.de` (ältere Pakete) oder ein persönlicher Name wie
     `50xxxxxx03.ssh.w2.strato.hosting` (neuere Pakete)
   - **Benutzername**: z. B. `su15xxx9`, bei älteren Paketen die Domain ohne `www.` (z. B. `kuvert.net`)

### A2. Zielordner herausfinden

1. Im Strato-Menü → **Domains** → `kuvert.net` → **Einstellungen**/**Umleitung/Ziel**.
2. Dort steht, auf welchen **Ordner im Webspace** die Domain zeigt, z. B. `/kuvert` oder `/`.
3. Gegenprobe mit einem SFTP-Programm (z. B. FileZilla, Protokoll SFTP, Port 22) mit den Daten aus A1:
   Im Zielordner liegen die heutigen `index.html`, `impressum.html` usw.
4. Den Pfad **relativ zum Startverzeichnis** notieren, z. B. `kuvert` (ohne führenden Slash) oder `.` für das Hauptverzeichnis.

### A3. Secrets in GitHub eintragen

1. GitHub → Repository `iniist/Kuvert` → **Settings** → **Secrets and variables** → **Actions**.
2. **New repository secret**, viermal:

| Name | Wert |
|---|---|
| `STRATO_SFTP_HOST` | Host aus A1, z. B. `ssh.strato.de` |
| `STRATO_SFTP_USER` | Benutzername aus A1 |
| `STRATO_SFTP_PASSWORD` | Passwort aus A1 |
| `STRATO_TARGET_DIR` | Zielordner aus A2, z. B. `kuvert` |

3. Optional, aber empfohlen: **Settings** → **Environments** → `production` (entsteht beim ersten Lauf automatisch)
   → **Required reviewers** → dich selbst eintragen. Dann wartet jedes Deployment auf deinen Klick.

### A4. Erster Lauf

1. **Actions** → **Deploy zu Strato** → **Run workflow**.
2. Unter **Actions** zuschauen: Erst läuft `test`, dann `deploy`. Grüner Haken = fertig.
3. https://kuvert.net im Browser neu laden.

**Wenn es rot wird:**
- `Secrets fehlen`: Name in A3 vertippt (Groß-/Kleinschreibung beachten).
- `Login failed` / `530`: Benutzer, Passwort oder Host falsch.
- `No such file or directory`: `STRATO_TARGET_DIR` stimmt nicht. Mit FileZilla prüfen, was nach dem Login zu sehen ist.

### A5. Wenn „Host key verification failed“ erscheint

Das Deployment schickt dein Passwort nur an den Server, dessen Schlüssel in `.github/strato-hostkey` steht.
Schlägt das fehl, hat Strato den Server oder seinen Schlüssel getauscht, oder jemand sitzt in der Leitung.
Frag im Zweifel den Strato-Support nach dem aktuellen ED25519-Hostkey, bevor du die Datei änderst.

Ab jetzt gilt: **Push auf `main` = live.** Arbeite deshalb auf eigenen Branches und merge erst, wenn alles passt.

---

## Teil B – Einmal-Kuverts auf Strato einrichten

1. **Datenbank**: Strato-Menü → **Datenbanken und Webspace** → **Datenbanken verwalten** → neue MySQL-Datenbank.
   Host, Datenbankname, Benutzer und Passwort notieren.
2. **Konfiguration**: `api/config.sample.php` lokal kopieren, ausfüllen und per SFTP hochladen,
   am besten als `kuvert-config.php` **in den Ordner über** dem Zielordner (dann ist sie nicht aus dem Web erreichbar).
   Liegt die Seite direkt im Hauptverzeichnis, stattdessen als `api/config.php` hochladen.
   Die Datei kommt nie ins Git, das Deployment überschreibt sie nicht.

```php
'secret' => '…',   // openssl rand -hex 32
'db'     => ['dsn' => 'mysql:host=…;dbname=…;charset=utf8mb4', 'user' => '…', 'pass' => '…'],
```

   Optional für E-Mail-Meldungen (Postfach vorher bei Strato anlegen):

```php
'mail' => ['enabled' => true, 'transport' => 'smtp', 'from' => 'kuvert@kuvert.net',
           'smtp' => ['host' => 'smtp.strato.de', 'port' => 465, 'secure' => 'ssl',
                      'user' => 'kuvert@kuvert.net', 'pass' => '…']],
```

   `secret` danach nicht mehr ändern, sonst müssen alle ihre Adresse neu bestätigen.

3. **PHP-Version**: Strato-Menü → Einstellungen → PHP-Version auf **8.1 oder neuer** stellen.
4. **Prüfen**:
   - `https://kuvert.net/api/index.php?a=config` → JSON
   - `https://kuvert.net/api/config.php` → **403**
   - In der App ein Einmal-Kuvert an dich selbst schicken und öffnen.

Tabellen legt die API selbst an und ergänzt neue Spalten bei Updates automatisch.

**Überbleibsel aus der Zeit mit Lizenzen:** Die Einträge `license`, `buy_url`, `manage_url`, `price_label`, `pro_launched` und
`contact_email` in der Konfiguration sowie die Tabellen `kv_licenses` und `kv_usage` werden nicht mehr benutzt und können weg.

# Kuvert

Quelltext: https://github.com/iniist/Kuvert

**Tippen. Versiegeln. Teilen.**
Geheimnisse verschicken, im Browser verschlüsselt, kostenlos und ohne Konto. Es gibt zwei Arten:

| | Link-Kuvert | Einmal-Kuvert |
|---|---|---|
| Wo liegt die Nachricht? | nur im Link | als Chiffretext auf dem Server, bis sie geöffnet wird |
| Nach dem Lesen | bleibt lesbar, solange der Link existiert | gelöscht |
| Verschlüsselung | mit Passwort (ohne Passwort nur kodiert) | immer, Schlüssel nur im Link |
| Lesebestätigung | keine | Status-Link, Browser-Meldung, E-Mail |
| Länge | ca. 900 Zeichen | bis 20.000 Zeichen |

---

## Link-Kuverts

Du tippst eine vertrauliche Nachricht (z. B. ein Passwort), vergibst optional ein Passwort und teilst den erzeugten Link oder QR-Code. Die Empfängerin öffnet den Link, gibt das Passwort ein und sieht die Nachricht. Auf dem Server wird dabei nichts gespeichert.

### Wie es funktioniert

Der gesamte Inhalt steckt hinter dem `#` (Fragment) im Link. Dieser Teil der URL wird vom Browser **nie an den Server gesendet** — er bleibt rein lokal. Die Seite liest ihn beim Laden aus und baut daraus die Nachricht zurück.

- **Ohne Passwort:** Der Text wird nur Base64-kodiert (URL-sicher). Das ist *nicht geheim* — jeder mit dem Link kann mitlesen. Es macht den Inhalt nur unleserlich auf den ersten Blick.
- **Mit Passwort:** Der Text wird im Browser per **AES-GCM (256 Bit)** verschlüsselt. Der Schlüssel wird per **PBKDF2 (SHA-256, 600.000 Iterationen)** aus dem Passwort abgeleitet. Salt (16 Byte) und IV (12 Byte) werden zufällig erzeugt und dem Chiffretext vorangestellt. Ohne das richtige Passwort ist die Nachricht nicht lesbar.

Alles passiert über die native [Web Crypto API](https://developer.mozilla.org/en-US/docs/Web/API/Web_Crypto_API) des Browsers. Keine externen Krypto-Bibliotheken.

### Sicherheitsmodell (ehrlich)

**Was geschützt ist:** Mit Passwort kann niemand die Nachricht lesen, der nur den Link hat — weder ein Netzwerk-Mitleser noch der Hosting-Anbieter, weil der `#`-Teil nie übertragen wird.

**Was du wissen solltest:**

- **Keine automatische Selbstzerstörung.** Ohne Server gibt es kein „nach einmal Lesen weg", dafür gibt es Einmal-Kuverts. Der Link funktioniert, solange er existiert. Lösch ihn dort, wo du ihn geteilt hast, wenn er erledigt ist. Der Vorteil: Es liegt nichts herum, das gestohlen werden könnte.
- **Teile das Passwort über einen anderen Kanal** als den Link. Liegen Link und Passwort im selben Chat, ist der Schutz hinfällig.
- **Ohne Passwort ist nichts geheim**, nur kodiert.
- **Länge:** Ein Link fasst nur wenige tausend Zeichen — ideal für Passwörter und kurze Notizen, nicht für Dateien. Verschlüsselung vergrößert den Link (Salt + IV + Prüfsumme).
- Die Sicherheit hängt an der Stärke des gewählten Passworts.

## Keine externen Anfragen

Die Seite lädt **nichts** von Drittanbietern:

- Schriften (Newsreader, Geist Mono, OFL-Lizenz) liegen lokal in `fonts/` (via [Fontsource](https://fontsource.org/)).
- Die QR-Bibliothek ([qrcode-generator](https://github.com/kazuhikoarase/qrcode-generator)) liegt lokal als `qrcode.js`.

Du kannst das selbst prüfen: Öffne den Netzwerk-Tab deines Browsers und beobachte beim Versiegeln eines Link-Kuverts: Es geht keine einzige Anfrage hinaus. Bei Einmal-Kuverts siehst du, dass nur Chiffretext und Hashes hochgeladen werden.

## Dateien

```
index.html        Startseite: Erklärung, Werkzeug zum Ausprobieren, Empfänger-Ansicht für Link-Kuverts (#0…/#1…)
home.js           Logik der Startseite
app.html, app.js  Die App (kuvert.net/app): Link-Kuvert und Einmal-Kuvert in einem Werkzeug
free-crypto.js    Verschlüsselung der Link-Kuverts (AES-GCM, PBKDF2)
pro.html, pro.js  Einmal-Kuvert: Erklärung, Empfänger- (#p1…) und Status-Ansicht (#s1…)
pro-crypto.js     Verschlüsselung der Einmal-Kuverts (Web Crypto, HKDF)
pro-core.js       Gemeinsam für App und pro.html: Server-API, „Deine Kuverts“
site.js           Gemeinsam: Farbschema, Navigation, Handy-Menü, Einblenden
kuvert.css        Design-System für alle Seiten
fonts.css, fonts/ Lokale Schriften (Newsreader, Geist Mono)
qrcode.js         QR-Code-Bibliothek (lokal, MIT-Lizenz, von kazuhikoarase)
api/              PHP-Backend (nur api/index.php ist öffentlich)
robots.txt, sitemap.xml, llms.txt, .htaccess, 404.html, favicon.svg, og-image.png

docs/             Anleitung, Strato-Check, JSON-LD- und OG-Bild-Generator (wird nicht hochgeladen)
tests/            API-, SEO- und Browser-Tests (wird nicht hochgeladen)
```

---

## Einmal-Kuverts

Nachrichten, die sich **nach dem Lesen löschen**, mit **Lesebestätigung**. Gegen Missbrauch gibt es ein Tageskontingent
pro Anschluss (`limits.daily_creates_per_ip`).

### So läuft es ab

1. Der Browser erzeugt einen zufälligen 256-Bit-Schlüssel `K` und verschlüsselt die Nachricht (AES-GCM).
   Mit Passwort fließt zusätzlich `PBKDF2(Passwort, 600.000 Runden)` in den Schlüssel ein.
2. Hochgeladen werden nur der **Chiffretext** und `SHA-256(token)`. `token` wird per HKDF aus demselben
   Material abgeleitet wie der Schlüssel.
3. Der Link sieht so aus: `https://kuvert.net/pro.html#p1.<id>.<K>`. `K` steht hinter dem `#` und erreicht den Server nie.
4. Beim Öffnen leitet der Empfänger-Browser aus `K` (+ Passwort) das `token` ab und legt es vor.
   Nur wenn es stimmt, gibt der Server den Chiffretext heraus, und zwar an **genau einen** Browser.
5. Dieser Browser bestätigt den Empfang (`ack`), dann löscht der Server sofort. Bricht vorher die Verbindung ab, darf
   nur er mit seinem Zufallswert (`claim`) noch 10 Minuten lang erneut abholen (`limits.claim_seconds`).
6. Ein falsches Passwort lehnt der Server ab, **ohne** den Chiffretext herauszugeben. Wer nur den Link hat, kann also nicht
   offline raten. Nach 5 Fehlversuchen wird die Nachricht vernichtet, auch bei gleichzeitigen Anfragen.
7. Der Absender bekommt einen **Status-Link** (`#s1.<id>.<statusToken>`) und auf Wunsch eine Browser-Meldung (solange die App offen ist) oder eine **E-Mail**.
   Mails gehen nur an Adressen, die per 6-stelligem Code bestätigt wurden. Die Bestätigung liegt als signiertes Token im Browser,
   der Server führt keine Adressliste. Die Adresse steht nur bis zum Öffnen oder Ablauf beim Kuvert (`api/_lib/mail.php`).
8. Wer das Kuvert zuerst öffnet, gewinnt. Der eigentliche Empfänger sieht dann „Bereits geöffnet“, ein Abfangen fällt also auf.

Der Server speichert: Chiffretext, Hashes, Zeiten und Fehlversuche, dazu kurzzeitig einen HMAC der IP-Adresse als Zähler.
Der Zustand („geöffnet am …“) bleibt 7 Tage abrufbar. Aufgeräumt wird bei API-Aufrufen (höchstens einmal pro Minute)
und stündlich über `.github/workflows/aufraeumen.yml`.

### Einrichtung auf Strato

1. **Datenbank:** Im Strato-Kundenmenü eine MySQL-Datenbank anlegen (Host, DB-Name, Benutzer, Passwort notieren).
2. **Konfiguration:** `api/config.sample.php` kopieren und ausfüllen:
   - am besten als `kuvert-config.php` **eine Ebene über** dem Ordner, auf den die Domain zeigt (nicht per Web erreichbar),
   - alternativ als `api/config.php` (durch `.htaccess` geschützt).
   - `secret` setzen: `openssl rand -hex 32` (geht auf jedem Mac/Linux)
   - für E-Mail-Meldungen optional `mail` ausfüllen (Postfach bei Strato, `mail.enabled = true`)
3. **Hochladen:** alles außer `tests/` (und ohne `.git`). Die Tabellen werden beim ersten Aufruf automatisch angelegt.
4. **Prüfen:**
   - `https://kuvert.net/api/index.php?a=config` muss JSON liefern.
   - `https://kuvert.net/api/config.php` und `https://kuvert.net/api/_lib/bootstrap.php` müssen **403** liefern.
5. **PHP-Version:** 8.1 oder neuer (im Strato-Menü einstellbar). Benötigt wird PDO (mysql).
6. Optional: `php -q api/_cli/cleanup.php` als Cronjob, falls du nicht über GitHub aufräumen lässt.

### Lokal entwickeln & testen

```bash
bash tests/run.sh          # startet PHP-Server mit SQLite, API-Tests (node:test) + Browser-Test (Playwright)
bash tests/run.sh api      # nur API-Tests
bash tests/run.sh e2e      # nur Browser-Test
# gegen MySQL/MariaDB:
KUVERT_TEST_DSN='mysql:host=localhost;dbname=kuvert_test;charset=utf8mb4' KUVERT_TEST_USER=… KUVERT_TEST_PASS=… bash tests/run.sh
```

## Deployen

Jeder Pull Request wird getestet (API mit SQLite und MySQL, Oberfläche mit Chromium). Bei jedem Push auf `main` lädt
GitHub Actions die Seite danach per SFTP zu Strato hoch (`.github/workflows/deploy.yml`, ohne `tests/`, `docs/`, README).
Wer eine Datei aus dem Projekt entfernt, trägt sie in `.github/entfernt.txt` ein, dann verschwindet sie auch vom Server.
Einrichtung Schritt für Schritt: **[docs/ANLEITUNG.md](docs/ANLEITUNG.md)**.

Die Seite nimmt automatisch die Domain, auf der sie läuft (`location.origin`), als Basis für erzeugte Links.

## Technik

- Vanilla HTML/CSS/JavaScript, kein Build, keine Frameworks.
- Web Crypto API (AES-GCM, PBKDF2, HKDF).
- Einmal-Kuverts: PHP 8.1+, PDO (MySQL/MariaDB oder SQLite), keine Abhängigkeiten, kein Composer.
- qrcode-generator für QR-Codes (Canvas).
- Fontsource für selbst gehostete Schriften.

## Lizenz

MIT — siehe [LICENSE](./LICENSE).
`qrcode.js` steht ebenfalls unter MIT (© Kazuhiko Arase).

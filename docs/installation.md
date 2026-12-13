# Installation auf Webhosting

Diese Anleitung beschreibt die Installation auf normalem Shared Hosting (Apache, PHP, MySQL, FTP). Es braucht keine Shell, keinen Build-Schritt und keinen eigenen Server.

Für die lokale Entwicklung siehe [development.md](development.md).

---

## 1. Voraussetzungen

| | Minimum | Hinweis |
|---|---|---|
| PHP | 8.3 | Bei vielen Hostern muss die Version im Kundenmenü umgestellt werden |
| PHP-Extensions | `pdo_mysql`, `imap`, `openssl`, `mbstring`, `curl`, `json` | Der Wizard prüft alle |
| Datenbank | MySQL 8.0 oder MariaDB 10.6 | Datenbank und Benutzer im Hosting-Panel anlegen |
| Webserver | Apache mit `.htaccess` (mod_rewrite) | Nginx geht auch, siehe unten |
| HTTPS | empfohlen | Nötig für App-Installation (PWA) und Push |
| Speicher | ca. 100 MB | davon ~80 MB für `vendor/` |

> **ext-imap und PHP 8.4+:** Ab PHP 8.4 gehört die IMAP-Extension nicht mehr zum PHP-Kern. Viele Hoster bieten sie weiterhin an. Prüfen Sie das vor einem PHP-Update; der Wizard und Admin > System Health zeigen es an.

---

## 2. Dateien bekommen

**Empfohlen: Release-Paket.** Unter [Releases](https://github.com/hndrk-fegko/CI-Inbox/releases/latest) `ci-inbox-production.zip` herunterladen und lokal entpacken. Das Paket enthält keine Entwickler-Dateien und kein `vendor/`.

Die PHP-Bibliotheken (`vendor/`) kommen auf einem von drei Wegen dazu:

1. **Automatisch durch den Wizard.** Fehlt `vendor/`, bietet Schritt 1 „Automatisch beheben“ an und führt `composer install` auf dem Server aus (mitgeliefertes `composer.phar`). Klappt, wenn der Hoster `exec()` erlaubt.
2. **vendor.zip.** Aus demselben Release `vendor.zip` (Linux) bzw. `vendor-windows.zip` laden und so entpacken, dass `vendor/autoload.php` direkt im Projektordner liegt. Am schnellsten: Zip hochladen und im Dateimanager des Hosters entpacken, statt 4.000 Einzeldateien per FTP.
3. **Lokal.** `composer install --no-dev` auf dem eigenen Rechner ausführen und `vendor/` mit hochladen.

`vendor.zip` selbst bauen: `php scripts/create-vendor-zip.php` (Windows: `scripts/create-vendor-zip.ps1`).

---

## 3. Hochladen und Webroot

Alle Dateien per FTP/SFTP in den Webspace laden, zum Beispiel nach `/public_html/` oder in einen Unterordner einer (Sub-)Domain.

**Variante A, ideal:** Im Hosting-Panel die DocumentRoot der Domain auf `…/src/public/` stellen (geht bei Plesk, cPanel, DirectAdmin).

**Variante B, funktioniert überall:** Die DocumentRoot bleibt auf dem Projektordner. Die mitgelieferte `.htaccess` sperrt vor der Installation alles außer `src/public/`; der Wizard ersetzt sie am Ende durch eine Version, die intern auf `src/public/` umleitet. In der Adresszeile steht dann kein `/src/public/`.

Geschützt sind danach unter anderem `.env`, `vendor/`, `data/`, `logs/`, `database/` und `src/` (außer `src/public/`). **Test nach der Installation:** `https://ihre-domain.de/.env` muss **403** liefern.

**Nginx:** `root` auf `src/public` setzen und alles, was keine Datei ist, an `index.php` geben (`try_files $uri $uri/ /index.php?$query_string;`).

---

## 4. Setup-Wizard

`https://ihre-domain.de/` aufrufen. Ohne `.env` landen Sie automatisch im Wizard (`/setup/`).

| Schritt | Inhalt |
|---|---|
| 1. Hosting | PHP-Version, Extensions, Speicher, Schreibrechte, `vendor/`; bietet „Automatisch beheben“ an |
| 2. Anforderungen | Detailprüfung aller Extensions |
| 3. Datenbank | Host, Name, Benutzer, Passwort. Die Datenbank wird angelegt, falls sie fehlt und der Benutzer das darf |
| 4. Administrator | Name, E-Mail, Passwort (min. 8 Zeichen), optional persönliches IMAP-Konto |
| 5. E-Mail | Gemeinsames IMAP-Postfach (Pflicht) und SMTP für den Versand, jeweils mit Verbindungstest |
| 6. Zusammenfassung | Prüfen und „Jetzt installieren“ |
| 7. Fertig | Link zum Login |

Beim Installieren legt der Wizard die Tabellen an (alle Migrationen), erstellt den Admin, speichert das IMAP-Konto verschlüsselt, schreibt die `.htaccess` und zuletzt die `.env` mit neuem Verschlüsselungsschlüssel.

**Danach ist der Wizard gesperrt**, solange `.env` existiert. Zum erneuten Einrichten `.env` (und ggf. `data/setup.lock`) per FTP löschen.

> **Die `.env` sichern.** Sie enthält den `ENCRYPTION_KEY`. Ohne ihn sind gespeicherte IMAP/SMTP-Passwörter nicht mehr lesbar. Ändern Sie ihn nie nachträglich.

---

## 5. E-Mail-Abruf (Webcron)

Viele Hoster bieten keine Cronjobs an, deshalb ruft ein externer Dienst regelmäßig eine URL auf.

1. Als Admin **Admin > Cron** öffnen und dort ein Token erzeugen. Die fertige URL wird angezeigt:
   `https://ihre-domain.de/webcron/poll?token=…`
2. Bei einem Cron-Dienst (z. B. [cron-job.org](https://cron-job.org), kostenlos) einen Job mit dieser URL anlegen, Intervall 5 Minuten.
3. In Admin > Cron sieht man danach Läufe und Fehler.

Hat der Hoster Cronjobs: `*/5 * * * * curl -s "https://ihre-domain.de/webcron/poll?token=…"`

Optional in `.env`: `WEBCRON_ALLOWED_IPS` (nur diese IPs dürfen pollen), `WEBCRON_API_KEY` (Token per Datei statt Admin-Oberfläche).

---

## 6. Handy-App (PWA) und Push

CI-Inbox lässt sich als App installieren; es gibt keinen App-Store und keinen Build-Schritt. Voraussetzung ist **HTTPS** (bei fast allen Hostern als kostenloses Let's-Encrypt-Zertifikat). Ohne HTTPS läuft alles, nur ohne Installation und Push.

- **Android (Chrome/Edge):** Menü ⋮ > „App installieren“
- **iPhone/iPad (ab iOS 16.4):** Safari > Teilen > „Zum Home-Bildschirm“. Push gibt es auf iOS nur in der installierten App.
- **Desktop (Chrome/Edge):** Installieren-Symbol in der Adressleiste

**Push aktivieren:** Benutzermenü oben rechts > „Benachrichtigungen aktivieren“ (pro Gerät). Benachrichtigt wird bei neuer Mail in einem zugewiesenen Thread (die Zuständigen), bei neuer Mail in einem freien Thread (das ganze Team) und bei einer Zuweisung (die neue Person). Die Nachricht enthält nur Absender und Betreff. Die VAPID-Schlüssel erzeugt CI-Inbox selbst; es ist nichts zu konfigurieren.

---

## 7. Updates

1. **Backup:** Admin > Backup > „Backup erstellen“ (oder Datenbank-Export im Hosting-Panel) und die `.env` sichern.
2. **Neue Version hochladen:** Alle Dateien überschreiben, **außer** `.env`, `data/` und `logs/`.
3. **Datenbank aktualisieren:** Admin > Database > „Run database update“. Die Karte zeigt, ob Updates ausstehen. Mit Shell-Zugang geht auch `php database/migrate.php`.
4. Bei neuen Bibliotheken auch `vendor/` erneuern (siehe Abschnitt 2).

---

## 8. Hosting-Hinweise

**IONOS Webhosting:** PHP-Version manuell auf 8.3+ stellen (Standard ist oft älter, Umstellung dauert ein paar Minuten). Datenbank-Host ist nicht `localhost`, sondern z. B. `db123456789.hosting-data.io`. Die DocumentRoot lässt sich in den kleinen Tarifen nicht ändern, Variante B funktioniert. FTP ist langsam, `vendor.zip` im Dateimanager entpacken spart viel Zeit.

**Plesk (z. B. webhoster.ag, Strato):** Datenbank-Host meist `localhost`, DocumentRoot lässt sich auf `src/public` stellen.

---

## 9. Fehlersuche

| Problem | Ursache und Lösung |
|---|---|
| 500 Internal Server Error | Meist PHP-Version oder `.htaccess`. Log ansehen: `logs/app-JJJJ-MM-TT.log`. Zum Debuggen kurz `APP_DEBUG=true` in `.env`, danach wieder `false`. |
| „Class not found“ | `vendor/` fehlt oder ist unvollständig hochgeladen |
| Datenbank „Access denied“ | Zugangsdaten in `.env` prüfen (`DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`). Werte mit Leerzeichen, `#` oder `$` in doppelte Anführungszeichen setzen, `"` und `$` mit `\` maskieren |
| IMAP-Extension fehlt | Im Hosting-Panel unter PHP-Einstellungen aktivieren oder den Support fragen |
| Keine Schreibrechte | `data/` und `logs/` brauchen Schreibrechte für PHP (meist 755, sonst 775) |
| Keine neuen Mails | Admin > Cron: läuft der Webcron? Admin > System Health: IMAP-Verbindung? |

`php scripts/verify-installation.php` prüft die Installation, falls eine Shell vorhanden ist.

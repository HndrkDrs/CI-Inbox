# Installation auf Webhosting

Diese Anleitung beschreibt die Installation auf normalem Shared Hosting (Apache, PHP, MySQL, FTP). Es braucht keine Shell, keinen Build-Schritt und keinen eigenen Server.

Für die lokale Entwicklung siehe [development.md](development.md).

---

## 1. Voraussetzungen

| | Minimum | Hinweis |
|---|---|---|
| PHP | 8.3 | Bei vielen Hostern muss die Version im Kundenmenü umgestellt werden |
| PHP-Extensions | `pdo_mysql`, `openssl`, `mbstring`, `curl`, `json` | Der Wizard prüft alle. `ext-imap` wird **nicht** gebraucht |
| Datenbank | MySQL 8.0 oder MariaDB 10.6 | Datenbank und Benutzer im Hosting-Panel anlegen |
| Webserver | Apache mit `.htaccess` (mod_rewrite) | Nginx geht auch, siehe unten |
| HTTPS | empfohlen | Nötig für App-Installation (PWA) und Push |
| Speicher | ca. 100 MB | davon ~80 MB für `vendor/` |

> **IMAP ohne Extension:** Der Abruf spricht IMAP direkt über eine TLS-Verbindung (Bibliothek ImapEngine). Die Extension `ext-imap`, die seit PHP 8.4 nicht mehr zum PHP-Kern gehört, ist nicht nötig. Der Hoster muss nur ausgehende Verbindungen zum Mailserver (Port 993 oder 143) erlauben.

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
| 7. Fertig | Webcron-Adresse für den E-Mail-Abruf und Link zum Login |

Beim Installieren legt der Wizard die Tabellen an (alle Migrationen), erstellt den Admin, speichert das IMAP-Konto verschlüsselt, schreibt die `.htaccess` und zuletzt die `.env` mit neuem Verschlüsselungsschlüssel.

**Danach ist der Wizard gesperrt**, solange `.env` existiert. Zum erneuten Einrichten `.env` (und ggf. `data/setup.lock`) per FTP löschen.

> **Die `.env` sichern.** Sie enthält den `ENCRYPTION_KEY`. Ohne ihn sind gespeicherte IMAP/SMTP-Passwörter nicht mehr lesbar. Ändern Sie ihn nie nachträglich.

---

## 5. E-Mail-Abruf (Webcron)

Viele Hoster bieten keine Cronjobs an, deshalb ruft ein externer Dienst regelmäßig eine URL auf.

1. Die URL zeigt schon die letzte Seite des Wizards an, später steht sie unter **Admin > Cron** (dort lässt sich das Token auch erneuern):
   `https://ihre-domain.de/webcron/poll?token=…`
2. Bei einem Cron-Dienst (z. B. [cron-job.org](https://cron-job.org), kostenlos) einen Job mit dieser URL anlegen, Intervall 5 Minuten.
3. In Admin > Cron sieht man danach Läufe und Fehler.

Hat der Hoster Cronjobs: `*/5 * * * * curl -s "https://ihre-domain.de/webcron/poll?token=…"`

Optional in `.env`: `WEBCRON_ALLOWED_IPS` (nur diese IPs oder CIDR-Bereiche dürfen pollen), `WEBCRON_API_KEY` (Token per Datei statt Admin-Oberfläche).

**Was beim Abruf passiert:** Importiert werden alle aktiven **Team-Postfächer** aus Admin > Team-Postfächer (das erste legt der Wizard in Schritt 5 an). Persönliche IMAP-Konten der Benutzer werden nie in die gemeinsame Inbox geholt. Pro Lauf kommen höchstens 50 Mails (`IMAP_SYNC_BATCH`), älteste zuerst; ein großes Postfach ist nach einigen Läufen vollständig. Die Mails bleiben auf dem Server ungelesen und bekommen nur das IMAP-Schlagwort `CI-Synced`. Antworten landen über `In-Reply-To`/`References` im richtigen Thread, sonst über den Betreff (ohne „Re:/AW:“). Anhänge werden unter `data/uploads/attachments` gespeichert (bis `ATTACHMENT_MAX_MB`, Standard 25 MB) und sind im Thread herunterladbar.

**Zertifikate:** Das Server-Zertifikat wird geprüft. Nur für Server mit selbstsigniertem Zertifikat beim Postfach „Zertifikat prüfen“ abschalten (oder global `IMAP_VALIDATE_CERT=false` in `.env`).

### Mehrere Team-Postfächer

Unter **Admin > Team-Postfächer** lassen sich beliebig viele Postfächer anlegen (z. B. `info@` und `kasse@`). Jede Konversation gehört zu dem Postfach, in dem die Mail ankam; Antworten gehen von dessen Adresse raus.

- **Wer sieht was:** Unter „Sichtbar für“ Nutzer auswählen. Ohne Auswahl sieht jeder das Postfach. Admins sehen immer alle. Wer ein Postfach nicht sieht, bekommt dessen Konversationen weder in der Liste noch per Link, Suche oder Push.
- **Versand:** Ohne eigenen SMTP-Server beim Postfach wird der Server aus Admin > SMTP benutzt, mit der Adresse des Postfachs als Absender. Erlaubt der Server das nicht, beim Postfach einen eigenen SMTP-Zugang eintragen.
- **Gesendet-Ordner:** Antworten aus CI-Inbox werden zusätzlich im Ordner „Gesendet“ des Postfachs abgelegt (per IMAP), damit sie auch in Thunderbird, Outlook oder im Webmail auftauchen. Der Ordner wird automatisch erkannt; abschaltbar pro Postfach. Bei Microsoft 365 und Google übernimmt das der Anbieter selbst.
- **Löschen** geht nur, solange ein Postfach keine Konversationen hat; sonst deaktivieren.

### Microsoft 365 / Google (OAuth2)

Microsoft 365 und Google Workspace lassen IMAP/SMTP nicht mehr mit Passwort zu. CI-Inbox meldet sich dort mit OAuth2 an. Dafür wird einmal pro Installation eine App beim Anbieter registriert:

**Microsoft 365** ([Entra Admin Center](https://entra.microsoft.com) > Anwendungen > App-Registrierungen > Neue Registrierung)
1. Name beliebig, Kontotyp „Nur Konten in diesem Organisationsverzeichnis“ (oder mehrere, dann Tenant `common`).
2. Umleitungs-URI: Plattform **Web**, Adresse aus Admin > Team-Postfächer > „Microsoft 365 und Google einrichten“ (endet auf `/api/admin/mailboxes/oauth/callback`).
3. API-Berechtigungen > Berechtigung hinzufügen > „Von meiner Organisation verwendete APIs“ > **Office 365 Exchange Online** > Delegiert: `IMAP.AccessAsUser.All` und `SMTP.Send`; dazu Microsoft Graph `offline_access`. Danach „Administratorzustimmung erteilen“.
4. Zertifikate & Geheimnisse > Neuer geheimer Clientschlüssel. Den **Wert** (nicht die ID) zusammen mit der Anwendungs-ID und der Verzeichnis-ID (Tenant) in CI-Inbox eintragen. Das Geheimnis läuft ab (max. 24 Monate) und muss dann erneuert werden.
5. Im Exchange Admin Center beim Postfach unter „E-Mail-Apps“ **Authentifiziertes SMTP** einschalten.

**Google** ([Google Cloud Console](https://console.cloud.google.com) > APIs & Dienste)
1. OAuth-Zustimmungsbildschirm: Typ „Intern“ (Workspace) anlegen, Bereich `https://mail.google.com/` hinzufügen.
2. Anmeldedaten > OAuth-Client-ID > Webanwendung, autorisierte Weiterleitungs-URI wie oben.
3. Client-ID und Clientschlüssel in CI-Inbox eintragen. IMAP muss im Gmail-Konto aktiviert sein (bei Workspace Standard).

**Postfach verbinden:** Postfach anlegen, Anmeldung „Microsoft 365“ bzw. „Google“ wählen, speichern, auf **Verbinden** klicken und mit dem Postfach anmelden. Bei einem **freigegebenen Postfach** (Shared Mailbox) von Microsoft meldet man sich mit einem Benutzer an, der Vollzugriff und „Senden als“ für das Postfach hat. Wird die Anmeldung ungültig (Passwort geändert, Zugriff entzogen), zeigt die Postfachliste das an; dann einfach „Neu verbinden“.

---

### Erinnerungen, Archiv und Löschfristen

Unter **Admin > Aufbewahrung** (der Webcron prüft einmal pro Stunde, 0 = aus):

- **Erinnerung:** wartet eine Anfrage länger als X Tage (Standard 3) auf unsere Antwort, gibt es einen Push an die Zugewiesenen bzw. an alle, die das Postfach sehen. In der Inbox steht „wartet seit … Tagen“, die Seitenleiste hat den Filter „Wartet auf Antwort“.
- **Auto-Archiv:** erledigte Konversationen wandern nach X Tagen (Standard 14) ins Archiv. Schreibt der Kontakt erneut, ist die Konversation wieder offen.
- **Löschfrist (DSGVO):** archivierte Konversationen werden X Monate nach der letzten Nachricht mit Mails, Notizen und Anhängen gelöscht (Standard: aus). Die Mails auf dem Mailserver bleiben davon unberührt; dort beim Anbieter eine eigene Aufbewahrungsregel setzen.

### Absender blockieren

In einer Konversation unter **Mehr > Absender blockieren** (Adresse oder ganze Domain). Weitere Mails davon übernimmt der Abruf nicht mehr; sie bleiben auf dem Mailserver. Die Liste und das Aufheben stehen unter **Admin > Blockiert**.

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

**Reverse Proxy / Cloudflare:** Steht ein Proxy vor der Seite, sieht PHP nur dessen IP. Dann dessen Adressen in `.env` eintragen, z. B. `TRUSTED_PROXIES=10.0.0.0/8`; erst dann wird `X-Forwarded-For` für Login-Sperre, Rate-Limit und Logs ausgewertet. Ohne Eintrag wird der Header ignoriert (sonst könnte jeder Angreifer sich eine neue IP ausdenken).

**Weitere optionale `.env`-Werte:** `RATE_LIMIT_REQUESTS` (API-Anfragen pro Minute und Benutzer, Standard 100), `IMAP_SYNC_BATCH`, `IMAP_TIMEOUT`, `ATTACHMENT_MAX_MB`. Alle sind in `.env.example` beschrieben.

---

## 9. Fehlersuche

| Problem | Ursache und Lösung |
|---|---|
| 500 Internal Server Error | Meist PHP-Version oder `.htaccess`. Log ansehen: `logs/app-JJJJ-MM-TT.log`. Zum Debuggen kurz `APP_DEBUG=true` in `.env`, danach wieder `false`. |
| „Class not found“ | `vendor/` fehlt oder ist unvollständig hochgeladen |
| Datenbank „Access denied“ | Zugangsdaten in `.env` prüfen (`DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`). Werte mit Leerzeichen, `#` oder `$` in doppelte Anführungszeichen setzen, `"` und `$` mit `\` maskieren |
| IMAP-Verbindung scheitert | Admin > IMAP > „Test Connection“. Bei „certificate“-Fehlern stimmt meist der Hostname nicht mit dem Zertifikat überein (der Wizard schlägt den richtigen vor). Blockiert der Hoster ausgehende Verbindungen, hilft nur der Support |
| „Zu viele Anmeldeversuche“ | Nach 5 Fehlversuchen pro Konto bzw. 20 pro IP in 15 Minuten wird die Anmeldung kurz gesperrt. Die Kontosperre gilt nur für Browser, die sich bei diesem Konto noch nie angemeldet haben; ein bekannter Browser (Geräte-Cookie) hat ein eigenes Limit von 10 Versuchen. Warten oder als Admin `data/cache/throttle/` leeren |
| Keine Schreibrechte | `data/` und `logs/` brauchen Schreibrechte für PHP (meist 755, sonst 775) |
| Keine neuen Mails | Admin > Cron: läuft der Webcron? Admin > IMAP zeigt den letzten Abruf und den letzten Fehler |

`php scripts/verify-installation.php` prüft die Installation, falls eine Shell vorhanden ist.

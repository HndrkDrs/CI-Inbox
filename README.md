# CI-Inbox

**Ein gemeinsames E-Mail-Postfach für kleine Teams (3–7 Personen), z. B. Vereine, Gemeinden und kleine Organisationen.**

CI-Inbox legt sich über ein bestehendes IMAP-Postfach (etwa `info@verein.de`) und macht daraus eine Aufgabenliste: Wer kümmert sich um welche Mail, was ist erledigt, was muss das Team wissen. Ohne Ticketsystem, ohne eigenen Server: es läuft auf normalem Webhosting mit PHP und MySQL und wird per FTP installiert.

[![Tests](https://github.com/hndrk-fegko/CI-Inbox/actions/workflows/tests.yml/badge.svg)](https://github.com/hndrk-fegko/CI-Inbox/actions/workflows/tests.yml)
[![PHP](https://img.shields.io/badge/PHP-8.3%2B-blue)](https://php.net)
[![License](https://img.shields.io/badge/License-MIT-green)](LICENSE)

---

## Funktionen

**Im Team arbeiten**
- Mails werden automatisch zu Konversationen (Threads) gruppiert
- Zuweisen an eine oder mehrere Personen, Status offen / in Arbeit / erledigt
- Interne Notizen im Thread, die der Absender nie sieht
- Labels, Volltextsuche (auch in Mailtexten und internen Notizen), Filter und Massenaktionen
- Absender blockieren (Adresse oder ganze Domain), Admin sieht und verwaltet die Liste
- Kollisionswarnung: „Anna schreibt gerade eine Antwort“, Hinweis wenn inzwischen jemand geantwortet hat
- Antworten und Weiterleiten aus der Inbox, mit Anhängen und persönlichen und globalen Signaturen; Kopie landet im Gesendet-Ordner des Postfachs
- Erinnerung bei Anfragen, die seit X Tagen unbeantwortet sind; Auto-Archiv und DSGVO-Löschfristen
- Textbausteine fürs ganze Team oder nur für sich, mit Platzhaltern wie {vorname}
- Mehrere Team-Postfächer (z. B. info@ und kasse@), der Admin legt fest, wer welches sieht
- Microsoft 365 und Google Workspace über OAuth2, andere Anbieter per IMAP/SMTP-Passwort

**Unterwegs**
- Als App installierbar (PWA) auf Android, iPhone und Desktop
- Push-Benachrichtigung bei neuer Mail und Zuweisung (nur Absender und Betreff)

**Verwaltung**
- Setup-Wizard im Browser, Datenbank-Updates per Klick in der Admin-Oberfläche
- Benutzerverwaltung mit Rollen (Admin, Benutzer), Passwort-Reset, Zwei-Faktor-Anmeldung, optional OAuth-Login
- E-Mail-Abruf per Webcron (kein Cronjob beim Hoster nötig)
- Backups, Systemzustand, Logs, Webhooks für externe Systeme
- Deutsch und Englisch, helles und dunkles Design

**Sicherheit**
- IMAP/SMTP-Passwörter AES-256-verschlüsselt in der Datenbank
- HTML-Mails werden bereinigt (HTML Purifier), externe Bilder standardmäßig blockiert; eingebettete Bilder (Logos, Screenshots) werden direkt angezeigt
- CSRF-Schutz, Rate-Limit, sichere Session-Cookies, Security-Header
- Setup-Wizard sperrt sich nach der Installation

---

## Installation

**Auf einem Webspace** (empfohlen für den Betrieb): Release-Paket herunterladen, per FTP hochladen, Domain aufrufen, Wizard folgen. Schritt für Schritt in **[docs/installation.md](docs/installation.md)**, inklusive Webcron, App-Installation und Updates.

Voraussetzungen: PHP 8.3+ mit `imap`, `pdo_mysql`, `openssl`, `mbstring`, `curl`; MySQL 8 oder MariaDB 10.6; Apache mit `.htaccess`; HTTPS für App und Push.

**Lokal zum Entwickeln:**

```bash
composer install
cp .env.example .env            # DB-Zugang und ENCRYPTION_KEY eintragen
php database/migrate.php
php database/seed-test-data.php # Login: demo@ci-inbox.local / demo123
php -S localhost:8080 -t src/public scripts/dev-router.php
```

Mehr in **[docs/development.md](docs/development.md)**.

---

## Technik

| | |
|---|---|
| Backend | PHP 8.3, Slim 4, Eloquent (ohne Laravel), PHP-DI, Monolog |
| Mail | ImapEngine (reines PHP, kein ext-imap) zum Abrufen, PHPMailer zum Senden |
| Frontend | Vanilla JavaScript und CSS, kein Build-Schritt, keine CDNs |
| Datenbank | MySQL 8 / MariaDB 10.6, utf8mb4 |
| Qualität | PHPUnit, PHPStan, GitHub Actions auf PHP 8.3–8.5 |

```
src/
├── app/          Controller, Services, Repositories, Models, Middleware
├── core/         Application, Container, MigrationRunner
├── modules/      config, encryption, imap, label, logger, smtp, theme, webcron
├── bootstrap/    Datenbank und gemeinsamer Start für PHP-Seiten
├── config/       DI-Container, Sprachen, App-Konfiguration
├── routes/       api.php, web.php, webcron.php
├── views/        Partials und Admin-Tabs
└── public/       Webroot: index.php (API), Seiten, setup/, assets/
database/         Migrationen, migrate.php, Demo-Daten
docs/             Installation, Entwicklung, Architektur
tests/unit/       PHPUnit
```

---

## Dokumentation

| | |
|---|---|
| [docs/installation.md](docs/installation.md) | Installation auf Webhosting, Webcron, PWA, Updates, Fehlersuche |
| [docs/development.md](docs/development.md) | Lokale Entwicklung, Tests, wo was hingehört |
| [docs/admin/admin-settings-guide.md](docs/admin/admin-settings-guide.md) | Die Admin-Oberfläche |
| [docs/dev/architecture.md](docs/dev/architecture.md) | Architektur, Request-Flow, Sicherheit, Datenmodell |
| [docs/dev/ARCHITECTURE-MAP.md](docs/dev/ARCHITECTURE-MAP.md) | Karte aller Programmteile und offene Baustellen |
| [docs/dev/api.md](docs/dev/api.md) | REST-API |
| [docs/dev/vision.md](docs/dev/vision.md) | Ziele und Arbeitsabläufe |
| [CONTRIBUTING.md](CONTRIBUTING.md) | Mitmachen |

---

## Lizenz und Kontakt

MIT-Lizenz, siehe [LICENSE](LICENSE). Verwendete Bibliotheken und ihre Lizenzen: [docs/LICENSE-COMPLIANCE.md](docs/LICENSE-COMPLIANCE.md).

Copyright (c) 2025 Hendrik Dreis. Fragen und Fehler bitte als [Issue](https://github.com/hndrk-fegko/CI-Inbox/issues); Sicherheitsprobleme vertraulich an [hendrik.dreis@feg-koblenz.de](mailto:hendrik.dreis@feg-koblenz.de).

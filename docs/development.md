# Entwicklung

Lokale Einrichtung, Tests und die wichtigsten Konventionen. Grundprinzipien des Projekts stehen in [`basics.txt`](../basics.txt), die Architektur in [`dev/architecture.md`](dev/architecture.md).

---

## Lokal einrichten

Voraussetzungen: PHP 8.3+ mit `pdo_mysql`, `mbstring`, `openssl`, `curl`, Composer 2, MySQL 8 oder MariaDB 10.6. (`ext-imap` ist nicht nötig.)

```bash
git clone https://github.com/hndrk-fegko/CI-Inbox.git
cd CI-Inbox
composer install

cp .env.example .env
# In .env: DB_* eintragen und einen Schlüssel erzeugen:
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"   # -> ENCRYPTION_KEY

mysql -u root -p -e "CREATE DATABASE ci_inbox CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
php database/migrate.php            # Tabellen anlegen (--status zeigt den Stand)
php database/seed-test-data.php     # Demo-Daten, Login demo@ci-inbox.local / demo123

php -S localhost:8080 -t src/public scripts/dev-router.php
```

`scripts/dev-router.php` bildet die `.htaccess` für den eingebauten PHP-Server nach. Service Worker und Push funktionieren auf `http://localhost`, sonst nur über HTTPS.

Alternativ mit XAMPP/Apache: DocumentRoot auf `src/public/` setzen.

Den Setup-Wizard testen: `.env` umbenennen und `http://localhost:8080/setup/` öffnen.

---

## Tests und Prüfungen

```bash
composer test         # PHPUnit (SQLite in-memory, keine Datenbank nötig)
composer analyse      # PHPStan Level 2 (phpstan.neon)
```

CI (`.github/workflows/tests.yml`) führt bei jedem Pull Request aus: PHPUnit auf PHP 8.3, 8.4 und 8.5, PHPStan, `php -l` für alle PHP-Dateien, `node --check` für alle JS-Dateien und einen PSR-4-Check.

Was die Tests abdecken:

| Test | Prüft |
|---|---|
| `RoutesTest` | Jede Route zeigt auf eine existierende Controller-Methode, keine Duplikate, alle `/api/admin`-Gruppen haben `AdminMiddleware` |
| `ContainerDefinitionsTest` | Jeder Controller lässt sich aus dem DI-Container bauen |
| `SetupEnvFileTest` | Die `.env` des Wizards nutzt die richtigen Keys und übersteht Sonderzeichen |
| `Core/MigrationRunnerTest` | Migrationen laufen einmal, werden protokolliert |
| `Modules/*` | Verschlüsselung, HTML-Sanitizer (XSS), Logger |
| `Modules/ImapMessageParsingTest` | Mail-Parsing an echten RFC-822-Mails: Zeichensätze, RFC 2047/2231, Threading-Header, Anhänge |
| `Services/ImapSyncServiceTest` | Import gegen ein Fake-Postfach: Threading, Duplikate, kaputte Mails, Batches, Anhänge, nur Team-Postfach |
| `Services/LoginThrottleTest`, `Core/ClientIpTest` | Login-Sperre (Sliding Window), X-Forwarded-For nur hinter `TRUSTED_PROXIES` |
| `Services/*` | Passwort-Reset, Push, Thread-Status, Admin > IMAP, Cron-Token, ... |

Neue Tests gehören nach `tests/unit/`, Namespace `CiInbox\Tests\Unit\...`. Datenbank-Tests nutzen SQLite in-memory über Eloquent (siehe `Services/ThreadStatusServiceTest.php`).

**IMAP lokal testen:** Am einfachsten mit Dovecot (`apt install dovecot-imapd`), einem Benutzer mit `{PLAIN}`-Passwort in einer passwd-Datei und Maildir unter `/tmp/mail/%u`. Testmails mit `doveadm save -u team@example.org -m INBOX < mail.eml` einspielen. In Admin > IMAP das Konto eintragen (Host `localhost`, Port 993; für ein selbstsigniertes Zertifikat „Validate SSL Certificate“ aus) und den Abruf mit `curl "http://localhost:8080/webcron/poll?token=…"` auslösen. `doveadm flags remove -u team@example.org CI-Synced mailbox INBOX ALL` setzt die Import-Markierung zurück.

Für Änderungen an der API lohnt sich zusätzlich ein Smoke-Test gegen den lokalen Server: als Admin einloggen und `GET /api` aufrufen, das listet alle Routen.

---

## Wo kommt was hin?

| Aufgabe | Ort |
|---|---|
| Neuer API-Endpunkt | Methode im Controller (`src/app/Controllers`, erbt von `Controller`), Route in `src/routes/api.php` in der passenden Gruppe (`$user` oder `$admin`) |
| Geschäftslogik | Service in `src/app/Services`, Abhängigkeiten per Konstruktor |
| Datenbankzugriff | Repository mit Interface in `src/app/Repositories` |
| Neue Tabelle/Spalte | Migration `database/migrations/NNN_beschreibung.php`, idempotent, als `return new class { public function up(): void {...} };` |
| Neue PHP-Seite | `require __DIR__ . '/../bootstrap/page.php';` dann `ci_require_user()` bzw. `ci_require_user(admin: true)` |
| Admin-Tab | Datei in `src/views/admin/modules/` (siehe README dort) |
| Übersetzungen | `src/config/lang/de.json` und `en.json`, im Code `__('key')` |
| Frontend | Vanilla JS in `src/public/assets/js`, CSS nach ITCSS in `src/public/assets/css` (alles über `main.css`) |

**DI-Container:** Neue Klassen brauchen meist keinen Eintrag, PHP-DI baut sie per Autowiring. Einträge in `src/config/container.php` nur für Interface-Bindungen, skalare Konstruktor-Werte oder optionale Parameter (`?Foo $foo = null` lässt PHP-DI sonst leer).

**Controller-Antworten:**

```php
final class ExampleController extends Controller
{
    public function __construct(private ExampleService $service) {}

    public function show(Request $request, Response $response, array $args): Response
    {
        $item = $this->service->find((int) $args['id']);
        return $item
            ? $this->success($response, $item)
            : $this->error($response, 'Not found', 404);
    }
}
```

---

## Konventionen

- `declare(strict_types=1);` in jeder PHP-Datei, PSR-12, Typen für Parameter und Rückgaben
- Controller dünn halten, Logik in Services, Datenbank nur über Repositories (`basics.txt`)
- Wichtige Vorgänge loggen (`$this->logger->info('...', [kontext])`), keine Passwörter oder Mailinhalte ins Log
- Keine neuen CDNs oder Build-Schritte: alles muss per FTP auf Shared Hosting laufen
- Commits im Stil `fix(scope): ...`, `feat(scope): ...`, `docs: ...`

## Häufige Probleme

| Problem | Lösung |
|---|---|
| `Class not found` | `composer dump-autoload`; Groß-/Kleinschreibung von Pfaden prüfen (Linux ist case-sensitive) |
| 429 bei Tests mit curl | Rate-Limit (100 Anfragen/Minute); kurz warten |
| DB-Verbindung scheitert | `.env` prüfen, `service mariadb start` |
| Logs | `logs/app-JJJJ-MM-TT.log` (JSON pro Zeile) |

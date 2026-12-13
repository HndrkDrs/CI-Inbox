# CI-Inbox: Instructions for AI coding agents

CI-Inbox is a shared IMAP inbox for small teams (3–7 people): threads, assignment, internal notes, labels, replies via SMTP, PWA with push. It must keep running on **plain shared hosting**: FTP upload, browser setup wizard, webcron instead of cron, no shell, no build step, no CDNs.

Read first: `basics.txt` (project principles), `docs/development.md` (setup, tests, where things go), `docs/dev/architecture.md` (request flow, DI, security).

## Stack

PHP 8.3+, Slim 4, Eloquent standalone (illuminate/database), PHP-DI 7 (autowiring), Monolog, PHPMailer, directorytree/imapengine (pure PHP IMAP, no ext-imap), minishlink/web-push. Frontend: vanilla JS and ITCSS CSS loaded through `main.css`. MySQL 8 / MariaDB 10.6.

## Layout

```
src/app/Controllers   extend Controller (json(), success(), error(), userId(), body())
src/app/Services      business logic, constructor injection
src/app/Repositories  data access, each with an Interface
src/core              Application, Container, Env, MigrationRunner
src/modules/*         config, encryption, imap, label, logger, smtp, theme, webcron
src/bootstrap         database.php, page.php (session/auth/CSRF for PHP pages)
src/config            container.php (DI), lang/*.json, version.php (asset_version())
src/routes            api.php ([Controller::class, 'method'] routes), web.php, webcron.php
src/public            index.php (Slim), inbox.php, settings.php, admin-settings.php, login.php, setup/
database/migrations   NNN_name.php, run by MigrationRunner (CLI, wizard, Admin > Database)
tests/unit            PHPUnit, SQLite in-memory
```

## Rules

- `declare(strict_types=1);`, PSR-12, typed parameters and returns.
- Controllers stay thin; logic in Services; database access through Repository interfaces.
- Log important operations with context via `CiInbox\Modules\Logger\LoggerInterface` (PSR-3 levels only; no passwords or mail bodies in logs).
- New API route: add a controller method and register it in `src/routes/api.php` inside the `$user(...)` or `$admin(...)` group so rate limit, auth, admin check and CSRF apply.
- New PHP page: `require __DIR__ . '/../bootstrap/page.php';` then `ci_require_user()` or `ci_require_user(admin: true)`; output the CSRF token as `<meta name="csrf-token">` (csrf-protection.js adds it to every fetch).
- DI: classes are autowired. Only add a container entry for interface bindings, scalar constructor values, or optional `?Foo $x = null` parameters (PHP-DI leaves those null otherwise).
- Migrations: idempotent (`hasTable`/`hasColumn`), as `return new class { public function up(): void { ... } };`.
- Config: read env values with `CiInbox\Core\Env::get('KEY')`; keys are listed in `.env.example`. The setup wizard writes `.env` via `generateEnvFile()`; keep both in sync.
- Assets: include CSS/JS with `<?= asset_version() ?>` for cache busting.
- Strings shown to users go through `__('key')` with entries in both `src/config/lang/de.json` and `en.json`.
- Escape all output (`htmlspecialchars` in PHP, `escapeHtml()` from utils.js in JS).

## Before you finish

```bash
composer test       # PHPUnit
composer analyse    # PHPStan level 2
```

Add or extend a test in `tests/unit/` for new behaviour or a fixed bug. Update `docs/` when installation, configuration or the API changes.

## Do not

- Add a build step, Node dependency, CDN, or anything that needs a shell on the server.
- Store secrets in plain text (use `EncryptionInterface`) or commit `.env`.
- Bypass the middleware groups in `api.php` or the helpers in `bootstrap/page.php`.

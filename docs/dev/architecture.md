# Architektur-Dokumentation: CI-Inbox

**Letzte Aktualisierung:** 13. Dezember 2026  
**Version:** 2.1 (Revision: Autowiring, Seiten-Bootstrap, MigrationRunner)  
**Basis:** Architektur-Audit & Refactoring (Juli 2025), `vision.md`, `basics.txt`  
**Referenz:** Siehe `ARCHITECTURE-MAP.md` für den vollständigen Audit-Bericht

---

## Inhaltsverzeichnis

1. [System-Übersicht](#1-system-übersicht)
2. [Architektur-Prinzipien](#2-architektur-prinzipien)
3. [Schichtenarchitektur](#3-schichtenarchitektur)
4. [Request-Flow](#4-request-flow)
5. [Dependency Injection](#5-dependency-injection)
6. [Modul-System](#6-modul-system)
7. [Application Layer](#7-application-layer)
8. [Frontend-Architektur](#8-frontend-architektur)
9. [Sicherheits-Architektur](#9-sicherheits-architektur)
10. [Datenmodell](#10-datenmodell)
11. [Deployment-Architektur](#11-deployment-architektur)
12. [Bekannte Architektur-Schulden](#12-bekannte-architektur-schulden)
13. [Konventionen & Patterns](#13-konventionen--patterns)

---

## 1. System-Übersicht

### 1.1 Was ist CI-Inbox?

CI-Inbox ist eine **schlanke Kollaborations-Ebene über bestehenden IMAP-Postfächern**, die kleinen Teams (3–7 Personen) ermöglicht, gemeinsame E-Mail-Posteingänge transparent und thread-basiert zu verwalten — ohne die E-Mail-Infrastruktur zu ersetzen.

### 1.2 Technologie-Stack

| Schicht | Technologie | Anmerkungen |
|---------|-------------|-------------|
| **Backend** | PHP 8.3+ | `declare(strict_types=1)`, Constructor Property Promotion |
| **Framework** | Slim 4 | PSR-7 HTTP, PSR-15 Middleware, PSR-11 Container |
| **ORM** | Eloquent Standalone | Active Record, ohne Laravel-Framework |
| **DI Container** | PHP-DI 7 | Autowiring, nur Interface-Bindings und Sonderfälle explizit |
| **Datenbank** | MySQL 8.0 / MariaDB 10.6+ | 27 Migrations (MigrationRunner), utf8mb4 |
| **IMAP** | directorytree/imapengine | Reines PHP (kein ext-imap), Wrapper `ImapClient` hinter `ImapClientInterface` |
| **SMTP** | PHPMailer | Via SmtpClientInterface |
| **Logging** | Monolog | PSR-3 kompatibel, JSON-formatiert |
| **Frontend** | Vanilla ES6+ JavaScript | IIFE-Module, kein Framework |
| **CSS** | Custom ITCSS | Unified via `main.css`, Dark/Light Theme |
| **PWA/Push** | Service Worker, minishlink/web-push | VAPID-Schlüssel werden automatisch erzeugt |

### 1.3 Projektstruktur

```
CI-Inbox/
├── src/
│   ├── core/                  # Application, Container, Env, MigrationRunner, HookManager, ModuleLoader
│   ├── modules/               # 8 Standalone-Module (config, encryption, imap, ...)
│   ├── app/
│   │   ├── Controllers/       # 23 Controller, alle erben von Controller (json(), success(), error())
│   │   ├── Services/          # 27 Services (Business Logic)
│   │   ├── Repositories/      # 7 Interface/Implementation-Paare
│   │   ├── Models/            # 15 Eloquent Models
│   │   ├── Middleware/        # 5 PSR-15 Middleware
│   │   ├── Observers/         # 2 Model Observers
│   │   ├── DTOs/              # Data Transfer Objects
│   │   └── Interfaces/        # Modul-übergreifende Interfaces
│   ├── bootstrap/             # database.php (Eloquent), page.php (Session/Auth für PHP-Seiten)
│   ├── config/                # container.php (~220 Zeilen, Rest per Autowiring), Sprachdateien
│   ├── routes/                # api.php, web.php, webcron.php
│   ├── views/                 # Partials + Admin-Module (PHP Templates)
│   └── public/                # index.php (Slim) + PHP-Seiten (inbox, settings, admin, login, ...) + setup/
│       └── assets/
│           ├── css/           # ITCSS-Architektur (main.css + Partials)
│           └── js/            # Vanilla JS (root + modules/)
├── database/
│   ├── migrations/            # 27 sequenzielle Migrations (001_–026_)
│   ├── migrate.php            # CLI: php database/migrate.php [--status]
│   └── seed-test-data.php     # Demo-Daten für die Entwicklung
├── scripts/                   # Release-Pakete, verify-installation, maintenance/
├── docs/                      # Projekt-Dokumentation
├── tests/unit/                # PHPUnit (SQLite in-memory, keine DB nötig)
├── data/                      # Runtime: backups/, cache/, sessions/, uploads/
├── logs/                      # Strukturierte JSON-Logs (Rotation 30 Tage)
└── vendor/                    # Composer Dependencies
```

---

## 2. Architektur-Prinzipien

### 2.1 SOLID-Prinzipien

- **Single Responsibility** — Jede Klasse hat eine klare Aufgabe
- **Open/Closed** — Erweiterbar via Plugin-System (HookManager)
- **Liskov Substitution** — Alle Dependencies nutzen Interfaces
- **Interface Segregation** — Fokussierte Interfaces (Repository, Client, Manager)
- **Dependency Inversion** — Services hängen von Abstraktionen ab, nicht von Implementierungen

### 2.2 Layer-Abstraktion

**Kernprinzip (aus `basics.txt`):** Business Logic NIEMALS direkt an Implementation koppeln.

```php
// ✅ RICHTIG: Service hängt von Interface ab
class ThreadApiService {
    public function __construct(
        private ThreadRepositoryInterface $threadRepo,  // Interface!
        private EmailRepositoryInterface $emailRepo,    // Interface!
        private LoggerInterface $logger                 // PSR-3 Interface!
    ) {}
}

// ❌ FALSCH: Direkte Kopplung
class ThreadService {
    public function assignThread($id, $userId) {
        $pdo->exec("UPDATE threads SET assigned_to = $userId WHERE id = $id");
    }
}
```

### 2.3 Dependency Injection

Alle Dependencies werden via Constructor Injection zugeführt. PHP-DI 7 resolved Interfaces automatisch über die Bindings in `src/config/container.php`.

```php
// container.php definiert Binding
ThreadRepositoryInterface::class => DI\get(ThreadRepository::class),

// Service bekommt automatisch die richtige Implementierung
class ThreadApiService {
    public function __construct(
        private ThreadRepositoryInterface $threadRepo // → ThreadRepository
    ) {}
}
```

---

## 3. Schichtenarchitektur

### 3.1 Layer-Übersicht

```
┌──────────────────────────────────────────────────────────────┐
│                    PRESENTATION LAYER                        │
│  Standalone-PHP-Seiten (10) │ Views/Partials │ JS │ CSS     │
├──────────────────────────────────────────────────────────────┤
│                    MIDDLEWARE LAYER                           │
│  SecurityHeaders → RateLimit → Auth → [Admin] → CSRF        │
├──────────────────────────────────────────────────────────────┤
│                    CONTROLLER LAYER                           │
│  19 Controller — Request-Validierung, Response-Formatierung  │
├──────────────────────────────────────────────────────────────┤
│                    SERVICE LAYER                              │
│  22 Services — Business Logic, Orchestrierung                │
├──────────────────────────────────────────────────────────────┤
│                    REPOSITORY / DATA ACCESS LAYER            │
│  7 Interfaces + 7 Implementierungen (Eloquent)               │
├──────────────────────────────────────────────────────────────┤
│                    MODEL LAYER                                │
│  14 Eloquent Models + 2 Observers                            │
├──────────────────────────────────────────────────────────────┤
│                    INFRASTRUCTURE LAYER                       │
│  8 Module (Logger, Config, Encryption, IMAP, SMTP, ...)      │
└──────────────────────────────────────────────────────────────┘
```

### 3.2 Layer-Regeln

| Regel | Beschreibung |
|-------|--------------|
| ✅ | Controller rufen nur Services auf |
| ✅ | Services nutzen nur Repository-Interfaces |
| ✅ | Repositories implementieren definierte Interfaces |
| ✅ | Alle Dependencies werden via DI injiziert |
| ✅ | Logging in jeder Service/Repository-Operation |
| ❌ | Controller greifen NICHT direkt auf Models/DB zu |
| ❌ | Services instanzieren KEINE konkreten Klassen intern |

---

## 4. Request-Flow

### 4.1 API-Request-Flow (Slim 4 Pipeline)

```
Browser ──► POST /api/threads/123/assign
                │
                ▼
        ┌─────────────────────┐
        │  src/public/index.php│
        │  Application->run()  │
        └────────┬────────────┘
                 │
        ┌────────▼────────────┐
        │ SecurityHeadersMiddleware │  ← Global (X-Frame-Options, CSP, etc.)
        └────────┬────────────┘
                 │
        ┌────────▼────────────┐
        │ RateLimitMiddleware  │  ← 100 req/min pro IP (file-basiert)
        └────────┬────────────┘
                 │
        ┌────────▼────────────┐
        │  AuthMiddleware      │  ← Session prüfen, 8h Timeout
        └────────┬────────────┘
                 │
        ┌────────▼────────────┐
        │  CsrfMiddleware      │  ← X-CSRF-Token Header validieren
        └────────┬────────────┘
                 │
        ┌────────▼────────────┐
        │  ThreadController    │  ← Route Handler (thin)
        │    ↓                 │
        │  ThreadApiService    │  ← Business Logic
        │    ↓                 │
        │  ThreadRepository    │  ← via ThreadRepositoryInterface
        │    ↓                 │
        │  Thread (Eloquent)   │  ← Active Record
        └────────┬────────────┘
                 │
                 ▼
        JSON Response: {"success": true, "data": {...}}
```

**Middleware-Reihenfolge (LIFO):** Code in `api.php` fügt Middleware bottom-up hinzu:
```php
$group->add($csrfMiddleware)      // 4. Ausgeführt als letztes (innermost)
      ->add($authMiddleware)      // 3. Session prüfen
      ->add($rateLimitMiddleware); // 2. Rate-Limit prüfen
// 1. SecurityHeadersMiddleware (global in Application.php)
```

Für Admin-Routen wird zusätzlich `AdminMiddleware` zwischen Auth und CSRF eingefügt.

### 4.2 Standalone-Seiten-Flow (Ohne Slim)

```
Browser ──► GET /inbox.php
                │
                ▼
        ┌──────────────────────────────┐
        │  src/public/inbox.php         │
        │  require bootstrap/page.php   │
        │  1. ci_session_start()        │
        │  2. ci_csrf_token()           │
        │  3. ci_require_user()         │
        │     (Login, 8h-Timeout,       │
        │      aktiv?, Rolle, Sprache)  │
        │  4. HTML rendern              │
        │  5. JS lädt (mit CSRF    │
        │     Meta-Tag)            │
        └─────────────────────────┘
                 │
                 ▼  JS-Interaktionen
        ┌─────────────────────────┐
        │  csrf-protection.js      │  ← Intercepted fetch() automatisch
        │  → fügt X-CSRF-Token    │    an POST/PUT/DELETE/PATCH Requests
        └─────────────────────────┘
                 │
                 ▼
        API-Requests via fetch() ──► Slim API Pipeline (siehe 4.1)
```

**Hinweis:** Die PHP-Seiten (`login.php`, `inbox.php`, `settings.php`, `admin-settings.php`, ...) laufen weiterhin außerhalb des Slim-Routers. Seit der Revision (Dez. 2026) teilen sie sich aber `src/bootstrap/page.php` statt jeweils eigener Session-/Auth-Logik: `ci_require_user(admin: true)` für Admin-Seiten, `ci_redirect_if_logged_in()` für Login-Seiten, `ci_end_session()` beim Logout.

### 4.3 Webcron-Flow (E-Mail-Polling)

```
Externer Cron-Dienst
        │
        ▼ GET /webcron/poll?token=SECRET
        │
  Token-Validierung (Admin > Cron bzw. WEBCRON_API_KEY, hash_equals)
        │
  WebcronManager->pollAllAccounts()
        │
  ┌─────▼──────────────┐
  │ Für jedes ImapAccount│
  │  1. ImapClient->connect()
  │  2. ImapClient->fetchEmails()
  │  3. EmailParser->parse()
  │  4. ThreadManager->findOrCreateThread()
  │  5. EloquentEmailRepository->save()
  │  6. CronExecution->log()
  └────────────────────┘
        │
        ▼  JSON: {"success": true, "processed": 5}
```

---

## 5. Dependency Injection

### 5.1 Container-Konfiguration

Definiert in `src/config/container.php` (~220 Zeilen). PHP-DI baut Controller und Services per **Autowiring** aus den Typ-Hints der Konstruktoren. Einen Eintrag braucht eine Klasse nur, wenn

- ein Interface auf eine Implementierung zeigen muss (§5.2),
- der Konstruktor Werte bekommt, die keine Services sind (Pfade, Zahlen, Config-Arrays),
- der Aufbau Logik braucht (SMTP-Settings aus der DB, Health-Module, VAPID-Subject), oder
- ein **optionaler** Parameter (`?Foo $foo = null`) gefüllt werden soll: PHP-DI lässt solche Parameter sonst leer.

`tests/unit/ContainerDefinitionsTest.php` baut jeden Controller einmal; eine fehlende Bindung fällt dort auf.

### 5.2 Interface-Bindings

Alle 17 Interface→Implementation-Bindings:

| Interface | Implementierung | Modul |
|-----------|----------------|-------|
| `ConfigInterface` | `ConfigService` | config |
| `LoggerInterface` | `LoggerService` | logger |
| `EncryptionInterface` | `EncryptionService` | encryption |
| `ImapClientInterface` | `ImapClient` | imap |
| `EmailParserInterface` | `EmailParser` | imap |
| `ThreadManagerInterface` | `ThreadManager` | imap |
| `LabelManagerInterface` | `LabelManager` | label |
| `SmtpClientInterface` | `PHPMailerSmtpClient` | smtp |
| `WebcronManagerInterface` | `WebcronManager` | webcron |
| `ThemeServiceInterface` | `ThemeService` | theme |
| `ThreadRepositoryInterface` | `ThreadRepository` | app |
| `EmailRepositoryInterface` | `EloquentEmailRepository` | app |
| `NoteRepositoryInterface` | `EloquentNoteRepository` | app |
| `LabelRepositoryInterface` | `LabelRepository` | app |
| `ImapAccountRepositoryInterface` | `ImapAccountRepository` | app |
| `SystemSettingRepositoryInterface` | `SystemSettingRepository` | app |
| `SignatureRepositoryInterface` | `SignatureRepository` | app |

### 5.3 Service-Registrierungen

Neue Services und Controller brauchen normalerweise **keinen** Eintrag. Beispiele für die Sonderfälle:

```php
// Interface -> Implementierung
Repositories\ThreadRepositoryInterface::class => get(Repositories\ThreadRepository::class),

// Optionaler Parameter, den PHP-DI sonst leer ließe
Services\ThreadApiService::class => autowire()
    ->constructorParameter('webhookService', get(Services\WebhookService::class)),

// Skalare Konstruktor-Werte
RateLimitMiddleware::class => autowire()
    ->constructorParameter('maxRequests', 100)
    ->constructorParameter('windowSeconds', 60),
```

Routen in `src/routes/api.php` zeigen direkt auf Controller-Methoden (`[ThreadController::class, 'show']`); Slim holt den Controller aus dem Container.

---

## 6. Modul-System

### 6.1 Übersicht

8 Module in `src/modules/`, jeweils mit eigener Namespace-Isolation:

| Modul | Namespace | Interface | Zweck |
|-------|-----------|-----------|-------|
| **config** | `CiInbox\Modules\Config\` | `ConfigInterface` | .env-Loading, Type-Safe Getters, Caching |
| **encryption** | `CiInbox\Modules\Encryption\` | `EncryptionInterface` | AES-256-CBC, Key aus .env |
| **imap** | `CiInbox\Modules\Imap\` | `ImapClientInterface`, `EmailParserInterface`, `ThreadManagerInterface` | IMAP-Verbindung, E-Mail-Parsing, Threading |
| **label** | `CiInbox\Modules\Label\` | `LabelManagerInterface` | Label-Verwaltung, Thread-Label-Operationen |
| **logger** | `CiInbox\Modules\Logger\` | `LoggerInterface` | PSR-3 Logging, JSON-Format, Rotation |
| **smtp** | `CiInbox\Modules\Smtp\` | `SmtpClientInterface` | E-Mail-Versand via PHPMailer |
| **theme** | `CiInbox\Modules\Theme\` | `ThemeServiceInterface` | Dark/Light Theme, User-Präferenz |
| **webcron** | `CiInbox\Modules\Webcron\` | `WebcronManagerInterface` | IMAP-Polling, Cron-Ausführung |

### 6.2 Modul-Struktur

```
src/modules/{modul}/
├── module.json          # Manifest (5 von 8 Modulen haben eins)
├── src/                 # PHP-Code
│   ├── {Modul}Service.php
│   ├── {Modul}Interface.php
│   └── Exceptions/      # Modul-spezifische Exceptions
├── config/              # Modul-Konfiguration
└── README.md
```

### 6.3 Modul-Loading

```
Application->boot()
  → ModuleLoader->loadAll()
    → Scannt src/modules/*/module.json
    → Prüft Dependencies (Reihenfolge)
    → Registriert Autoloading (Composer PSR-4)
  → HookManager->execute('onAppInit', $app)
    → Module registrieren Hooks & Services
```

### 6.4 Hook-System

Event-Driven Architecture via `HookManager`:

| Hook | Zeitpunkt | Use Case |
|------|-----------|----------|
| `onAppInit` | App-Initialisierung | Module registrieren Services |
| `onConfigLoad` | Config geladen | Config-Validierung |
| `onError` | Bei Fehler | Error-Logging |
| `onBeforeShutdown` | Vor Beenden | Cleanup |

```php
// Hook registrieren
$hookManager->register('onError', function (\Throwable $e) {
    $this->logger->error('Unhandled exception', ['exception' => $e->getMessage()]);
});

// Hook triggern
$hookManager->execute('onError', $exception);
```

---

## 7. Application Layer

### 7.1 Controllers (19)

Controller sind **dünn** — sie validieren Requests und delegieren sofort an Services:

```php
// Standard-Pattern
$app->post('/api/threads/{id}/assign', function ($request, $response, $args) use ($container) {
    $service = $container->get(ThreadApiService::class);
    
    try {
        $result = $service->assignThread((int)$args['id'], $data['user_id']);
        return jsonResponse($response, ['success' => true, 'data' => $result]);
    } catch (Exception $e) {
        return jsonResponse($response, ['error' => $e->getMessage()], 500);
    }
});
```

**Controller-Katalog:**

| Controller | Service | API-Gruppe |
|-----------|---------|------------|
| `ThreadController` | `ThreadApiService`, `ThreadBulkService` | `/api/threads` |
| `EmailController` | `EmailSendService` | `/api/emails` |
| `LabelController` | `LabelService` | `/api/labels` |
| `UserController` | `UserService` | `/api/users` (Admin) |
| `UserProfileController` | `UserProfileService` | `/api/user/profile` |
| `PersonalImapAccountController` | `PersonalImapAccountService` | `/api/user/imap-accounts` |
| `SignatureController` | `SignatureService` | `/api/user/signatures` |
| `TwoFactorController` | `TwoFactorAuthService` | `/api/user/2fa` |
| `ImapController` | `ImapSyncService` | `/api/imap` |
| `WebhookController` | `WebhookService` | `/api/webhooks` |
| `SystemHealthController` | `SystemHealthService` | `/api/system` |
| `SystemSettingsController` | `SystemSettingsService` | `/api/admin/settings` |
| `CronMonitorController` | `CronMonitorService` | `/api/admin/cron` |
| `DatabaseAdminController` | `DatabaseAdminService` | `/api/admin/database` |
| `LoggerAdminController` | `LoggerAdminService` | `/api/admin/logger` |
| `OAuthAdminController` | `OAuthAdminService` | `/api/admin/oauth` |
| `HealthAdminController` | `HealthAdminService` | `/api/admin/health` |
| `OAuthController` | `OAuthService` | `/oauth/*` (Public) |
| `AuthController` | — | Utility (Login/Logout UI in Standalone-Seiten) |

### 7.2 Services (23)

Services beinhalten die **gesamte Business Logic** und orchestrieren Repository-Aufrufe:

```php
class ThreadApiService {
    public function __construct(
        private ThreadRepositoryInterface $threadRepo,
        private EmailRepositoryInterface $emailRepo,
        private NoteRepositoryInterface $noteRepo,
        private LoggerService $logger,
        private WebhookService $webhookService
    ) {}
    
    public function assignThread(int $threadId, int $userId): Thread {
        $thread = $this->threadRepo->find($threadId);
        // ... Business Logic ...
        $this->logger->info('Thread assigned', ['thread_id' => $threadId, 'user' => $userId]);
        return $thread;
    }
}
```

### 7.3 Repositories (7 Paare)

Jedes Repository besteht aus einem **Interface** und einer **Eloquent-Implementierung**:

| Interface | Implementierung | Methoden |
|-----------|----------------|----------|
| `ThreadRepositoryInterface` | `ThreadRepository` | CRUD, Filtering, Sorting, Status |
| `EmailRepositoryInterface` | `EloquentEmailRepository` | CRUD, Thread-Zuordnung, Duplikat-Check |
| `NoteRepositoryInterface` | `EloquentNoteRepository` | CRUD, Thread-Notes |
| `LabelRepositoryInterface` | `LabelRepository` | CRUD, Thread-Label-Zuordnung (16 Methoden) |
| `ImapAccountRepositoryInterface` | `ImapAccountRepository` | CRUD, Account-Status (14 Methoden) |
| `SystemSettingRepositoryInterface` | `SystemSettingRepository` | get/set/delete, Verschlüsselung (6 Methoden) |
| `SignatureRepositoryInterface` | `SignatureRepository` | CRUD, Default-Signatur (10 Methoden) |

### 7.4 Models (14)

Eloquent Active Record Models mit Relationships:

| Model | Tabelle | Wichtige Relationships |
|-------|---------|----------------------|
| `User` | `users` | hasMany(ImapAccount, Signature), belongsToMany(Thread) |
| `Thread` | `threads` | hasMany(Email, InternalNote), belongsToMany(User, Label) |
| `Email` | `emails` | belongsTo(Thread) |
| `InternalNote` | `internal_notes` | belongsTo(Thread, User) |
| `Label` | `labels` | belongsToMany(Thread) |
| `ImapAccount` | `imap_accounts` | belongsTo(User) |
| `Signature` | `signatures` | belongsTo(User) |
| `ThreadAssignment` | `thread_assignments` | Pivot (Thread↔User) |
| `Webhook` | `webhooks` | hasMany(WebhookDelivery) |
| `WebhookDelivery` | `webhook_deliveries` | belongsTo(Webhook) |
| `SystemSetting` | `system_settings` | — |
| `CronExecution` | `cron_executions` | — |
| `OAuthProvider` | `oauth_providers` | — |
| `BaseModel` | — | Basis-Klasse mit Timestamps |

### 7.5 Middleware (5)

Middleware-Stack für API-Routen (LIFO-Ausführung):

| # | Middleware | Scope | Verantwortung |
|---|-----------|-------|---------------|
| 1 | `SecurityHeadersMiddleware` | Global | X-Frame-Options, CSP, X-Content-Type-Options, Referrer-Policy |
| 2 | `RateLimitMiddleware` | Alle API-Gruppen (24) | 100 Requests/60s pro IP, File-basierter Storage, 429 Response |
| 3 | `AuthMiddleware` | Alle authentifizierten Routes | Session-Validierung, 8h Timeout, User-Attribute auf Request |
| 4 | `AdminMiddleware` | Admin-Routen | `user_role === 'admin'` prüfen, 403 Response |
| 5 | `CsrfMiddleware` | Alle API-Gruppen (24) | X-CSRF-Token Header validieren, POST/PUT/DELETE/PATCH, Webhook-Exemptions |

### 7.6 Observers (2)

| Observer | Model | Zweck |
|----------|-------|-------|
| `EmailObserver` | `Email` | Automatische Thread-Metadaten-Updates bei E-Mail-Operationen |
| `ThreadAssignmentObserver` | `ThreadAssignment` | Thread-Status-Updates bei Zuweisungsänderungen |

---

## 8. Frontend-Architektur

### 8.1 CSS-Architektur (ITCSS)

Einheitliche CSS-Verwaltung via **ITCSS** (Inverted Triangle CSS):

```
src/public/assets/css/
├── main.css                        # Single Entry Point (33 @imports)
├── 1-settings/_variables.css       # CSS Custom Properties
├── 3-generic/_reset.css            # Browser-Reset
├── 4-elements/                     # Basis-Elemente
│   ├── _typography.css
│   └── _forms.css
├── 5-objects/_layout.css           # Strukturelle Patterns
├── 6-components/                   # UI-Komponenten (26 Dateien)
│   ├── _header.css, _sidebar.css, _button.css, _badge.css, ...
│   ├── _thread-list.css, _thread-detail.css, _inbox-view.css
│   ├── _label-picker.css, _label-filter.css, _status-picker.css
│   ├── _email-composer.css, _modal.css, _toast.css, _fab.css
│   ├── _admin.css, _settings.css, _auth.css
│   ├── _system-health.css, _user-management.css
│   └── _skeleton.css, _keyboard-shortcuts.css, _onboarding.css
├── 7-utilities/
│   ├── _utilities.css
│   └── _accessibility.css
└── (modules/theme/assets/)
    └── theme-dark.css              # Dark Mode (via main.css importiert)
```

**Alle Seiten** nutzen einheitlich `main.css` als einzigen Stylesheet-Import:
```php
<link rel="stylesheet" href="/assets/css/main.css<?= asset_version() ?>">
```

### 8.2 JavaScript-Architektur

**Pattern:** IIFE-Module mit `window.*` Globals (kein ES Module System).

```
src/public/assets/js/
├── utils.js                    # Shared Utilities (escapeHtml)
├── csrf-protection.js          # Globaler fetch()-Interceptor für CSRF
├── inbox-app.js                # Inbox-Applikationslogik (IIFE, extrahiert aus inbox.php)
├── modules/
│   ├── api-client.js           # Zentraler Fetch-Wrapper (ApiClient)
│   ├── ui-components.js        # Dialoge, Toasts, Picker (UiComponents)
│   ├── thread-renderer.js      # Thread-Detail HTML-Generierung
│   ├── inbox-manager.js        # Event-Handler, Inbox-Steuerung
│   ├── error-handler.js        # Error-Handling & Reporting
│   ├── keyboard-shortcuts.js   # Tastatur-Navigation
│   ├── skeleton-loader.js      # Skeleton-Loading-States
│   ├── accessibility.js        # A11Y-Verbesserungen
│   └── user-onboarding.js      # Onboarding-Flow
├── email-composer.js           # Quill.js E-Mail-Editor
├── theme-switcher.js           # Dark/Light-Mode Toggle
├── user-settings.js            # Benutzereinstellungen
├── admin-settings.js           # Admin-Dashboard
└── user-management.js          # Benutzerverwaltung (Admin)
```

### 8.3 JS-Lade-Reihenfolge

In jeder PHP-Seite:
```html
<head>
    <meta name="csrf-token" content="<?= $_SESSION['csrf_token'] ?? '' ?>">
    <link rel="stylesheet" href="/assets/css/main.css<?= asset_version() ?>">
</head>
<body>
    <!-- ... HTML ... -->
    <script src="/assets/js/csrf-protection.js<?= asset_version() ?>"></script>
    <script src="/assets/js/utils.js<?= asset_version() ?>"></script>
    <script src="/assets/js/modules/api-client.js<?= asset_version() ?>"></script>
    <!-- ... weitere JS ... -->
</body>
```

**Wichtig:**
1. `csrf-protection.js` muss **vor allen anderen** Scripts geladen werden — es wrappt `window.fetch()` und fügt automatisch `X-CSRF-Token` Header an mutating Requests hinzu.
2. `utils.js` stellt `window.escapeHtml()` bereit — die kanonische, null-sichere Implementation, die von allen Modulen genutzt wird.
3. `api-client.js` setzt zusätzlich explizit CSRF-Header (Defense-in-Depth).

### 8.4 JS-Modul-Abhängigkeiten

```
csrf-protection.js ← Muss als erstes laden (wraps fetch)
utils.js           ← Stellt escapeHtml() bereit

inbox-manager.js
    ├── ApiClient (api-client.js)
    ├── UiComponents (ui-components.js)
    └── ThreadRenderer (thread-renderer.js)

ui-components.js
    └── ApiClient (api-client.js)

thread-renderer.js
    └── escapeHtml (utils.js via window.escapeHtml)

inbox-app.js
    ├── ApiClient (api-client.js)
    ├── UiComponents (ui-components.js)
    ├── ThreadRenderer (thread-renderer.js)
    └── escapeHtml (utils.js via window.escapeHtml)

api-client.js
    └── escapeHtml (utils.js via window.escapeHtml)
```

### 8.5 Cache-Busting

**Zentrale Konfiguration** in `src/config/version.php`:

```php
const ASSET_VERSION = '1.0.0';

function asset_version(): string {
    if (getenv('APP_ENV') === 'production') {
        return '?v=' . ASSET_VERSION;
    }
    return '?v=' . time();  // Dynamisch in Development
}
```

**Alle** CSS/JS-Includes nutzen `<?= asset_version() ?>`. Keine Ausnahmen.

---

## 9. Sicherheits-Architektur

### 9.1 Sicherheitsschichten-Übersicht

```
┌───────────────────────────────────────────────────────┐
│ 1. TRANSPORT: HTTPS (TLS) via Apache/Nginx            │
├───────────────────────────────────────────────────────┤
│ 2. HTTP-HEADERS: SecurityHeadersMiddleware (global)   │
│    X-Frame-Options: SAMEORIGIN                        │
│    X-Content-Type-Options: nosniff                    │
│    Content-Security-Policy: default-src 'self'        │
│    Referrer-Policy: strict-origin-when-cross-origin   │
│    Permissions-Policy: camera=(), microphone=()       │
├───────────────────────────────────────────────────────┤
│ 3. RATE LIMITING: RateLimitMiddleware                 │
│    100 Requests/60s pro IP (File-basiert)             │
│    Header: X-RateLimit-Limit, X-RateLimit-Remaining   │
├───────────────────────────────────────────────────────┤
│ 4. AUTHENTIFIZIERUNG: AuthMiddleware                  │
│    Session-basiert, 8h Timeout, Regeneration bei Login│
├───────────────────────────────────────────────────────┤
│ 5. AUTORISIERUNG: AdminMiddleware                     │
│    Role-based (user/admin), 403 bei Verletzung        │
├───────────────────────────────────────────────────────┤
│ 6. CSRF: CsrfMiddleware + csrf-protection.js          │
│    Session-Token, X-CSRF-Token Header                 │
│    Automatisch für POST/PUT/DELETE/PATCH               │
│    Webhook-Pfade ausgenommen                          │
├───────────────────────────────────────────────────────┤
│ 7. INPUT: Eloquent (Prepared Statements), HTMLPurifier│
├───────────────────────────────────────────────────────┤
│ 8. VERSCHLÜSSELUNG: AES-256-CBC für IMAP-Passwörter  │
│    Key in .env, Random IV pro Operation               │
├───────────────────────────────────────────────────────┤
│ 9. OUTPUT: escapeHtml() für alle User-Inhalte         │
│    Zentralisiert in utils.js                          │
└───────────────────────────────────────────────────────┘
```

### 9.2 CSRF-Schutz (Detail)

**Backend:**
- `CsrfMiddleware` validiert `X-CSRF-Token` Header bei POST/PUT/DELETE/PATCH
- Token wird aus `$_SESSION['csrf_token']` gelesen
- Webhook-Pfade (`/webhooks/*`, `/api/webhooks/poll-emails`) sind ausgenommen
- Bei Mismatch: 403 Response mit `csrf_token_mismatch` Error

**Frontend:**
- CSRF-Token wird in `<meta name="csrf-token">` Tag pro Seite gesetzt
- `csrf-protection.js` wrappt `window.fetch()` und fügt Token automatisch hinzu
- `api-client.js` setzt Token zusätzlich explizit (Defense-in-Depth)
- Inline-Fetch-Calls in `inbox.php` und `backup-management.php` haben ebenfalls explizite Header

### 9.3 Webcron-Authentifizierung

```
GET /webcron/poll?token=TOKEN
```
- Ein Token: in Admin > Cron erzeugt (`system_settings`, `cron.webhook_token`) oder `WEBCRON_API_KEY` in `.env`. Es gibt bewusst keinen Default.
- Token-Vergleich via `hash_equals()` (Timing-Attack-sicher)
- Optional: IP-Whitelist via `WEBCRON_ALLOWED_IPS`

### 9.4 Zwei-Faktor-Authentifizierung

- `TwoFactorAuthService` mit TOTP-Support
- Backup-Codes als Fallback
- Setup/Enable/Disable/Verify Endpoints
- Secrets via `EncryptionInterface` verschlüsselt gespeichert

---

## 10. Datenmodell

### 10.1 Entity-Relationship-Diagramm

```
┌─────────────────┐     1:N      ┌─────────────────┐
│     users        │◄────────────│  imap_accounts   │
│                  │             │  (encrypted pwd) │
│ id, email, name  │             └─────────────────┘
│ role, password   │
│ theme_mode       │     1:N      ┌─────────────────┐
│                  │◄────────────│   signatures      │
└─────┬───────────┘             └─────────────────┘
      │
      │ N:M (thread_assignments)
      │
┌─────▼───────────┐     1:N      ┌─────────────────┐
│    threads       │◄────────────│     emails        │
│                  │             │                   │
│ id, subject      │             │ message_id        │
│ status, sender   │             │ in_reply_to       │
│ assigned_to      │             │ body_text/html    │
│ last_activity_at │             └─────────────────┘
└─────┬───────────┘
      │
      │ 1:N                        N:M (thread_labels)
      │                                    │
┌─────▼───────────┐             ┌──────────▼────────┐
│ internal_notes   │             │     labels         │
│                  │             │                    │
│ note_text        │             │ name, color        │
│ user_id, position│             │ display_order      │
└─────────────────┘             └───────────────────┘

┌─────────────────┐             ┌─────────────────┐
│ system_settings  │             │ cron_executions  │
│ key/value (enc)  │             │ status, duration │
└─────────────────┘             └─────────────────┘

┌─────────────────┐     1:N      ┌─────────────────┐
│    webhooks      │◄────────────│webhook_deliveries│
│ url, secret      │             │ status, response │
└─────────────────┘             └─────────────────┘

┌─────────────────┐
│ oauth_providers  │
│ provider, config │
└─────────────────┘
```

### 10.2 Migrations

27 sequenzielle Migrations in `database/migrations/` (001_ bis 026_). `src/core/MigrationRunner.php` führt sie aus und merkt sich erledigte Dateien in der Tabelle `migrations` (Laravel-kompatibel). Derselbe Runner läuft im Setup-Wizard, per CLI und über **Admin > Database > Run database update** (für Hosting ohne Shell).

| Migration | Tabelle/Aktion |
|-----------|---------------|
| 001–007 | Basis-Tabellen: users, imap_accounts, threads, emails, labels, thread_assignments, thread_labels |
| 008 | internal_notes |
| 009 | webhooks |
| 010–016 | Erweiterungen: sender_fields, position, archived_status, user_settings, signatures, thread_status_enum, system_settings, theme_mode |
| 017–019 | cron_executions, webhook_deliveries, user_settings_extended |
| 020 | Signature-Erweiterungen |
| 021 | OAuth + Password Reset |
| 022 | Two-Factor Authentication |
| 023 | Labels Schema-Patch |
| 024 | push_subscriptions (PWA) |
| 025 | labels.display_order |
| 026 | Rolle `agent` → `user` |

**Ausführen:** `php database/migrate.php` oder Admin > Database  
**Prüfen:** `php database/migrate.php --status`

Neue Migrationen bitte idempotent schreiben (`hasTable`/`hasColumn` prüfen) und als `return new class { public function up(): void {...} };`.

### 10.3 Performance-Indizes

| Index | Tabelle | Zweck |
|-------|---------|-------|
| `idx_status` | threads | Inbox-Filter nach Status |
| `idx_assigned_to` | threads | Filter nach Zuweisung |
| `idx_last_activity` | threads | Sortierung |
| `unique_imap_uid` | emails | Duplikat-Erkennung |
| `idx_message_id` | emails | Threading-Logik |
| `idx_thread_id` | emails, internal_notes | Thread-Detail-Abfragen |

---

## 11. Deployment-Architektur

### 11.1 Shared-Hosting-Setup

Ideal zeigt die DocumentRoot auf `src/public/`. Wo das nicht geht (z. B. IONOS Basic), liegt das ganze Projekt im Webspace und die Root-`.htaccess` leitet intern auf `src/public/` um und sperrt alles andere (`vendor/`, `data/`, `logs/`, `.env`, ...). Der Setup-Wizard schreibt diese `.htaccess` am Ende der Installation. Details: [`docs/installation.md`](../installation.md).

### 11.2 Webcron-Setup

Externer Cron-Dienst (z. B. cron-job.org) ruft periodisch auf:
```
GET https://ci-inbox.example.com/webcron/poll?token=TOKEN
Intervall: 5 Minuten
```
Die fertige URL steht in Admin > Cron.

### 11.3 Umgebungsvariablen (.env)

Vollständige Liste mit Kommentaren: [`.env.example`](../../.env.example). Gelesen werden sie von `ConfigService` (phpdotenv-Syntax) und über `CiInbox\Core\Env::get()`.
```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://inbox.example.org

DB_HOST=localhost
DB_DATABASE=ci_inbox
DB_USERNAME=...
DB_PASSWORD=...

ENCRYPTION_KEY=<64 hex chars oder base64>
SMTP_HOST=...   # Admin > SMTP hat Vorrang
LOG_LEVEL=info  # Admin > Logger hat Vorrang
```

---

## 12. Bekannte Architektur-Schulden

Dokumentiert in `ARCHITECTURE-MAP.md` §22. Stand: Dezember 2026.

### 12.1 Offen — Mittel

| # | Problem | Beschreibung |
|---|---------|-------------|
| 1 | **PHP-Seiten außerhalb von Slim** | Teilen sich seit Dez. 2026 `bootstrap/page.php` (keine duplizierte Auth-Logik mehr), laufen aber nicht durch den Middleware-Stack. Langfristig: Slim-Routen + Templates. |
| 9 | **JS-Module als `window.*` Globals** | Kein ES-Module-System, Namespace-Kollisionsrisiko |

### 12.2 Offen — Niedrig

Keine. Ideen und Erweiterungen: `docs/dev/roadmap-2027.md`.

### 12.3 Behoben (Dezember 2026)

| Problem | Lösung |
|---------|--------|
| Setup-Wizard schrieb falsche `.env`-Keys (`DB_NAME` statt `DB_DATABASE`, ...) | Kanonische Keys, sicheres Quoting, Test `SetupEnvFileTest` |
| Wizard-Installation brach beim Admin-User ab (`avatar_color`) | Palette-Index statt Hex-Farbe |
| `.env`-Parser ohne Escapes | `Dotenv::parse()` |
| Migrationen in drei Stilen, kein Tracking | `MigrationRunner` mit `migrations`-Tabelle, CLI + Wizard + Admin |
| `container.php` 732 Zeilen Factories | Autowiring, ~220 Zeilen, Objektgraph vorher/nachher identisch geprüft |
| ext-imap (seit PHP 8.4 nicht im Kern) | `directorytree/imapengine`, reines PHP |
| Mail-Import funktionierte nie (Message-ID = UID, Absender `unknown@localhost`, Latin-1-Mails brachen den Lauf ab, Spalten fehlten, Webcron rief die API ohne Login) | Import neu: Threading über `In-Reply-To`/`References`, Batches, Fehler pro Mail isoliert, Tests `ImapSyncServiceTest` |
| Zwei IMAP-Konfigurationen, persönliche Konten landeten in der Team-Inbox | `imap_accounts.is_shared`, Admin > IMAP = Team-Konto |
| Anhänge nicht abrufbar | `AttachmentStorage` + Download-Endpunkt |
| Login-Sperre umgehbar, Rate-Limit vertraute `X-Forwarded-For` | `LoginThrottle` (Konto + IP), `ClientIp` mit `TRUSTED_PROXIES` |
| Logout per GET | POST + CSRF |
| `api.php` 1.829 Zeilen Closures | ~320 Zeilen `[Controller::class, 'method']`, Basis-Klasse `Controller` |
| Session-/Auth-Code in jeder Seite kopiert | `src/bootstrap/page.php` |
| Rollen-Enum `agent` vs. Code `user` | Migration 026 |
| Passwort-Reset-Mail, IMAP-Verbindungstest, Log-Level-Einstellung ohne Wirkung | Repariert, mit Tests |
| Webhooks-Tabellen fehlten (500 auf `/api/webhooks`) | Migration 009 neu, idempotent |
| Leere Test-Verzeichnisse (#18) | 58 PHPUnit-Tests (Routen, Container, Verschlüsselung, XSS, Services), PHPStan Level 2 in CI |
| Bootstrap-CDN auf user-management.php (#11) | Seite entfernt, Benutzerverwaltung lebt in Admin > Users |

### 12.4 Behoben (Juli 2025)

| Problem | Lösung |
|---------|--------|
| ~5.800 Zeilen toter Code | 14+ Dateien/Verzeichnisse gelöscht |
| Zombie-Middleware (nie angewendet) | CSRF + RateLimit auf alle 24 Route-Gruppen |
| 4 Repos ohne Interface | 4 Interfaces erstellt, implementiert, im DI registriert |
| AuthController mit header()/exit | Slim-Routes redirecten zu Standalone-Seiten |
| Duale CSS-Lade-Strategie | Alle Seiten nutzen einheitlich main.css |
| 6× dupliziertes escapeHtml() | Zentralisiert in utils.js |
| Fehlender Dark-Mode auf inbox.php | Via main.css import behoben |
| Cache-Busting-Problem | Problematische Datei gelöscht |
| sabre/dav (ungenutzt) | Aus composer.json entfernt |
| Redundante Admin-Settings-Seite | Alte Monolith-Version gelöscht |
| Verwaiste Auth-View | `views/auth/login.php` gelöscht |
| ~774 Zeilen Inline-CSS (#7) | Extrahiert in `_system-health.css`, `_user-management.css`; admin-settings nutzt bestehende `_admin.css` BEM-Klassen |
| ~500 Zeilen Inline-JS in inbox.php (#8) | ~960 Z. extrahiert nach `inbox-app.js` (IIFE), nur PHP-Datenbrücken inline |
| ImapController ohne Service-Schicht (#16) | `ImapSyncService` extrahiert (~370 Z.), Controller auf ~80 Z. reduziert |
| 23 Services/7 Controller mit konkreten Klassen-Typen | Alle auf Interfaces migriert (LoggerInterface, RepositoryInterfaces, ConfigInterface, etc.) |
| ~65× `$container->get(ConcreteClass)` in container.php | Auf `$container->get(Interface::class)` migriert — behebt latenten Logger-Bug |
| CronMonitorService Service-Locator Anti-Pattern | Eliminiert → Proper Constructor Injection |
| ThreadRepositoryInterface fehlende Methoden | `find()`, `create()`, `findBySubjectAndTimeWindow()` ergänzt |
| ThreadController Bugs | `$threadApiService` → `$threadService`, `$id` in catch-Blöcken |

---

## 13. Konventionen & Patterns

### 13.1 PHP-Konventionen

| Konvention | Standard |
|------------|---------|
| Code Style | PSR-12 |
| Strict Types | `declare(strict_types=1)` in allen Dateien |
| Type Hints | Strikt typisiert (Parameter + Return-Types) |
| Property Promotion | PHP 8.1 Constructor Property Promotion |
| DocBlocks | Pflicht für alle Klassen und öffentliche Methoden |
| Dependency Injection | Constructor Injection (keine Service-Location) |
| Interfaces | Alle Repository- und Modul-Zugriffe über Interfaces |

### 13.2 Naming-Konventionen

| Element | Pattern | Beispiel |
|---------|---------|---------|
| Controller | `{Entity}Controller` | `ThreadController` |
| Service | `{Entity}Service` | `ThreadApiService` |
| Repository | `{Entity}Repository` | `ThreadRepository` |
| Repository Interface | `{Entity}RepositoryInterface` | `ThreadRepositoryInterface` |
| Model | `{Entity}` (Singular) | `Thread` |
| Migration | `{NNN}_{action}_{table}.php` | `003_create_threads_table.php` |
| CSS-Partial | `_{component}.css` | `_thread-list.css` |
| JS-Modul | `{feature}.js` | `inbox-manager.js` |

### 13.3 Logging-Konventionen

**Pflicht:** Jede datenverändernde Operation wird geloggt.

```php
// Immer LoggerInterface injizieren
public function __construct(
    private LoggerInterface $logger
) {}

// Mit strukturiertem Kontext loggen
$this->logger->info('Thread assigned', [
    'thread_id' => $threadId,
    'user_id' => $userId,
    'previous_status' => $oldStatus
]);

// Für Erfolge: info() mit [SUCCESS] Prefix (PSR-3 hat kein success-Level)
$this->logger->info('[SUCCESS] Email sent', ['to' => $recipient]);

// Verfügbare Level: debug, info, warning, error
```

### 13.4 API-Response-Format

```php
// Erfolg
{
    "success": true,
    "data": { ... }
}

// Fehler
{
    "success": false,
    "error": "Beschreibung des Fehlers"
}
```

### 13.5 Frontend-Konventionen

| Konvention | Standard |
|------------|---------|
| Kein Framework | Vanilla ES6+ JavaScript |
| Async/Await | Bevorzugt über Promises |
| Error-Handling | try/catch in allen async Funktionen |
| API-Calls | Via `ApiClient.request()` oder `fetch()` mit CSRF-Interceptor |
| XSS-Schutz | `escapeHtml()` aus `utils.js` für alle User-Inhalte |
| Cache-Busting | `<?= asset_version() ?>` an allen Asset-URLs |
| Console-Logging | `console.log('[Feature] Aktion:', data)` Format |

### 13.6 Neue Datei erstellen (Checkliste)

- [ ] `declare(strict_types=1)` am Dateianfang
- [ ] Korrekter Namespace (`CiInbox\App\Services\`, etc.)
- [ ] DocBlock mit Zweck-Beschreibung
- [ ] Dependencies via Constructor Injection (Interfaces!)
- [ ] LoggerInterface als Dependency
- [ ] Registrierung in `src/config/container.php`
- [ ] Route in `src/routes/api.php` mit Middleware-Stack
- [ ] CSS/JS-Includes mit `<?= asset_version() ?>`

---

## Anhang: Referenzen

| Dokument | Pfad | Inhalt |
|----------|------|--------|
| Architecture Map | `docs/dev/ARCHITECTURE-MAP.md` | Vollständiger Audit-Bericht mit Status aller Probleme |
| Entwicklung | `docs/development.md` | Lokale Einrichtung, Tests, Konventionen |
| Installation | `docs/installation.md` | Shared Hosting, Webcron, Updates |
| Grundprinzipien | `basics.txt` | Architektur-Prinzipien und Layer-Abstraktion |
| Vision | `docs/dev/vision.md` | Produktvision und Workflows A/B/C |

---

*Dieses Dokument wurde am 15. Juli 2025 auf Basis einer umfassenden Architektur-Überarbeitung (9 Phasen) neu erstellt. Es ersetzt die vorherige Version (Erstellungszeitpunkt: M0, Dezember 2025) und spiegelt den aktuellen Stand nach M3+ wider.*

*Änderungshistorie:*
- *v2.0 (15.07.2025): Komplette Neufassung nach Architektur-Audit & Refactoring*
- *v2.1 (13.12.2026): Revision: Autowiring, Seiten-Bootstrap, MigrationRunner, Routen-Refactoring, Schulden-Liste aktualisiert*
- *v1.0 (06.12.2025): Initiale Architektur-Dokumentation (M0 Foundation)*

# CI-Inbox Architektur-Karte (Architecture Map)

> **Stand:** Dezember 2025, Abschnitte 18–22 und Zusammenfassung aktualisiert am 13.12.2026 (Revision) | **Zweck:** Grundlage für die nächste Überarbeitung  
> **Umfang:** Alle Programmteile, Funktionen und ihre Beziehungen zueinander

---

## Inhaltsverzeichnis

1. [System-Übersicht](#1-system-übersicht)
2. [Entry Points & Request Flow](#2-entry-points--request-flow)
3. [Core System](#3-core-system)
4. [PHP Backend — Controllers](#4-php-backend--controllers)
5. [PHP Backend — Services](#5-php-backend--services)
6. [PHP Backend — Repositories](#6-php-backend--repositories)
7. [PHP Backend — Models](#7-php-backend--models)
8. [PHP Backend — Middleware](#8-php-backend--middleware)
9. [Module System](#9-module-system)
10. [DI Container Bindings](#10-di-container-bindings)
11. [Route Map](#11-route-map)
12. [Frontend — JavaScript](#12-frontend--javascript)
13. [Frontend — CSS](#13-frontend--css)
14. [Frontend — Views & Pages](#14-frontend--views--pages)
15. [Setup Wizard](#15-setup-wizard)
16. [Database & Migrations](#16-database--migrations)
17. [i18n / Localization](#17-i18n--localization)
18. [Scripts & Tooling](#18-scripts--tooling)
19. [Tests](#19-tests)
20. [Documentation](#20-documentation)
21. [Dead Code & Orphans](#21-dead-code--orphans)
22. [Architektur-Probleme & Schulden](#22-architektur-probleme--schulden)
23. [Beziehungsdiagramm](#23-beziehungsdiagramm)

---

## 1. System-Übersicht

```
CI-Inbox: Collaborative IMAP Inbox Management
├── PHP 8.1+ / Slim 4 Framework / Eloquent ORM / PHP-DI 7
├── MySQL 8.0+ / MariaDB 10.6+
├── Vanilla JS Frontend (keine Frameworks)
├── ITCSS CSS-Architektur (42 Dateien)
├── 9 Module (config, logger, encryption, imap, smtp, label, webcron, theme, auth)
├── ~130 API-Routen
├── 438 i18n-Schlüssel (DE/EN)
└── ~280 Quelldateien
```

### Technologie-Stack

| Schicht | Technologie | Version |
|---------|-------------|---------|
| Runtime | PHP | 8.1+ |
| Framework | Slim | 4.x |
| ORM | Eloquent (standalone) | illuminate/database |
| DI Container | PHP-DI | 7.x |
| Datenbank | MySQL/MariaDB | 8.0+ / 10.6+ |
| SMTP | PHPMailer | 6.x |
| Template | PHP-Views (kein Engine) | — |
| Frontend | Vanilla ES6+ JS | — |
| CSS | ITCSS (7 Schichten) | — |
| Logging | Monolog (via LoggerService) | 3.x |
| Auth | Session-basiert | — |

---

## 2. Entry Points & Request Flow

### 2.1 Primärer Entry Point: `src/public/index.php`

```
Browser Request
  │
  ├─ .htaccess: RewriteRule → index.php
  │
  ▼
src/public/index.php
  │
  ├─ vendor/autoload.php (Composer PSR-4)
  ├─ Application::create()
  │   ├─ Container::create() → PHP-DI Container
  │   │   └─ src/config/container.php (55+ Bindings)
  │   ├─ ModuleLoader::loadModules()
  │   │   └─ src/modules/*/module.json → Hook-Registrierung
  │   ├─ Middleware-Stack:
  │   │   └─ SecurityHeadersMiddleware (global)
  │   └─ Route-Laden:
  │       ├─ src/routes/web.php
  │       ├─ src/routes/api.php
  │       └─ src/routes/webcron.php
  └─ $app->run()
```

### 2.2 Root Entry Point: `index.php` (Wurzelverzeichnis)

```
Direkt-Zugriff auf /
  │
  ▼
index.php (Root)
  │
  ├─ Prüft: Existiert vendor/?
  │   ├─ JA → Weiterleitung zu src/public/
  │   └─ NEIN → Weiterleitung zu src/public/setup/
  │
  └─ Fallback: Zeigt Installations-Anleitung
```

### 2.3 Standalone PHP-Seiten (BYPASSEN Slim!)

Diese Seiten werden **direkt** geladen, ohne durch den Slim-Router zu gehen:

| Seite | Auth-Prüfung | Zielgruppe |
|-------|-------------|------------|
| `src/public/inbox.php` | `$_SESSION['user_id']` | Alle User |
| `src/public/login.php` | Keine (Public) | Alle |
| `src/public/logout.php` | Keine (zerstört Session) | Alle |
| `src/public/forgot-password.php` | Keine (Public) | Alle |
| `src/public/reset-password.php` | Token + CSRF | Alle |
| `src/public/settings.php` | `$_SESSION['user_email']` | Alle User |
| `src/public/admin-settings.php` | `user_role === 'admin'` | Admin |
| `src/public/admin-settings-new.php` | `user_role === 'admin'` | Admin |
| `src/public/user-management.php` | `user_role === 'admin'` | Admin |
| `src/public/system-health.php` | `user_role === 'admin'` | Admin |
| `src/public/backup-management.php` | `user_role === 'admin'` | Admin |

**→ Problem:** 11 von 12 PHP-Seiten umgehen den Slim-Router komplett und implementieren eigene Session-Prüfungen.

---

## 3. Core System

### `src/core/` (4 Dateien)

| Datei | Zweck | Schlüssel-Methoden |
|-------|-------|--------------------|
| `Application.php` (199 Z.) | Slim 4 Bootstrap, Module laden, Middleware registrieren, Routen laden | `create()`, `loadModules()`, `registerMiddleware()`, `loadRoutes()` |
| `Container.php` | PHP-DI Container-Factory | `create()` → lädt `config/container.php` |
| `HookManager.php` | Event-System für Module | `register()`, `trigger()`, `getHooks()` |
| `ModuleLoader.php` | Findet & lädt `module.json` Manifeste | `loadModules()`, `getLoadedModules()` |

### Initialisierungs-Reihenfolge

```
1. Container::create()         → DI-Definitionen geladen
2. Application::create()       → Slim App erzeugt
3. ModuleLoader::loadModules() → module.json Dateien gefunden
4. HookManager::trigger('onAppInit')
5. registerMiddleware()        → SecurityHeadersMiddleware global
6. loadRoutes()                → web.php, api.php, webcron.php
7. $app->run()                 → Request-Verarbeitung
```

---

## 4. PHP Backend — Controllers

### 4.1 Übersicht (19 Controller)

| Controller | Methoden | Abhängigkeiten | Bereich |
|-----------|----------|----------------|---------|
| **ThreadController** | 21 | ThreadApiService, ThreadBulkService, LoggerInterface | Threads |
| **EmailController** | 5 | EmailSendService, LoggerInterface, EmailRepo | E-Mails |
| **ImapController** | 1 | ImapClient, EmailParser, ThreadManager, Encryption, Logger, Repos | IMAP-Sync |
| **LabelController** | 6 | LabelService, LoggerInterface | Labels |
| **UserController** | 6 | UserService, LoggerInterface | User-Verwaltung |
| **AuthController** | 7 | LoggerInterface | Authentifizierung |
| **PersonalImapAccountController** | 6 | PersonalImapAccountService, LoggerInterface | Persönl. IMAP |
| **UserProfileController** | 5 | UserProfileService, LoggerInterface | Benutzer-Profil |
| **SignatureController** | 12 | SignatureService | Signaturen |
| **WebhookController** | 8 | WebhookService, LoggerInterface, WebcronManager | Webhooks |
| **SystemSettingsController** | 9 | SystemSettingsService, AutoDiscoverService, LoggerInterface | System-Config |
| **SystemHealthController** | 4 | SystemHealthService, LoggerInterface | System-Status |
| **CronMonitorController** | 5 | CronMonitorService, LoggerInterface | Cron-Monitor |
| **DatabaseAdminController** | 6 | DatabaseAdminService, LoggerInterface | DB-Verwaltung |
| **LoggerAdminController** | 6 | LoggerAdminService, LoggerInterface | Log-Verwaltung |
| **OAuthAdminController** | 5 | OAuthAdminService, LoggerInterface | OAuth Admin |
| **OAuthController** | 6 | OAuthService, LoggerInterface | OAuth Public |
| **HealthAdminController** | 10 | HealthAdminService | Health-Admin |
| **TwoFactorController** | 6 | TwoFactorAuthService, LoggerInterface | 2FA |

### 4.2 Controller-Methoden im Detail

#### ThreadController (21 Methoden)
```
list(), get(), getDetails(), create(), update(), delete()
addNote(), updateNote(), deleteNote()
markAsRead(), markAsUnread()
assignUsers(), assignEmailToThread()
splitThread(), mergeThreads(), moveEmailToThread()
bulkUpdate(), bulkDelete(), bulkAssign(), bulkSetStatus()
bulkAddLabel(), bulkRemoveLabel()
```

#### EmailController (5 Methoden)
```
send(), reply(), forward(), markAsRead(), markAsUnread()
```

#### AuthController (7 Methoden) — ⚠️ ARCHITEKTUR-PROBLEM
```
showLogin(), login(), logout()
showForgotPassword(), handleForgotPassword()
showResetPassword(), handleResetPassword()
```
**Problem:** Verwendet `header()` + `exit` statt Slim-Responses; liest direkt `$_POST`.

#### SignatureController (12 Methoden)
```
// Persönlich (User):
list(), create(), show(), update(), delete(), setDefault(), getSmtpStatus()
// Global (Admin):
listGlobal(), createGlobal(), showGlobal(), updateGlobal(), deleteGlobal(), setGlobalDefault()
```

---

## 5. PHP Backend — Services

### 5.1 Übersicht (23 Services)

| Service | Abhängigkeiten | Aufgabe |
|---------|----------------|---------|
| **ThreadApiService** | ThreadRepo, EmailRepo, NoteRepo, LabelRepo, Logger, WebhookService | Thread-CRUD, Notizen, E-Mail-Zuordnung |
| **ThreadService** | *(DEAD — nicht registriert in DI)* | War Vorgänger von ThreadApiService |
| **ThreadBulkService** | ThreadRepo, Logger | Massen-Operationen auf Threads |
| **ThreadStatusService** | Logger | Status-Übergänge validieren |
| **EmailSendService** | SmtpClient, EmailRepo, ThreadRepo, Logger, WebhookService | E-Mails senden (Reply/Forward/New) |
| **LabelService** | LabelManager, LabelRepo, ThreadRepo, Logger | Label-CRUD, Thread-Label-Zuordnung |
| **UserService** | Logger | User-CRUD, Stats |
| **UserProfileService** | Logger, EncryptionService | Profil-Update, Avatar, Passwort |
| **PersonalImapAccountService** | ImapAccountRepo, EncryptionService, Logger | Persönliche IMAP-Konten CRUD |
| **WebhookService** | Logger | Webhook-Versand & Zustellung |
| **SystemSettingsService** | SystemSettingRepo, Logger | System-Einstellungen CRUD |
| **SystemHealthService** | Logger + registrierte Module | System-Gesundheitschecks |
| **SignatureService** | SignatureRepo, Logger | E-Mail-Signaturen CRUD |
| **BackupService** | Logger, ConfigService | DB-Backup erstellen/wiederherstellen |
| **CronMonitorService** | Logger | Cron-Ausführungs-Überwachung |
| **DatabaseAdminService** | Logger | DB-Status, Tabellen, Optimierung |
| **LoggerAdminService** | Logger, SystemSettingRepo | Log-Level, Log-Dateien verwalten |
| **HealthAdminService** | Logger, ConfigService | Health-Checks, Self-Healing, Reports |
| **OAuthService** | Logger, EncryptionService | OAuth2-Flows (Authorize/Callback) |
| **OAuthAdminService** | Logger | OAuth-Provider Admin |
| **PasswordResetService** | Logger, SmtpClient, SmtpConfig | Passwort-Reset-Token & E-Mail |
| **TwoFactorAuthService** | Logger, EncryptionService | TOTP, Backup-Codes, QR |
| **AutoDiscoverService** | Logger | IMAP/SMTP Auto-Discovery (MX, SRV, Well-Known) |

### 5.2 Service-Abhängigkeitsbaum

```
ThreadApiService
├── ThreadRepository (Interface)
├── EloquentEmailRepository (Interface)
├── EloquentNoteRepository (Interface)
├── LabelRepository
├── WebhookService
│   └── Logger
└── Logger

EmailSendService
├── SmtpClientInterface → PHPMailerSmtpClient
├── EloquentEmailRepository (Interface)
├── ThreadRepository (Interface)
├── WebhookService
└── Logger

LabelService
├── LabelManagerInterface → LabelManager
├── LabelRepository
├── ThreadRepository (Interface)
└── Logger

SystemSettingsService
├── SystemSettingRepository
│   ├── EncryptionService
│   └── Logger
└── Logger

ImapController (direkt, kein Service!)
├── ImapAccountRepository
├── ImapClientInterface → ImapClient
├── EmailParserInterface → EmailParser
├── ThreadManagerInterface → ThreadManager
├── EncryptionService
├── ThreadRepository
├── EmailRepository
└── Logger
```

---

## 6. PHP Backend — Repositories

### 6.1 Übersicht (7 Repositories)

| Repository | Interface | Model | Wichtige Methoden |
|-----------|-----------|-------|-------------------|
| **ThreadRepository** | `ThreadRepositoryInterface` | Thread | `find()`, `findAll()`, `save()`, `delete()`, `updateMetadata()`, `findByThreadUid()`⚠️, `countByStatus()`⚠️, `findClosedForArchiving()`⚠️ |
| **EloquentEmailRepository** | `EmailRepositoryInterface` | Email | `save()`, `findByMessageId()`, `findByThreadId()`, `existsByMessageId()`, `getUnprocessed()`⚠️ |
| **EloquentNoteRepository** | `NoteRepositoryInterface` | InternalNote | `create()`, `update()`, `delete()`, `findByThreadId()` |
| **LabelRepository** | *(kein Interface!)* | Label | `findAll()`, `findById()`, `create()`, `update()`, `delete()`, `detachAllFromThread()`⚠️ |
| **ImapAccountRepository** | *(kein Interface!)* | ImapAccount | `findAll()`, `findById()`, `save()`, `deactivate()`⚠️, `getAccountsWithErrors()`⚠️, `getStaleAccounts()`⚠️ |
| **SystemSettingRepository** | *(kein Interface!)* | SystemSetting | `get()`, `set()`, `getAll()`, `delete()` |
| **SignatureRepository** | *(kein Interface!)* | Signature | `findAll()`, `findById()`, `create()`, `update()`, `delete()`, `setDefault()` |

⚠️ = Methode existiert, wird aber nirgendwo aufgerufen (Dead Code)

### 6.2 Interface-Lücken

**Mit Interface:** ThreadRepository, EloquentEmailRepository, EloquentNoteRepository  
**Ohne Interface:** LabelRepository, ImapAccountRepository, SystemSettingRepository, SignatureRepository

→ Verstößt gegen das Layer-Abstraction-Prinzip aus `basics.txt`

---

## 7. PHP Backend — Models

### 7.1 Übersicht (14 Models)

| Model | Tabelle | Beziehungen | Besonderheiten |
|-------|---------|-------------|----------------|
| `BaseModel` (abstract) | — | — | Basis-Klasse, gemeinsame Logik |
| `Thread` | threads | hasMany(Email, InternalNote, ThreadAssignment), belongsToMany(Label) | Status-Enum, Soft-Delete-artig via `archived` |
| `Email` | emails | belongsTo(Thread) | Message-ID Index, HTML-Inhalt |
| `User` | users | hasMany(InternalNote, ThreadAssignment) | Rollen (admin/user), Settings-JSON |
| `Label` | labels | belongsToMany(Thread) | System + Custom Labels |
| `InternalNote` | internal_notes | belongsTo(Thread, User) | Position-Feld für Sortierung |
| `ThreadAssignment` | thread_assignments | belongsTo(Thread, User) | Zuweisungs-Beziehung |
| `ImapAccount` | imap_accounts | — | Verschlüsseltes Passwort |
| `Webhook` | webhooks | hasMany(WebhookDelivery) | HMAC-Signatur |
| `WebhookDelivery` | webhook_deliveries | belongsTo(Webhook) | Zustellungs-Log |
| `Signature` | signatures | belongsTo(User) | Global/Personal, Default-Flag |
| `SystemSetting` | system_settings | — | Key-Value-Paare |
| `CronExecution` | cron_executions | — | Cron-Job-Protokoll |
| `OAuthProvider` | oauth_providers | — | OAuth2-Provider-Config |

### 7.2 Beziehungsdiagramm (Datenbank)

```
users ─────────┬──── thread_assignments ────── threads
               │                                  │
               │    ┌─────────────────────────────┤
               │    │              │               │
               ▼    ▼              ▼               ▼
        internal_notes        emails        thread_labels ── labels
               
imap_accounts (shared + personal)
system_settings (key-value)
signatures (global + personal → users)
webhooks → webhook_deliveries
cron_executions
oauth_providers
```

---

## 8. PHP Backend — Middleware

| Middleware | Status | Anwendung |
|-----------|--------|-----------|
| `SecurityHeadersMiddleware` | ✅ AKTIV | Global (in `Application.php`) |
| `AuthMiddleware` | ✅ AKTIV | Route-Level (alle `/api/*` Gruppen) |
| `AdminMiddleware` | ✅ AKTIV | Route-Level (Admin-Routen) |
| `RateLimitMiddleware` | ⚠️ ZOMBIE | Im DI registriert, in `api.php` resolved, aber **nie mit `->add()` angewandt** |
| `CsrfMiddleware` | ⚠️ ZOMBIE | Im DI registriert, aber nie als Slim-Middleware angewandt |

---

## 9. Module System

### 9.1 Module-Übersicht

| Modul | Pfad | Kern-Klassen | Status |
|-------|------|-------------|--------|
| **config** | `src/modules/config/` | `ConfigService` (implements `ConfigInterface`) | ✅ Aktiv |
| **logger** | `src/modules/logger/` | `LoggerService` (implements PSR-3 `LoggerInterface`) | ✅ Aktiv |
| **encryption** | `src/modules/encryption/` | `EncryptionService` (implements `EncryptionInterface`) | ✅ Aktiv |
| **imap** | `src/modules/imap/` | `ImapClient`, `EmailParser`, `ThreadManager`, `HtmlSanitizer` | ✅ Aktiv |
| **smtp** | `src/modules/smtp/` | `PHPMailerSmtpClient`, `SmtpConfig` | ✅ Aktiv |
| **label** | `src/modules/label/` | `LabelManager` | ✅ Aktiv |
| **webcron** | `src/modules/webcron/` | `WebcronManager` | ✅ Aktiv |
| **theme** | `src/modules/theme/` | `ThemeService` | ✅ Aktiv |
| **auth** | `src/modules/auth/` | *(LEER — keine Dateien!)* | ❌ Dead |

### 9.2 IMAP-Modul im Detail (größtes Modul)

```
src/modules/imap/
├── src/
│   ├── ImapClient.php (625 Z.)       → IMAP-Verbindung, Ordner, Nachrichten
│   ├── ImapClientInterface.php        → Interface
│   ├── EmailParser.php                → Rohe E-Mails parsen
│   ├── EmailParserInterface.php       → Interface
│   ├── ThreadManager.php              → Threading-Logik (Message-ID/References)
│   ├── ThreadManagerInterface.php     → Interface
│   ├── HtmlSanitizer.php             → HTML-E-Mails bereinigen (HTMLPurifier)
│   ├── HtmlSanitizerInterface.php    → Interface
│   ├── DTOs/
│   │   └── ParsedEmail.php           → Daten-Transferobjekt
│   └── Exceptions/
│       └── ImapException.php          → Modul-spezifische Exception
├── config/
│   └── imap.php                       → Standard-Konfiguration
├── module.json                        → Modul-Manifest
└── README.md
```

---

## 10. DI Container Bindings

### `src/config/container.php` (~55 Bindings)

#### Infrastruktur
| Key | → Implementierung |
|-----|-------------------|
| `ConfigInterface` | `ConfigService` |
| `LoggerInterface` | `LoggerService` |
| `EncryptionInterface` | `EncryptionService` |
| `'database'` | `initDatabase()` (Eloquent Bootstrap) |
| `'smtp.config'` | `SmtpConfig` (aus DB oder Fallback) |
| `'webcron.config'` | Config-Array aus Datei |

#### Module (Interfaces → Implementierungen)
| Interface | → Klasse |
|-----------|----------|
| `ImapClientInterface` | `ImapClient` |
| `EmailParserInterface` | `EmailParser` |
| `ThreadManagerInterface` | `ThreadManager` |
| `SmtpClientInterface` | `PHPMailerSmtpClient` |
| `LabelManagerInterface` | `LabelManager` |
| `WebcronManagerInterface` | `WebcronManager` |
| `ThemeServiceInterface` | `ThemeService` |

#### Repositories
| Key | → Klasse |
|-----|----------|
| `ThreadRepositoryInterface` | `ThreadRepository` |
| `EmailRepositoryInterface` | `EloquentEmailRepository` |
| `NoteRepositoryInterface` | `EloquentNoteRepository` |
| `ThreadRepository` | Factory |
| `LabelRepository` | Factory |
| `ImapAccountRepository` | Factory |
| `SystemSettingRepository` | Factory |
| `SignatureRepository` | Factory |

#### Services (alle via Factory)
| Service | Wichtigste Deps |
|---------|-----------------|
| `ThreadApiService` | Repos, Logger, WebhookService |
| `ThreadBulkService` | ThreadRepo, Logger |
| `ThreadStatusService` | Logger |
| `EmailSendService` | SmtpClient, Repos, Logger, WebhookService |
| `LabelService` | LabelManager, Repos, Logger |
| `UserService` | Logger |
| `UserProfileService` | Logger, Encryption |
| `PersonalImapAccountService` | ImapAccountRepo, Encryption, Logger |
| `WebhookService` | Logger |
| `SystemSettingsService` | SystemSettingRepo, Logger |
| `SystemHealthService` | Logger |
| `SignatureService` | SignatureRepo, Logger |
| `BackupService` | Logger, Config |
| `CronMonitorService` | Logger |
| `DatabaseAdminService` | Logger |
| `LoggerAdminService` | Logger, SystemSettingRepo |
| `OAuthService` | Logger, Encryption |
| `OAuthAdminService` | Logger |
| `HealthAdminService` | Logger, Config |
| `PasswordResetService` | Logger, SmtpClient, SmtpConfig |
| `TwoFactorAuthService` | Logger, Encryption |
| `AutoDiscoverService` | Logger |

#### Controllers (alle via Factory)
| Controller | Wichtigste Deps |
|-----------|-----------------|
| `ThreadController` | ThreadApiService, ThreadBulkService, Logger |
| `EmailController` | EmailSendService, Logger, EmailRepo |
| `ImapController` | ImapClient, EmailParser, ThreadManager, Encryption, Repos, Logger |
| `LabelController` | LabelService, Logger |
| `UserController` | UserService, Logger |
| `AuthController` | Logger |
| `PersonalImapAccountController` | PersonalImapAccountService, Logger |
| `UserProfileController` | UserProfileService, Logger |
| `SignatureController` | SignatureService |
| `WebhookController` | WebhookService, Logger, WebcronManager |
| `SystemSettingsController` | SystemSettingsService, AutoDiscoverService, Logger |
| `SystemHealthController` | SystemHealthService, Logger |
| `CronMonitorController` | CronMonitorService, Logger |
| `DatabaseAdminController` | DatabaseAdminService, Logger |
| `LoggerAdminController` | LoggerAdminService, Logger |
| `OAuthAdminController` | OAuthAdminService, Logger |
| `OAuthController` | OAuthService, Logger |
| `HealthAdminController` | HealthAdminService |
| `TwoFactorController` | TwoFactorAuthService, Logger |

#### Middleware
| Key | Notiz |
|-----|-------|
| `AuthMiddleware` | ✅ Aktiv |
| `AdminMiddleware` | ✅ Aktiv |
| `SecurityHeadersMiddleware` | ✅ Global |
| `RateLimitMiddleware` | ⚠️ Registriert aber nie applied |
| `CsrfMiddleware` | ⚠️ Registriert aber nie applied |

#### ⚠️ Tote Imports in container.php
```php
use CiInbox\App\Services\PollingService;         // Klasse existiert NICHT
use CiInbox\App\Services\EmailProcessingService;  // Klasse existiert NICHT
use CiInbox\App\Models\Webhook;                   // Import nie verwendet
use CiInbox\App\Models\WebhookDelivery;            // Import nie verwendet
```

---

## 11. Route Map

### 11.1 Web-Routen (`src/routes/web.php`)

| Methode | Pfad | Handler | Middleware |
|---------|------|---------|------------|
| GET | `/` | Redirect → `/inbox` oder `/auth/login` | — |
| GET | `/auth/login` | `AuthController::showLogin` | — |
| POST | `/auth/login` | `AuthController::login` | — |
| POST | `/auth/logout` | `AuthController::logout` | — |
| GET | `/inbox` | Closure → `inbox.php` | Session-Check |
| GET | `/status` | Closure → inline Status-HTML | — |

### 11.2 API-Routen (`src/routes/api.php`) — ~120 Routen

#### Threads (Auth)
| Methode | Pfad | Handler |
|---------|------|---------|
| GET | `/api/threads` | `ThreadController::list` |
| POST | `/api/threads` | `ThreadController::create` |
| GET | `/api/threads/{id}` | `ThreadController::get` |
| GET | `/api/threads/{id}/details` | `ThreadController::getDetails` |
| PUT | `/api/threads/{id}` | `ThreadController::update` |
| DELETE | `/api/threads/{id}` | `ThreadController::delete` |
| POST | `/api/threads/{id}/notes` | `ThreadController::addNote` |
| PUT | `/api/threads/{id}/notes/{noteId}` | `ThreadController::updateNote` |
| DELETE | `/api/threads/{id}/notes/{noteId}` | `ThreadController::deleteNote` |
| POST | `/api/threads/{id}/mark-read` | `ThreadController::markAsRead` |
| POST | `/api/threads/{id}/mark-unread` | `ThreadController::markAsUnread` |
| POST | `/api/threads/{id}/assign` | `ThreadController::assignUsers` |
| POST | `/api/threads/{id}/emails/{emailId}/assign` | `ThreadController::assignEmailToThread` |
| POST | `/api/threads/{id}/split` | `ThreadController::splitThread` |
| POST | `/api/threads/{targetId}/merge` | `ThreadController::mergeThreads` |
| POST | `/api/threads/{id}/reply` | `EmailController::reply` |
| POST | `/api/threads/{id}/forward` | `EmailController::forward` |
| PATCH | `/api/emails/{emailId}/thread` | `ThreadController::moveEmailToThread` |

#### Thread Bulk (Auth)
| Methode | Pfad | Handler |
|---------|------|---------|
| POST | `/api/threads/bulk/update` | `ThreadController::bulkUpdate` |
| POST | `/api/threads/bulk/delete` | `ThreadController::bulkDelete` |
| POST | `/api/threads/bulk/assign` | `ThreadController::bulkAssign` |
| POST | `/api/threads/bulk/status` | `ThreadController::bulkSetStatus` |
| POST | `/api/threads/bulk/labels/add` | `ThreadController::bulkAddLabel` |
| POST | `/api/threads/bulk/labels/remove` | `ThreadController::bulkRemoveLabel` |

#### E-Mails (Auth)
| Methode | Pfad | Handler |
|---------|------|---------|
| POST | `/api/emails/send` | `EmailController::send` |
| POST | `/api/emails/{id}/read` | `EmailController::markAsRead` |
| POST | `/api/emails/{id}/unread` | `EmailController::markAsUnread` |

#### IMAP, Labels, Users, Profile, 2FA, Signatures, Onboarding
*(Detaillierte Tabelle s. Abschnitt 11 der Vorrecherche)*

| Gruppe | Routen-Anzahl | Middleware |
|--------|--------------|------------|
| IMAP Sync | 1 | Auth |
| Labels | 6 | Auth |
| Users (Admin) | 6 | Admin+Auth |
| Personal IMAP | 6 | Auth |
| User Profile | 5 | Auth |
| Theme | 2 | Auth |
| 2FA | 6 | Auth |
| Onboarding | 2 | Auth |
| System (Health/Cron/Errors) | 3 | Auth |

#### Admin-Routen (Admin+Auth)
| Gruppe | Routen-Anzahl | Controller |
|--------|--------------|------------|
| Admin Settings (IMAP/SMTP) | 9 | SystemSettingsController |
| Admin Cron | 5 | CronMonitorController |
| Admin Database | 6 | DatabaseAdminController |
| Admin Logger | 6 | LoggerAdminController |
| Admin OAuth | 5+3 | OAuthAdminController + OAuthController |
| Admin Backup | 10 | Closures → BackupService |
| Admin Health | 10 | HealthAdminController |
| Admin Users Stats | 1 | Closure → UserService |
| Admin Signatures | 5 | SignatureController |
| Webhooks | 7 | WebhookController |

#### OAuth Public (kein Auth)
| Methode | Pfad | Handler |
|---------|------|---------|
| GET | `/api/oauth/providers` | `OAuthController::listProviders` |
| GET | `/oauth/authorize/{provider}` | `OAuthController::authorize` |
| GET | `/oauth/callback/{provider}` | `OAuthController::callback` |

### 11.3 Webcron-Routen (`src/routes/webcron.php`)

| Methode | Pfad | Handler | Auth |
|---------|------|---------|------|
| GET | `/webcron/poll` | WebcronManager | API-Key + IP-Whitelist |
| GET | `/webcron/status` | WebcronManager | — (Public Monitoring) |
| GET | `/webcron/test` | WebcronManager | API-Key |

---

## 12. Frontend — JavaScript

### 12.1 JS-Dateien Übersicht (17 Dateien)

| Datei | Zeilen | Status | Geladen von |
|-------|--------|--------|-------------|
| `assets/js/theme-switcher.js` | ~100 | ✅ Aktiv | inbox.php, settings.php, admin, login |
| `assets/js/error-handler.js` | ~300 | ✅ Aktiv | inbox.php |
| `assets/js/error-handler-integration-guide.js` | 221 | ❌ Dead | — (Doku-Datei) |
| `assets/js/thread-detail-renderer.js` | 2390 | ❌ Dead | — (Legacy, nie geladen) |
| `assets/js/modules/accessibility.js` | ~150 | ✅ Aktiv | inbox.php |
| `assets/js/modules/api-client.js` | ~200 | ✅ Aktiv | inbox.php |
| `assets/js/modules/ui-components.js` | ~600 | ✅ Aktiv | inbox.php |
| `assets/js/modules/thread-renderer.js` | ~800 | ✅ Aktiv | inbox.php |
| `assets/js/modules/inbox-manager.js` | ~1200 | ✅ Aktiv | inbox.php |
| `assets/js/modules/skeleton-loader.js` | ~200 | ✅ Aktiv | inbox.php |
| `assets/js/modules/keyboard-shortcuts.js` | ~400 | ✅ Aktiv | inbox.php |
| `assets/js/modules/user-onboarding.js` | ~500 | ✅ Aktiv | inbox.php |
| `assets/js/modules/email-composer.js` | ~600 | ✅ Aktiv | inbox.php |
| `assets/js/modules/loading-state-manager.js` | ~150 | ❌ Dead | — (nie geladen) |
| `modules/theme/assets/theme-switcher.js` | ~100 | ❌ Dead Duplikat | — |
| `src/modules/theme/assets/theme-switcher.js` | ~100 | Quell-Kopie | — (nicht web-served) |

### 12.2 Lade-Reihenfolge in inbox.php

```html
<!-- 1. i18n Bridge (~170+ Keys) -->
<script>window.i18n = { ... }</script>

<!-- 2. Theme (unabhängig) -->
<script src="assets/js/theme-switcher.js">

<!-- 3. Foundation Layer -->
<script src="assets/js/error-handler.js">       → window.ErrorHandler
<script src="assets/js/modules/accessibility.js"> → window.Accessibility  
<script src="assets/js/modules/api-client.js">    → window.ApiClient

<!-- 4. UI Layer -->
<script src="assets/js/modules/ui-components.js">  → window.UiComponents
<script src="assets/js/modules/thread-renderer.js"> → window.ThreadRenderer
<script src="assets/js/modules/inbox-manager.js">   → window.InboxManager

<!-- 5. Enhancement Layer -->
<script src="assets/js/modules/skeleton-loader.js">     → window.SkeletonLoader
<script src="assets/js/modules/keyboard-shortcuts.js">   → window.KeyboardShortcuts
<script src="assets/js/modules/user-onboarding.js">     → window.UserOnboarding
<script src="assets/js/modules/email-composer.js">       → window.EmailComposer

<!-- 6. Inline Init (~500 Zeilen) -->
<script> document.addEventListener('DOMContentLoaded', ...) </script>
```

### 12.3 Abhängigkeitskette

```
_t() (i18n)
  ↓
ErrorHandler → ApiClient → Accessibility
  ↓
UiComponents (nutzt: ErrorHandler, _t)
  ↓
ThreadRenderer (nutzt: UiComponents, ErrorHandler, _t)
  ↓
InboxManager (nutzt: ThreadRenderer, UiComponents, ApiClient, ErrorHandler, _t)
  ↓
SkeletonLoader (nutzt: _t)
KeyboardShortcuts (nutzt: InboxManager, UiComponents, _t)
UserOnboarding (nutzt: InboxManager, _t)
EmailComposer (nutzt: ApiClient, UiComponents, InboxManager, _t)
```

### 12.4 Seiten-spezifische JS-Ladung

| Seite | JS-Dateien |
|-------|-----------|
| inbox.php | 11 externe + ~500 Z. Inline |
| settings.php | theme-switcher + ~300 Z. Inline |
| admin-settings.php | theme-switcher + ~400 Z. Inline |
| admin-settings-new.php | theme-switcher + ~200 Z. Inline |
| user-management.php | theme-switcher + Bootstrap 5.3 CDN + ~300 Z. Inline |
| login.php | theme-switcher + ~50 Z. Inline |
| backup-management.php | theme-switcher + ~200 Z. Inline |
| system-health.php | theme-switcher + ~200 Z. Inline |
| forgot-password.php | ~30 Z. Inline |
| reset-password.php | ~30 Z. Inline |
| setup/ | setup.js (standalone) |

### 12.5 Bekannte JS-Probleme

| Problem | Schwere | Details |
|---------|---------|---------|
| `escapeHtml()` dupliziert | Mittel | In 5+ Dateien identisch implementiert |
| Skeleton vs Loading State | Niedrig | `skeleton-loader.js` + `_loading-states.css` + `loading-state-manager.js` überlappen |
| Alle Globals | Hoch | Alle Module kommunizieren über `window.*` — kein Module-System |
| ~3.160 Z. Dead JS | Mittel | thread-detail-renderer.js + loading-state-manager.js + integration-guide |

---

## 13. Frontend — CSS

### 13.1 ITCSS-Architektur (42 Dateien, ~5.135 Zeilen)

```
CSS/
├── 1-settings/   _variables.css (174 Z.)     — CSS Custom Properties
├── 3-generic/    _reset.css (84 Z.)          — CSS Reset
├── 4-elements/   _typography.css (97 Z.)     — Basis-Typografie
│                 _forms.css (39 Z.)          — Basis-Formulare  
├── 5-objects/    _layout.css (60 Z.)         — Seiten-Layout
├── 6-components/ (33 Dateien, 4.273 Z.)      — UI-Komponenten
├── 7-utilities/  _utilities.css (63 Z.)      — Helper-Klassen
│                 _display.css (60 Z.) ⚠️     — ORPHAN (nie geladen)
│                 _accessibility.css (236 Z.)  — A11y
├── main.css (49 Z.)                          — @import Aggregator
└── modules/theme/theme-dark.css (295 Z.)     — Dark Mode
```

### 13.2 Duale Lade-Strategie (Problem!)

| Strategie | Seiten | HTTP-Requests |
|-----------|--------|--------------|
| **34 einzelne `<link>` Tags** | inbox.php | 34 Requests |
| **1× main.css** (@import Kaskade) | Alle anderen (settings, admin, login, etc.) | 1 + 22 @imports |

**Problem:** `main.css` importiert nur 22 der 33 Komponenten-Dateien. Die 11 fehlenden:
`_assigned-users`, `_assignment-picker`, `_avatar`, `_context-menu`, `_email-composer`, `_email-unread`, `_inbox-view`, `_label-filter`, `_label-picker`, `_skeleton`, `_user-picker`

### 13.3 Inline-CSS (~774 Zeilen)

| Seite | Zeilen | Inhalt |
|-------|--------|--------|
| admin-settings.php | ~245 | Admin-Panel, Signatur-Editor |
| user-management.php | ~230 | Tabellen, Formulare + Bootstrap-Mix |
| system-health.php | ~122 | Health-Dashboard-Karten |
| admin-settings-new.php | ~94 | Neues Admin-Layout |
| backup-management.php | ~80 | Backup-Panel |
| View-Partials (3×) | ~25 | Health, Signatures, OAuth Module |

### 13.4 Orphan-CSS

| Datei | Zeilen | Grund |
|-------|--------|-------|
| `6-components/_loading-states.css` | 310 | Nicht in main.css, nicht in inbox.php |
| `7-utilities/_display.css` | 60 | Nicht in main.css, nicht in inbox.php |
| `public/modules/theme/theme-dark.css` | 295 | Duplikat, Original in src/modules/ |

---

## 14. Frontend — Views & Pages

### 14.1 View-Dateien (`src/views/`)

| Pfad | Eingebunden von | Zweck |
|------|----------------|-------|
| `views/auth/login.php` | `AuthController::showLogin()` | Login-Formular (Slim-Route) |
| `views/partials/header.php` | admin-settings-new.php, settings.php | Wiederverwendbarer App-Header |
| `views/partials/user-dropdown.php` | header.php, andere Seiten | User-Dropdown-Menü |
| `views/admin/tabs/overview.php` | **NIRGENDWO** ⚠️ | Dead — Tab-Overview für alten Admin |
| `views/admin/modules/010-imap.php` | admin-settings-new.php (auto-discover) | IMAP-Einstellungen |
| `views/admin/modules/020-smtp.php` | auto-discover | SMTP-Einstellungen |
| `views/admin/modules/030-cron.php` | auto-discover | Cron-Monitor |
| `views/admin/modules/040-backup.php` | auto-discover | Backup-Verwaltung |
| `views/admin/modules/050-database.php` | auto-discover | Datenbank-Verwaltung |
| `views/admin/modules/060-users.php` | auto-discover | User-Verwaltung |
| `views/admin/modules/065-oauth.php` | auto-discover | OAuth2-Provider |
| `views/admin/modules/070-signatures.php` | auto-discover | Signaturen |
| `views/admin/modules/080-logger.php` | auto-discover | Logger-Config |
| `views/admin/modules/090-health.php` | auto-discover | System-Health |

### 14.2 Auto-Discovery-Muster (admin-settings-new.php)

```php
$modules = glob(dirname(__DIR__) . '/views/admin/modules/*.php');
sort($modules); // Sortierung nach Dateiname = Reihenfolge
foreach ($modules as $module) {
    include $module; // 010, 020, 030, ...
}
```

---

## 15. Setup Wizard

### `src/public/setup/` (14 Dateien)

```
setup/
├── index.php                    → Haupt-Controller (7-Schritte-Wizard)
├── index.php.backup-phase2      → ❌ Altes Backup (Dead)
├── setup.css                    → Standalone-Styles (574 Z.)
├── setup.js                     → Client-JS (AJAX, Navigation)
└── includes/
    ├── functions.php            → Shared Utilities
    ├── ajax-handlers.php        → AJAX-Endpunkte (Connection-Tests)
    ├── step-1-hosting.php       → Hosting-Kompatibilität
    ├── step-2-requirements.php  → PHP-Erweiterungen
    ├── step-3-database.php      → DB-Verbindung
    ├── step-4-admin.php         → Admin-Account
    ├── step-5-imap-smtp.php     → IMAP/SMTP-Config
    ├── step-6-review.php        → Überprüfung
    └── step-7-complete.php      → Fertig-Seite
```

---

## 16. Database & Migrations

### 16.1 Migrations (19+ Dateien in `database/migrations/`)

| Nr. | Tabelle/Änderung |
|-----|-----------------|
| 001 | `users` |
| 002 | `imap_accounts` |
| 003 | `threads` |
| 004 | `emails` |
| 005 | `labels` |
| 006 | `thread_assignments` |
| 007 | `thread_labels` |
| 008 | `imap_accounts` (zweite) + `internal_notes` |
| 009 | `webhooks` |
| 010 | Sender-Felder zu threads |
| 011 | Position zu internal_notes |
| 012 | Archived-Status |
| 013 | User-Settings-Felder |
| 014 | `signatures` |
| 015 | Thread-Status-Enum |
| 016 | Theme-Mode + `system_settings` |
| 017 | `cron_executions` |
| 018+ | Weitere (OAuth, etc.) |

### 16.2 Datenbank-Skripte

| Datei | Typ | Status |
|-------|-----|--------|
| `migrate.php` | Migration-Runner | ✅ Produktiv |
| `check-integrity.php` | Audit-Tool | ✅ Utility |
| `check-migrations.php` | Migration-Status | ✅ Utility |
| `seed-system-settings.php` | System-Defaults | ✅ Utility |
| `seed-test-data.php` | Testdaten | Dev-Only |
| `fix-message-counts.php` | Reparatur | ✅ Utility |
| `fix-passwords.php` | Reparatur | ✅ Utility |
| `update-thread-senders.php` | Reparatur | ✅ Utility |
| `cleanup-orphaned-threads.php` | Reparatur | ✅ Utility |
| `run_008.php` – `run_019.php` | Einmal-Runner | ⚠️ Aufräumen |
| `test.php` | CRUD-Test | Dev-Only |
| `check-position.php` | Schema-Check | Dev-Only |
| `restore-test-emails.php` | Test-Restore | Dev-Only |

---

## 17. i18n / Localization

### 17.1 System-Architektur

```
src/config/i18n.php          → PHP Helper: __(), _e(), i18n_init(), i18n_lang(), i18n_has()
src/config/lang/en.json      → 438 Keys (English)
src/config/lang/de.json      → 438 Keys (Deutsch)

inbox.php:
  <script>window.i18n = { ... }  → ~170+ Keys für JS
  
JS-Dateien:
  _t(key, params?)            → window.i18n[key] mit {placeholder} Ersetzung
```

### 17.2 Konvertierte Dateien

**PHP-Seiten:** inbox.php, settings.php, login.php, forgot-password.php, reset-password.php, backup-management.php, system-health.php, user-dropdown.php (Partial)

**JS-Module:** inbox-manager.js, ui-components.js, keyboard-shortcuts.js, email-composer.js, user-onboarding.js, error-handler.js, accessibility.js, api-client.js, skeleton-loader.js

**Nicht konvertiert (bewusst):** Setup-Wizard (einmalig), JSDoc-Kommentare, thread-detail-renderer.js (Dead)

---

## 18. Scripts & Tooling

### `scripts/`

| Datei | Zweck |
|-------|-------|
| `create-production-release.php` | Produktions-ZIP mit `.deployignore` |
| `create-vendor-zip.php` | Vendor-ZIP für Hosting ohne Composer |
| `create-vendor-zip-windows.php` | Windows-optimiert |
| `create-vendor-zip.ps1` | PowerShell-Version |
| `encrypt-password.php` | CLI: Passwort verschlüsseln |
| `verify-installation.php` | Produktions-Readiness-Check |
| `dev-router.php` | Router für `php -S` (bildet die .htaccess nach) |

### `scripts/maintenance/`

| Datei | Zweck |
|-------|-------|
| `check-integrity.php` | Datenbank-Konsistenz prüfen |
| `cleanup-orphaned-threads.php` | Threads ohne Mails archivieren/löschen |
| `fix-message-counts.php` | `message_count` neu berechnen |
| `seed-system-settings.php` | Standard-Einstellungen anlegen |

`scripts/debug/` wurde entfernt (Routen-Liste: `GET /api` als Admin, Routen-Test: `tests/unit/RoutesTest.php`).

---

## 19. Tests

| Verzeichnis | Inhalt | Status |
|-------------|--------|--------|
| `tests/unit/` | 58 PHPUnit-Tests: Routen, DI-Container, MigrationRunner, Verschlüsselung, HTML-Sanitizer (XSS), Setup-`.env`, Services (Passwort-Reset, Push, Status, IMAP-Test, Cron-Token, ...) | ✅ CI auf PHP 8.3/8.4/8.5 |
| statische Analyse | `phpstan.neon`, Level 2 | ✅ fehlerfrei, läuft in CI |

`tests/manual/`, `tests/integration/` und `tests/e2e/` wurden entfernt (Ad-hoc-Skripte gegen lokale Mailserver, nicht lauffähig).

---

## 20. Documentation

### Wurzel-Doku
| Datei | Zweck |
|-------|-------|
| `README.md` | Projekt-Übersicht, Schnellstart |
| `CONTRIBUTING.md` | Beitrags-Richtlinien |
| `basics.txt` | Kern-Entwicklungsprinzipien |

### `docs/`
| Datei | Zweck |
|-------|-------|
| `installation.md` | Installation auf Shared Hosting, Webcron, PWA, Updates (ersetzt DEPLOYMENT.md, VENDOR-INSTALLATION.md) |
| `development.md` | Lokale Entwicklung, Tests, Konventionen (ersetzt GETTING-STARTED.md) |
| `admin/admin-settings-guide.md` | Admin-Oberfläche |
| `LICENSE-COMPLIANCE.md` | Lizenzen der Abhängigkeiten |
| `dev/` | architecture.md, ARCHITECTURE-MAP.md (diese Datei), api.md, frontend-js-architecture.md, vision.md |

Sprint-Berichte, WIP-Notizen und Analyse-Dokumente (~70 Dateien) wurden im Dezember 2026 entfernt; sie sind in der Git-Historie erhalten.

---

## 21. Dead Code & Orphans

> **✅ Status (2025-07-15):** Alle Punkte in 21.1, 21.2, 21.4, 21.5 wurden behoben.  
> Dead Code entfernt (~5.800+ Zeilen), Middleware aktiviert, Redundanzen aufgelöst.

### 21.1 Definitiv Dead (sicher entfernbar)

| # | Datei/Pfad | Typ | Zeilen | Grund | Status |
|---|-----------|-----|--------|-------|--------|
| 1 | `src/app/Services/ThreadService.php` | PHP Service | ? | Ersetzt durch ThreadApiService, nicht in DI | ✅ Gelöscht |
| 2 | `src/modules/auth/` | Verzeichnis | 0 | Leer — Auth-Logik in Controller/Middleware | ✅ Gelöscht |
| 3 | `src/app/Repositories/Mock/` | Verzeichnis | 0 | Leer — nie erstellt | ✅ Gelöscht |
| 4 | `src/app/Repositories/Eloquent/` | Verzeichnis | 0 | Leer — Repos auf Eltern-Ebene | ✅ Gelöscht |
| 5 | `src/views/admin/tabs/overview.php` | PHP View | 274 | Nie eingebunden | ✅ Gelöscht |
| 6 | `src/public/setup/index.php.backup-phase2` | Backup | 2004 | Altes Backup | ✅ Gelöscht |
| 7 | `src/public/assets/js/thread-detail-renderer.js` | JS | 2390 | Legacy, nie geladen | ✅ Gelöscht |
| 8 | `src/public/assets/js/modules/loading-state-manager.js` | JS | ~150 | Nie geladen | ✅ Gelöscht |
| 9 | `src/public/assets/js/error-handler-integration-guide.js` | JS | 221 | Doku-only | ✅ Gelöscht |
| 10 | `src/public/modules/theme/assets/theme-dark.css` | CSS | 295 | Duplikat | ✅ Gelöscht |
| 11 | `src/public/modules/theme/assets/theme-switcher.js` | JS | ~100 | Duplikat | ✅ Gelöscht |
| 12 | `src/public/assets/css/6-components/_loading-states.css` | CSS | 310 | Orphan | ✅ Gelöscht |
| 13 | `src/public/assets/css/7-utilities/_display.css` | CSS | 60 | Orphan | ✅ Gelöscht |
| 14 | `container.php` Zeile 31-32 | PHP Import | — | Klassen existieren nicht | ✅ Entfernt |
| 15 | `container.php` Zeile 49-50 | PHP Import | — | Imports nie verwendet | ✅ Entfernt |
| 16 | 11× `database/run_*.php` + check-position, test | PHP Skript | — | Einmal-Runner, erledigt | ✅ Gelöscht |
| 17 _(neu)_ | `src/views/auth/login.php` | PHP View | 115 | Alte Login-View, ersetzt durch standalone login.php | ✅ Gelöscht |

### 21.2 Zombie-Code (registriert, nie aktiv)

| # | Element | Grund | Status |
|---|---------|-------|--------|
| 1 | `RateLimitMiddleware` | DI registriert, resolved, aber nie `->add()` | ✅ Auf 24 Route-Groups applied |
| 2 | `CsrfMiddleware` | DI registriert, nie als Slim-Middleware applied | ✅ Auf 24 Route-Groups applied + Frontend CSRF-Integration |

### 21.3 Unbenutzte Repository-Methoden

| Repository | Methode | Aufrufer |
|-----------|---------|---------|
| ThreadRepository | `findByThreadUid()` | Keiner |
| ThreadRepository | `countByStatus()` | Keiner |
| ThreadRepository | `findClosedForArchiving()` | Keiner |
| EloquentEmailRepository | `getUnprocessed()` | Keiner |
| LabelRepository | `detachAllFromThread()` | Keiner |
| ImapAccountRepository | `deactivate()` | Keiner |
| ImapAccountRepository | `getAccountsWithErrors()` | Keiner |
| ImapAccountRepository | `getStaleAccounts()` | Keiner |

### 21.4 Redundante Seiten

| Alt | Neu | Problem | Status |
|-----|-----|---------|--------|
| `admin-settings.php` (1434 Z.) | `admin-settings-new.php` (759 Z.) | Alt ist verlinkt, Neu ist unerreichbar | ✅ Alt gelöscht, Neu umbenannt zu admin-settings.php |

### 21.5 Ungenutztes Vendor-Paket

| Paket | Grund | Status |
|-------|-------|--------|
| `sabre/dav` (^4.6) | Kein `use Sabre\...` im gesamten `src/` | ✅ Aus composer.json entfernt |

---

## 22. Architektur-Probleme & Schulden

> **✅ Stand (2026-12-13):** #11 und #18 erledigt, #1 entschärft (gemeinsamer Seiten-Bootstrap). Offen: #1 (Slim für Seiten), #9 (JS-Module). Neue Punkte siehe 22.5.

### 22.1 Kritisch

| # | Problem | Betroffene Dateien | Impact | Status |
|---|---------|-------------------|--------|--------|
| 1 | **11 Seiten bypassen Slim** | Alle PHP-Seiten außer index.php | Kein zentrales Routing, duplizierte Auth-Prüfungen | 🟨 Teilweise: Auth/Session/CSRF zentral in `src/bootstrap/page.php`; Routing weiter ohne Slim |
| 2 | **AuthController nutzt `header()`/`exit`** | AuthController.php | Bricht Slim-Response-Kette, untestbar | ✅ Slim-Auth-Routes leiten auf standalone login.php um, AuthController nutzt LoggerInterface + strict_types |
| 3 | **AuthController liest `$_POST` direkt** | AuthController.php | Statt Slim PSR-7 Request | ✅ Slim-Routes rufen login()/logout() nicht mehr auf, redirect zu standalone Pages |
| 4 | **4 Repos ohne Interface** | LabelRepo, ImapAccountRepo, SystemSettingRepo, SignatureRepo | Verletzt Layer-Abstraction-Prinzip (basics.txt) | ✅ 4 Interfaces erstellt, Repos implementieren sie, DI-Bindings ergänzt |
| 5 | **RateLimitMiddleware nie applied** | api.php, container.php | Rate-Limiting existiert nicht trotz Registrierung | ✅ Auf alle 24 Route-Groups applied (100 req/min/60s) |

### 22.2 Hoch

| # | Problem | Betroffene Dateien | Impact | Status |
|---|---------|-------------------|--------|--------|
| 6 | **Duale CSS-Lade-Strategie** | inbox.php vs. alle anderen | 34 HTTP-Requests vs 1, main.css unvollständig | ✅ main.css um 11 fehlende Imports ergänzt, inbox.php nutzt jetzt main.css (1 Request statt 34) |
| 7 | **~774 Z. Inline-CSS** | admin-settings, user-mgmt, health | Wartbarkeit, Duplikation | ✅ Extrahiert: _system-health.css, _user-management.css neu; admin-settings nutzt bestehende _admin.css BEM-Klassen |
| 8 | **~500 Z. Inline-JS in inbox.php** | inbox.php | Nicht cachebar, schwer testbar | ✅ ~960 Z. extrahiert nach inbox-app.js (IIFE), nur PHP-Datenbrücken inline |
| 9 | **Alle JS-Module als `window.*` Globals** | Alle 11 JS-Dateien | Kein echtes Module-System, Namespace-Kollisionen | ⬜ Offen (strukturelles Pattern) |
| 10 | **`escapeHtml()` in 5+ Dateien dupliziert** | ui-components, thread-renderer, etc. | DRY-Verletzung | ✅ Zentralisiert in utils.js, lokale Kopien durch Referenz ersetzt |
| 11 | **Bootstrap 5.3 CDN nur auf user-management.php** | user-management.php | Inkonsistentes CSS-Framework | ✅ Seite ist nur noch eine Weiterleitung auf Admin > Users |
| 12 | **`views/auth/login.php` ohne Cache-Busting** | views/auth/login.php | 9 `<link>` Tags ohne `asset_version()` | ✅ Datei gelöscht, standalone login.php hat Cache-Busting |

### 22.3 Mittel

| # | Problem | Betroffene Dateien | Impact | Status |
|---|---------|-------------------|--------|--------|
| 13 | **ThreadService vs ThreadApiService** | ThreadService.php (dead) | Verwirrung über aktiven Service | ✅ ThreadService.php gelöscht |
| 14 | **admin-settings.php vs admin-settings-new.php** | Beide Dateien | Migration unvollständig | ✅ Alt gelöscht, Neu umbenannt |
| 15 | **Duplizierte Theme-Dateien** | src/modules/theme/, src/public/modules/theme/ | 3 Kopien von theme-switcher.js, 2 von theme-dark.css | ✅ Duplikate in src/public/modules/theme/ gelöscht |
| 16 | **ImapController ohne Service-Schicht** | ImapController.php | Direkte Modul-Nutzung statt Service | ✅ ImapSyncService extrahiert (~370 Z.), Controller auf ~80 Z. reduziert, alle Dependencies via Interfaces |
| 17 | **`sabre/dav` ungenutzt** | composer.json | Unnötige Dependency | ✅ Aus composer.json entfernt |
| 18 | **Leere Test-Verzeichnisse** | tests/unit/, integration/, e2e/ | Keine automatisierten Tests | ✅ 58 PHPUnit-Tests + PHPStan in CI |

### 22.4 Neue Verbesserungen (2025-07-15)

| # | Verbesserung | Details |
|---|-------------|---------|
| A | **CsrfMiddleware aktiviert** | 24 Route-Groups, Frontend-Integration via csrf-protection.js (globaler fetch-Interceptor), CSRF Meta-Tags in allen 6 Seiten |
| B | **SignatureRepository Fix** | LoggerService → LoggerInterface, declare(strict_types=1) |
| C | **Alle Repos mit strict_types** | LabelRepo, SystemSettingRepo, SignatureRepo ergänzt |
| D | **utils.js Shared Utilities** | escapeHtml() zentralisiert, in alle Pages included |
| E | **Dark-Theme-Bug Fix** | inbox.php hatte kein theme-dark.css — jetzt via main.css |
| F | **ImapSyncService extrahiert (#16)** | ~370 Z. Business Logic aus ImapController, Controller auf ~80 Z. reduziert |
| G | **Inline-CSS extrahiert (#7)** | `_system-health.css`, `_user-management.css` neu; admin-settings nutzt bestehende `_admin.css` BEM-Klassen |
| H | **Inline-JS extrahiert (#8)** | ~960 Z. aus inbox.php → `inbox-app.js` (IIFE), nur PHP-Datenbrücken inline |
| I | **Carbon::now() Fix** | ImapAccountRepository: `now()` → `Carbon::now()` (kein Laravel-Helper) |
| J | **DI-Entkopplung** | 23 Dateien: Konkrete Klassen → Interfaces (LoggerInterface, RepositoryInterfaces, ConfigInterface, etc.) |
| K | **Container Migration** | ~65 `$container->get(ConcreteClass)` → `$container->get(Interface)` in container.php |
| L | **ThreadRepositoryInterface** | 3 fehlende Methoden ergänzt: `find()`, `create()`, `findBySubjectAndTimeWindow()` |
| M | **CronMonitorService Fix** | Service-Locator Anti-Pattern → Proper Constructor Injection |
| N | **ThreadController Bugfixes** | `$threadApiService` → `$threadService`, `$id` in catch-Blöcken |

### 22.5 Revision (2026-12-13)

| # | Verbesserung | Details |
|---|-------------|---------|
| O | **Setup-Wizard repariert** | Schrieb `DB_NAME`/`DB_USER`/`DB_PASS`, App liest `DB_DATABASE`/`DB_USERNAME`/`DB_PASSWORD`; Admin-Insert scheiterte an `avatar_color`. Ende-zu-Ende im Browser getestet. |
| P | **MigrationRunner** | Eine Tabelle `migrations`, idempotente Migrationen, CLI (`--status`), Wizard und Admin > Database ("Run database update") |
| Q | **api.php** | 1.829 → ~320 Zeilen, `[Controller::class, 'method']`, Middleware-Helfer `$user`/`$admin` |
| R | **Controller-Basis** | `Controller::json()/success()/error()`, keine 17 Kopien von `jsonResponse()` mehr |
| S | **container.php** | 732 → ~220 Zeilen Autowiring; aufgelöster Objektgraph vorher/nachher identisch |
| T | **Seiten-Bootstrap** | `src/bootstrap/page.php`: `ci_require_user()`, `ci_csrf_token()`, `ci_end_session()` |
| U | **Bugs** | Rollen-Enum agent/user, Passwort-Reset-Mail, IMAP-Test, Log-Level-Einstellung, fehlende Webhook-Tabellen, Health-DB-Check, `.env`-Escapes, leerer Inbox-Zustand nie sichtbar |

Neu erkannte offene Punkte:

| # | Problem | Empfehlung |
|---|---------|-----------|
| 19 | ~~ext-imap ist seit PHP 8.4 nicht mehr im Kern (PECL)~~ | ✅ Erledigt: `directorytree/imapengine` (reines PHP), Import neu aufgebaut und gegen Dovecot getestet |
| 20 | ~~Admin > IMAP (`system_settings`) wird vom Polling nicht genutzt~~ | ✅ Erledigt: Admin > IMAP bearbeitet das Team-Konto (`imap_accounts.is_shared`), persönliche Konten werden nicht importiert |
| 21 | ~~RateLimitMiddleware vertraut `X-Forwarded-For`~~ | ✅ Erledigt: `ClientIp` + `TRUSTED_PROXIES`, Login-Sperre pro Konto und IP (`LoginThrottle`) |
| 22 | ~~Logout per GET~~ | ✅ Erledigt: nur POST mit CSRF-Token |

---

## 23. Beziehungsdiagramm

### 23.1 Request-Flow (API)

```
Browser → .htaccess → src/public/index.php
                          │
                     Application.php
                          │
                    ┌─────┴─────┐
                    │           │
              SecurityHeaders  Routes
              (Global MW)       │
                          ┌────┴────┐
                          │         │
                   RateLimitMiddleware  (alle API-Gruppen)
                          │
                   AuthMiddleware + AdminMiddleware (Route-Level)
                          │
                   CsrfMiddleware  (POST/PUT/DELETE/PATCH validiert)
                          │
                     Controller
                          │
                     Service
                     ├── Repository (via Interface) → Eloquent Model → DB
                     ├── Module (IMAP/SMTP/etc.)
                     └── Logger
```

### 23.2 Request-Flow (Standalone Pages)

```
Browser → .htaccess → src/public/{page}.php
                          │
                     session_start()
                     CSRF-Token generieren
                          │
                     Manuelle Auth-Prüfung
                          │
                     Direkter PHP-Output
                     ├── include views/partials/*
                     ├── API-Aufrufe via Fetch (JS)
                     │   └── csrf-protection.js Interceptor
                     │       fügt X-CSRF-Token Header hinzu
                     └── Inline JS + CSS
```

### 23.3 Modul-Abhängigkeiten

```
ConfigService ←── LoggerService
     │                │
     ▼                ▼
EncryptionService ← ImapClient
     │                ├── EmailParser
     ▼                ├── ThreadManager
PHPMailerSmtpClient   └── HtmlSanitizer
     │
     ▼
WebcronManager ←── ImapAccountRepo
     │
     ▼
ThemeService (unabhängig)
LabelManager (unabhängig)
```

### 23.4 Frontend-Abhängigkeitsgraph

```
window.i18n (_t helper)
     │
     ├── ErrorHandler
     ├── ApiClient
     └── Accessibility
          │
          ├── UiComponents ←── ThreadRenderer
          │                        │
          │                   InboxManager
          │                   ├── SkeletonLoader
          │                   ├── KeyboardShortcuts  
          │                   ├── UserOnboarding
          │                   └── EmailComposer
          │
          └── ThemeSwitcher (unabhängig)
```

---

## Zusammenfassung für Überarbeitung

### Statistiken

| Metrik | Wert |
|--------|------|
| PHP-Controller | 23 (+ abstrakte Basis `Controller`) |
| PHP-Services | 27 |
| PHP-Repositories | 7 (alle mit Interface) |
| Eloquent Models | 15 |
| Middleware | 5 (alle aktiv) |
| Module | 8 |
| DI-Einträge | ~35 (Rest per Autowiring) |
| Slim-Routen | 160 (`GET /api` listet sie) |
| JS-Dateien | 18 (+inbox-app.js) |
| CSS-Dateien | 44 (+_system-health.css, +_user-management.css) |
| i18n-Keys | 438 (DE/EN) |
| Inline-CSS | ~0 Zeilen (war ~774) |
| Inline-JS | ~290 Z. PHP-Datenbrücken (war ~1250+) |
| Standalone PHP-Seiten | 11 (gemeinsamer Bootstrap, ohne Slim) |
| Automatisierte Tests | 89 PHPUnit + PHPStan Level 2 |

### Top-Prioritäten für Überarbeitung

1. ~~IMAP-Zukunft klären (#19)~~, ~~Eine IMAP-Konfiguration (#20)~~ — erledigt Dez. 2026
2. **Slim-Routing konsolidieren** — Seiten als Slim-Routen, Bootstrap ist schon zentral (#1)
3. **JS-Module-System** — `window.*` Globals durch ES-Module ersetzen (#9)
4. ~~Bootstrap CDN entfernen (#11)~~, ~~Automatisierte Tests (#18)~~ — erledigt Dez. 2026

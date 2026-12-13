<?php

/**
 * Container Definitions
 * 
 * Defines how services should be created and injected.
 */

use CiInbox\Modules\Config\ConfigService;
use CiInbox\Modules\Config\ConfigInterface;
use CiInbox\Modules\Logger\LoggerService;
use CiInbox\Modules\Logger\LoggerInterface;
use CiInbox\Modules\Encryption\EncryptionService;
use CiInbox\Modules\Encryption\EncryptionInterface;
use CiInbox\Modules\Label\LabelManager;
use CiInbox\Modules\Label\LabelManagerInterface;
use CiInbox\Modules\Webcron\WebcronManager;
use CiInbox\Modules\Webcron\WebcronManagerInterface;
use CiInbox\Modules\Imap\ImapClientInterface;
use CiInbox\Modules\Imap\ImapClient;
use CiInbox\Modules\Imap\Parser\EmailParserInterface;
use CiInbox\Modules\Imap\Parser\EmailParser;
use CiInbox\Modules\Imap\Manager\ThreadManagerInterface;
use CiInbox\Modules\Imap\Manager\ThreadManager;
use CiInbox\App\Controllers\ImapController;
use CiInbox\App\Controllers\ThreadController;
use CiInbox\App\Controllers\LabelController;
use CiInbox\App\Controllers\UserController;
use CiInbox\App\Services\LabelService;
use CiInbox\App\Services\UserService;
use CiInbox\App\Services\ImapSyncService;
use CiInbox\App\Services\ThreadApiService;
use CiInbox\App\Repositories\LabelRepository;
use CiInbox\App\Repositories\LabelRepositoryInterface;
use CiInbox\App\Repositories\ThreadRepository;
use CiInbox\App\Repositories\ImapAccountRepository;
use CiInbox\App\Repositories\ImapAccountRepositoryInterface;
use CiInbox\App\Repositories\ThreadRepositoryInterface;
use CiInbox\App\Repositories\EmailRepositoryInterface;
use CiInbox\App\Repositories\EloquentEmailRepository;
use CiInbox\App\Repositories\NoteRepositoryInterface;
use CiInbox\App\Repositories\EloquentNoteRepository;
use CiInbox\Modules\Smtp\SmtpClientInterface;
use CiInbox\Modules\Smtp\PHPMailerSmtpClient;
use CiInbox\Modules\Smtp\SmtpConfig;
use CiInbox\App\Services\EmailSendService;
use CiInbox\App\Controllers\EmailController;
use CiInbox\App\Services\WebhookService;
use CiInbox\App\Controllers\WebhookController;
use CiInbox\App\Controllers\AuthController;
use CiInbox\App\Services\ThreadBulkService;
use CiInbox\App\Services\ThreadStatusService;
use CiInbox\App\Services\PersonalImapAccountService;
use CiInbox\App\Controllers\PersonalImapAccountController;
use CiInbox\App\Services\UserProfileService;
use CiInbox\App\Controllers\UserProfileController;
use CiInbox\App\Services\SystemHealthService;
use CiInbox\Modules\Theme\ThemeServiceInterface;
use CiInbox\Modules\Theme\ThemeService;

return [
    // Config Service
    ConfigInterface::class => function() {
        return new ConfigService(__DIR__ . '/../../');
    },

    // Logger Service
    // Level: LOG_LEVEL from .env (default info). The admin setting
    // 'logger.level' overrides it once the database is up (see 'database').
    LoggerInterface::class => function($container) {
        $container->get(ConfigInterface::class); // loads .env into $_ENV
        return new LoggerService(
            __DIR__ . '/../../logs',
            \CiInbox\Core\Env::get('LOG_LEVEL', 'info'),
            'app'
        );
    },

    // Encryption Service
    EncryptionInterface::class => function($container) {
        return new EncryptionService($container->get(ConfigInterface::class));
    },

    // Database Connection (Eloquent already initialized in bootstrap)
    'database' => function($container) {
        require_once __DIR__ . '/../bootstrap/database.php';
        $capsule = initDatabase($container->get(ConfigInterface::class));

        // Apply the log level chosen in the admin settings, if any
        try {
            $level = \CiInbox\App\Models\SystemSetting::where('setting_key', 'logger.level')->value('setting_value');
            $logger = $container->get(LoggerInterface::class);
            if ($level && $logger instanceof LoggerService) {
                $logger->setLevel((string) $level);
            }
        } catch (\Throwable) {
            // Table missing (fresh install) or DB down: keep the .env level
        }

        return $capsule;
    },
    
    // Repositories
    LabelRepository::class => function($container) {
        return new LabelRepository(
            $container->get(LoggerInterface::class)
        );
    },
    
    // LabelRepositoryInterface â†’ LabelRepository
    LabelRepositoryInterface::class => function($container) {
        return $container->get(LabelRepository::class);
    },
    
    ThreadRepository::class => function($container) {
        return new ThreadRepository($container->get(LoggerInterface::class));
    },
    
    // New Repository Interfaces (M2 Sprint 2.1)
    // Unified: ThreadRepository implements ThreadRepositoryInterface
    ThreadRepositoryInterface::class => function($container) {
        return $container->get(ThreadRepository::class);
    },
    
    EmailRepositoryInterface::class => function($container) {
        return new EloquentEmailRepository(
            $container->get(LoggerInterface::class)
        );
    },
    
    NoteRepositoryInterface::class => function($container) {
        return new EloquentNoteRepository(
            $container->get(LoggerInterface::class)
        );
    },
    
    // Thread API Service (M2 Sprint 2.1)
    ThreadApiService::class => function($container) {
        return new ThreadApiService(
            $container->get(ThreadRepositoryInterface::class),
            $container->get(EmailRepositoryInterface::class),
            $container->get(NoteRepositoryInterface::class),
            $container->get(LoggerInterface::class),
            $container->get(WebhookService::class)
        );
    },
    
    // Thread Bulk Operations Service
    ThreadBulkService::class => function($container) {
        return new ThreadBulkService(
            $container->get(ThreadRepositoryInterface::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // Thread Status Service (Auto-Status Management)
    ThreadStatusService::class => function($container) {
        return new ThreadStatusService(
            $container->get(LoggerInterface::class)
        );
    },
    
    // Thread Controller (M2 Sprint 2.1)
    ThreadController::class => function($container) {
        return new ThreadController(
            $container->get(ThreadApiService::class),
            $container->get(ThreadBulkService::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // ========== SYSTEM SETTINGS (Required for SMTP Config) ==========
    
    // SystemSetting Repository
    \CiInbox\App\Repositories\SystemSettingRepository::class => function($container) {
        return new \CiInbox\App\Repositories\SystemSettingRepository(
            $container->get(EncryptionInterface::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // SystemSettingRepositoryInterface â†’ SystemSettingRepository
    \CiInbox\App\Repositories\SystemSettingRepositoryInterface::class => function($container) {
        return $container->get(\CiInbox\App\Repositories\SystemSettingRepository::class);
    },
    
    // SystemSettings Service
    \CiInbox\App\Services\SystemSettingsService::class => function($container) {
        return new \CiInbox\App\Services\SystemSettingsService(
            $container->get(\CiInbox\App\Repositories\SystemSettingRepositoryInterface::class),
            $container->get(LoggerInterface::class),
            fn () => $container->get(ImapClientInterface::class)
        );
    },
    
    // ========== SMTP MODULE (M2 Sprint 2.2) ==========
    
    // SMTP Config - Load from database via SystemSettingsService
    'smtp.config' => function($container) {
        // Check if SystemSettingsService is available
        if ($container->has(\CiInbox\App\Services\SystemSettingsService::class)) {
            $settingsService = $container->get(\CiInbox\App\Services\SystemSettingsService::class);
            $dbConfig = $settingsService->getSmtpConfig();
            
            // If database config exists and is valid, use it
            if (!empty($dbConfig['host'])) {
                // Transform database format to SmtpConfig format
                // DB stores 'ssl' (bool), SmtpConfig expects 'encryption' (string)
                $encryption = 'none';
                if (!empty($dbConfig['ssl'])) {
                    $encryption = ($dbConfig['port'] == 465) ? 'ssl' : 'tls';
                }
                
                return SmtpConfig::fromArray([
                    'host' => $dbConfig['host'],
                    'port' => $dbConfig['port'],
                    'username' => $dbConfig['username'] ?? '',
                    'password' => $dbConfig['password'] ?? '',
                    'encryption' => $encryption,
                    'from_email' => $dbConfig['from_email'],
                    'from_name' => $dbConfig['from_name']
                ]);
            }
        }
        
        // Fallback to file config if DB not available or empty
        $config = require __DIR__ . '/../modules/smtp/config/smtp.config.php';
        return SmtpConfig::fromArray($config);
    },
    
    // SMTP Client Interface
    SmtpClientInterface::class => function($container) {
        return new PHPMailerSmtpClient(
            $container->get(LoggerInterface::class)
        );
    },
    
    // Email Send Service (M2 Sprint 2.2)
    EmailSendService::class => function($container) {
        return new EmailSendService(
            $container->get(SmtpClientInterface::class),
            $container->get(EmailRepositoryInterface::class),
            $container->get(ThreadRepositoryInterface::class),
            $container->get(LoggerInterface::class),
            $container->get('smtp.config'),
            $container->get(WebhookService::class)
        );
    },
    
    // Email Controller (M2 Sprint 2.2)
    EmailController::class => function($container) {
        return new EmailController(
            $container->get(EmailSendService::class),
            $container->get(LoggerInterface::class),
            $container->get(EmailRepositoryInterface::class)
        );
    },
    
    // ========== IMAP MODULE ==========
    
    // IMAP Client
    ImapClientInterface::class => function($container) {
        return new ImapClient(
            $container->get(LoggerInterface::class),
            $container->get(ConfigInterface::class)
        );
    },
    
    // Email Parser
    EmailParserInterface::class => function($container) {
        return new EmailParser(
            $container->get(LoggerInterface::class)
        );
    },
    
    // Thread Manager
    ThreadManagerInterface::class => function($container) {
        return new ThreadManager(
            $container->get(LoggerInterface::class),
            $container->get(ThreadRepository::class)
        );
    },
    
    // ========== LABEL MODULE ==========
    
    // Label Manager
    LabelManagerInterface::class => function($container) {
        $configService = $container->get(ConfigInterface::class);
        $labelConfig = require __DIR__ . '/../modules/label/config/label.config.php';
        
        return new LabelManager(
            $container->get(LabelRepository::class),
            $container->get(LoggerInterface::class),
            $labelConfig
        );
    },
    
    // Label Service
    LabelService::class => function($container) {
        return new LabelService(
            $container->get(LabelManagerInterface::class),
            $container->get(LabelRepositoryInterface::class),
            $container->get(ThreadRepositoryInterface::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // Label Controller
    LabelController::class => function($container) {
        return new LabelController(
            $container->get(LabelService::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // User Service
    UserService::class => function($container) {
        return new UserService(
            $container->get(LoggerInterface::class)
        );
    },
    
    // User Controller
    UserController::class => function($container) {
        return new UserController(
            $container->get(UserService::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // ========== WEBCRON MODULE ==========
    
    // Webcron Config
    'webcron.config' => function() {
        return require __DIR__ . '/../modules/webcron/config/webcron.config.php';
    },
    
    // Webcron Manager (refactored to use internal API)
    WebcronManagerInterface::class => function($container) {
        return new WebcronManager(
            $container->get(ImapAccountRepositoryInterface::class),
            $container->get(LoggerInterface::class),
            $container->get('webcron.config')
        );
    },
    
    // Webcron Manager concrete class (alias to interface)
    WebcronManager::class => function($container) {
        return $container->get(WebcronManagerInterface::class);
    },
    
    // IMAP Sync Service
    ImapSyncService::class => function($container) {
        return new ImapSyncService(
            $container->get(ImapAccountRepositoryInterface::class),
            $container->get(EmailRepositoryInterface::class),
            $container->get(ThreadRepositoryInterface::class),
            $container->get(LabelRepositoryInterface::class),
            $container->get(ImapClientInterface::class),
            $container->get(EmailParserInterface::class),
            $container->get(ThreadManagerInterface::class),
            $container->get(EncryptionInterface::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // IMAP Controller
    ImapController::class => function($container) {
        return new ImapController(
            $container->get(ImapSyncService::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // IMAP Account Repository
    ImapAccountRepository::class => function($container) {
        return new ImapAccountRepository(
            $container->get(LoggerInterface::class)
        );
    },
    
    // ImapAccountRepositoryInterface â†’ ImapAccountRepository
    ImapAccountRepositoryInterface::class => function($container) {
        return $container->get(ImapAccountRepository::class);
    },
    
    // Webhook Service
    WebhookService::class => function($container) {
        return new WebhookService(
            $container->get(LoggerInterface::class)
        );
    },
    
    // Webhook Controller
    WebhookController::class => function($container) {
        return new WebhookController(
            $container->get(WebhookService::class),
            $container->get(LoggerInterface::class),
            $container->get(WebcronManagerInterface::class)
        );
    },
    
    // Auth Controller
    AuthController::class => function($container) {
        return new AuthController(
            $container->get(LoggerInterface::class)
        );
    },
    
    // Personal IMAP Account Service
    PersonalImapAccountService::class => function($container) {
        return new PersonalImapAccountService(
            $container->get(ImapAccountRepositoryInterface::class),
            $container->get(EncryptionInterface::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // Personal IMAP Account Controller
    PersonalImapAccountController::class => function($container) {
        return new PersonalImapAccountController(
            $container->get(PersonalImapAccountService::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // User Profile Service
    UserProfileService::class => function($container) {
        return new UserProfileService(
            $container->get(LoggerInterface::class),
            $container->get(EncryptionInterface::class)
        );
    },
    
    // User Profile Controller
    UserProfileController::class => function($container) {
        return new UserProfileController(
            $container->get(UserProfileService::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // ========== PUSH NOTIFICATIONS (PWA) ==========

    \CiInbox\App\Services\WebPushService::class => function($container) {
        $config = $container->get(ConfigInterface::class);
        $appUrl = (string) $config->get('APP_URL', '');
        $host = parse_url($appUrl, PHP_URL_HOST) ?: 'localhost';
        // VAPID subject must be an https URL or a mailto: address
        $subject = str_starts_with($appUrl, 'https://') ? $appUrl : 'mailto:admin@' . $host;

        return new \CiInbox\App\Services\WebPushService(
            $container->get(\CiInbox\App\Repositories\SystemSettingRepositoryInterface::class),
            $container->get(LoggerInterface::class),
            $subject
        );
    },

    \CiInbox\App\Services\PushSenderInterface::class => function($container) {
        return $container->get(\CiInbox\App\Services\WebPushService::class);
    },

    \CiInbox\App\Services\NotificationService::class => function($container) {
        return new \CiInbox\App\Services\NotificationService(
            $container->get(\CiInbox\App\Services\PushSenderInterface::class),
            $container->get(LoggerInterface::class)
        );
    },

    // ========== SYSTEM HEALTH MODULE (M5 Sprint 5.3) ==========
    
    // System Health Service
    SystemHealthService::class => function($container) {
        $healthService = new SystemHealthService(
            $container->get(LoggerInterface::class)
        );
        
        // Register modules for health checks
        // Only modules that implement ModuleHealthInterface can report health
        // (ConfigService does not; registering it crashed the health page).
        foreach ([LoggerInterface::class, ConfigInterface::class, EncryptionInterface::class] as $moduleId) {
            $module = $container->get($moduleId);
            if ($module instanceof \CiInbox\App\Interfaces\ModuleHealthInterface) {
                $healthService->registerModule($module);
            }
        }
        
        return $healthService;
    },
    
    // ========== SIGNATURE MODULE ==========
    
    // Signature Repository
    \CiInbox\App\Repositories\SignatureRepository::class => function($container) {
        return new \CiInbox\App\Repositories\SignatureRepository(
            $container->get(LoggerInterface::class)
        );
    },
    
    // SignatureRepositoryInterface â†’ SignatureRepository
    \CiInbox\App\Repositories\SignatureRepositoryInterface::class => function($container) {
        return $container->get(\CiInbox\App\Repositories\SignatureRepository::class);
    },
    
    // Signature Service
    \CiInbox\App\Services\SignatureService::class => function($container) {
        return new \CiInbox\App\Services\SignatureService(
            $container->get(\CiInbox\App\Repositories\SignatureRepositoryInterface::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // Signature Controller
    \CiInbox\App\Controllers\SignatureController::class => function($container) {
        return new \CiInbox\App\Controllers\SignatureController(
            $container->get(\CiInbox\App\Services\SignatureService::class)
        );
    },
    
    // ========== SYSTEM SETTINGS MODULE ==========
    
    // Note: SystemSettingRepository and SystemSettingsService are defined earlier
    // (before SMTP config) to avoid circular dependencies
    
    // AutoDiscover Service
    \CiInbox\App\Services\AutoDiscoverService::class => function($container) {
        return new \CiInbox\App\Services\AutoDiscoverService(
            $container->get(LoggerInterface::class)
        );
    },
    
    // SystemSettings Controller
    \CiInbox\App\Controllers\SystemSettingsController::class => function($container) {
        return new \CiInbox\App\Controllers\SystemSettingsController(
            $container->get(\CiInbox\App\Services\SystemSettingsService::class),
            $container->get(\CiInbox\App\Services\AutoDiscoverService::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // CronMonitor Service
    \CiInbox\App\Services\CronMonitorService::class => function($container) {
        return new \CiInbox\App\Services\CronMonitorService(
            $container->get(LoggerInterface::class),
            $container->get(\CiInbox\App\Repositories\SystemSettingRepositoryInterface::class)
        );
    },
    
    // CronMonitor Controller
    \CiInbox\App\Controllers\CronMonitorController::class => function($container) {
        return new \CiInbox\App\Controllers\CronMonitorController(
            $container->get(\CiInbox\App\Services\CronMonitorService::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // ========== BACKUP SERVICE ==========
    
    // Backup Service
    \CiInbox\App\Services\BackupService::class => function($container) {
        return new \CiInbox\App\Services\BackupService(
            $container->get(LoggerInterface::class),
            $container->get(ConfigInterface::class)
        );
    },
    
    // ========== DATABASE ADMIN ==========
    
    // Database Admin Service
    \CiInbox\App\Services\DatabaseAdminService::class => function($container) {
        return new \CiInbox\App\Services\DatabaseAdminService(
            $container->get(LoggerInterface::class)
        );
    },
    
    // Database Admin Controller
    \CiInbox\App\Controllers\DatabaseAdminController::class => function($container) {
        return new \CiInbox\App\Controllers\DatabaseAdminController(
            $container->get(\CiInbox\App\Services\DatabaseAdminService::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // ========== LOGGER ADMIN ==========
    
    // Logger Admin Service
    \CiInbox\App\Services\LoggerAdminService::class => function($container) {
        return new \CiInbox\App\Services\LoggerAdminService(
            $container->get(LoggerInterface::class),
            $container->get(\CiInbox\App\Repositories\SystemSettingRepositoryInterface::class)
        );
    },
    
    // Logger Admin Controller
    \CiInbox\App\Controllers\LoggerAdminController::class => function($container) {
        return new \CiInbox\App\Controllers\LoggerAdminController(
            $container->get(\CiInbox\App\Services\LoggerAdminService::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // ========== OAUTH ADMIN ==========
    
    // OAuth Admin Service
    \CiInbox\App\Services\OAuthAdminService::class => function($container) {
        return new \CiInbox\App\Services\OAuthAdminService(
            $container->get(LoggerInterface::class),
            $container->get(\CiInbox\App\Repositories\SystemSettingRepositoryInterface::class)
        );
    },
    
    // OAuth Admin Controller
    \CiInbox\App\Controllers\OAuthAdminController::class => function($container) {
        return new \CiInbox\App\Controllers\OAuthAdminController(
            $container->get(\CiInbox\App\Services\OAuthAdminService::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // ========== HEALTH MODULE ==========
    
    // Health Admin Service
    \CiInbox\App\Services\HealthAdminService::class => function($container) {
        return new \CiInbox\App\Services\HealthAdminService(
            $container->get(LoggerInterface::class),
            $container->get(ConfigInterface::class)
        );
    },
    
    // Health Admin Controller
    \CiInbox\App\Controllers\HealthAdminController::class => function($container) {
        return new \CiInbox\App\Controllers\HealthAdminController(
            $container->get(\CiInbox\App\Services\HealthAdminService::class)
        );
    },
    
    // ========== THEME MODULE ==========
    
    // Theme Service
    ThemeServiceInterface::class => function($container) {
        return new ThemeService(
            $container->get(LoggerInterface::class),
            $container->get(ConfigInterface::class)
        );
    },
    
    ThemeService::class => function($container) {
        return $container->get(ThemeServiceInterface::class);
    },
    
    // ========== MIDDLEWARE ==========
    
    // Auth Middleware
    \CiInbox\App\Middleware\AuthMiddleware::class => function($container) {
        return new \CiInbox\App\Middleware\AuthMiddleware(
            $container->get(LoggerInterface::class)
        );
    },
    
    // Admin Middleware
    \CiInbox\App\Middleware\AdminMiddleware::class => function($container) {
        return new \CiInbox\App\Middleware\AdminMiddleware(
            $container->get(LoggerInterface::class)
        );
    },
    
    // Rate Limit Middleware
    \CiInbox\App\Middleware\RateLimitMiddleware::class => function($container) {
        return new \CiInbox\App\Middleware\RateLimitMiddleware(
            $container->get(LoggerInterface::class),
            100,  // 100 requests per minute
            60    // 60 second window
        );
    },
    
    // CSRF Middleware
    \CiInbox\App\Middleware\CsrfMiddleware::class => function($container) {
        return new \CiInbox\App\Middleware\CsrfMiddleware(
            $container->get(LoggerInterface::class)
        );
    },
    
    // Security Headers Middleware
    \CiInbox\App\Middleware\SecurityHeadersMiddleware::class => function($container) {
        return new \CiInbox\App\Middleware\SecurityHeadersMiddleware();
    },
    
    // ========== OAUTH & PASSWORD RESET ==========
    
    // OAuth Service
    \CiInbox\App\Services\OAuthService::class => function($container) {
        return new \CiInbox\App\Services\OAuthService(
            $container->get(LoggerInterface::class),
            $container->get(EncryptionInterface::class)
        );
    },
    
    // OAuth Controller
    \CiInbox\App\Controllers\OAuthController::class => function($container) {
        return new \CiInbox\App\Controllers\OAuthController(
            $container->get(\CiInbox\App\Services\OAuthService::class),
            $container->get(LoggerInterface::class)
        );
    },
    
    // Password Reset Service
    \CiInbox\App\Services\PasswordResetService::class => function($container) {
        return new \CiInbox\App\Services\PasswordResetService(
            $container->get(LoggerInterface::class),
            $container->get(SmtpClientInterface::class),
            $container->get('smtp.config')
        );
    },
    
    // ========== TWO-FACTOR AUTHENTICATION ==========
    
    // 2FA Service
    \CiInbox\App\Services\TwoFactorAuthService::class => function($container) {
        return new \CiInbox\App\Services\TwoFactorAuthService(
            $container->get(LoggerInterface::class),
            $container->get(EncryptionInterface::class)
        );
    },
    
    // 2FA Controller
    \CiInbox\App\Controllers\TwoFactorController::class => function($container) {
        return new \CiInbox\App\Controllers\TwoFactorController(
            $container->get(\CiInbox\App\Services\TwoFactorAuthService::class),
            $container->get(LoggerInterface::class)
        );
    },
];

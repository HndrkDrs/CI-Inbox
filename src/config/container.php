<?php

/**
 * DI container definitions (PHP-DI).
 *
 * Most classes need no entry here: PHP-DI autowires them from their
 * constructor type hints. A class or id only needs a definition when
 *   - an interface has to be mapped to its implementation,
 *   - the constructor takes values that are not services (paths, numbers,
 *     config arrays), or
 *   - building it needs logic (settings from the DB, health modules, ...).
 *
 * Every entry is a singleton per request.
 */

declare(strict_types=1);

use function DI\autowire;
use function DI\get;

use CiInbox\App\Repositories;
use CiInbox\App\Services;
use CiInbox\App\Middleware\RateLimitMiddleware;
use CiInbox\Core\Env;
use CiInbox\Modules\Config\ConfigInterface;
use CiInbox\Modules\Config\ConfigService;
use CiInbox\Modules\Encryption\EncryptionInterface;
use CiInbox\Modules\Encryption\EncryptionService;
use CiInbox\Modules\Imap;
use CiInbox\Modules\Label\LabelManager;
use CiInbox\Modules\Label\LabelManagerInterface;
use CiInbox\Modules\Logger\LoggerInterface;
use CiInbox\Modules\Logger\LoggerService;
use CiInbox\Modules\Smtp\PHPMailerSmtpClient;
use CiInbox\Modules\Smtp\SmtpClientInterface;
use CiInbox\Modules\Smtp\SmtpConfig;
use CiInbox\Modules\Theme\ThemeService;
use CiInbox\Modules\Theme\ThemeServiceInterface;
use CiInbox\Modules\Webcron\WebcronManager;
use CiInbox\Modules\Webcron\WebcronManagerInterface;
use Psr\Container\ContainerInterface;

return [

    // ========== CORE ==========

    // Reads .env (and copies it into $_ENV) and src/config/*.php
    ConfigInterface::class => fn () => new ConfigService(__DIR__ . '/../../'),
    ConfigService::class => get(ConfigInterface::class),

    // Level: LOG_LEVEL from .env (default info). The admin setting
    // 'logger.level' overrides it once the database is up (see 'database').
    LoggerInterface::class => function (ContainerInterface $c) {
        $c->get(ConfigInterface::class); // loads .env into $_ENV
        return new LoggerService(__DIR__ . '/../../logs', Env::get('LOG_LEVEL', 'info'), 'app');
    },
    // Some classes type-hint PSR-3 or the concrete logger: same instance
    Psr\Log\LoggerInterface::class => get(LoggerInterface::class),
    LoggerService::class => get(LoggerInterface::class),

    EncryptionInterface::class => autowire(EncryptionService::class),
    EncryptionService::class => get(EncryptionInterface::class),

    // Boots Eloquent. Pages and scripts call $container->get('database')
    'database' => function (ContainerInterface $c) {
        require_once __DIR__ . '/../bootstrap/database.php';
        $capsule = initDatabase($c->get(ConfigInterface::class));

        // Apply the log level chosen in the admin settings, if any
        try {
            $level = \CiInbox\App\Models\SystemSetting::where('setting_key', 'logger.level')->value('setting_value');
            $logger = $c->get(LoggerInterface::class);
            if ($level && $logger instanceof LoggerService) {
                $logger->setLevel((string) $level);
            }
        } catch (\Throwable) {
            // Table missing (fresh install) or DB down: keep the .env level
        }

        return $capsule;
    },

    // ========== REPOSITORIES ==========

    Repositories\ThreadRepositoryInterface::class => get(Repositories\ThreadRepository::class),
    Repositories\EmailRepositoryInterface::class => autowire(Repositories\EloquentEmailRepository::class),
    Repositories\NoteRepositoryInterface::class => autowire(Repositories\EloquentNoteRepository::class),
    Repositories\LabelRepositoryInterface::class => get(Repositories\LabelRepository::class),
    Repositories\ImapAccountRepositoryInterface::class => get(Repositories\ImapAccountRepository::class),
    Repositories\SignatureRepositoryInterface::class => get(Repositories\SignatureRepository::class),
    Repositories\SystemSettingRepositoryInterface::class => get(Repositories\SystemSettingRepository::class),

    // ========== IMAP ==========

    // Pure PHP IMAP client (directorytree/imapengine), no ext-imap needed
    Imap\ImapClientInterface::class => autowire(Imap\ImapClient::class),
    Imap\Parser\EmailParserInterface::class => autowire(Imap\Parser\EmailParser::class)
        ->constructorParameter('logger', get(LoggerInterface::class)),
    Imap\Manager\ThreadManagerInterface::class => autowire(Imap\Manager\ThreadManager::class),

    Services\SystemSettingsService::class => fn (ContainerInterface $c) => new Services\SystemSettingsService(
        $c->get(Repositories\SystemSettingRepositoryInterface::class),
        $c->get(LoggerInterface::class),
        fn () => $c->get(Imap\ImapClientInterface::class),
        $c->get(Repositories\ImapAccountRepositoryInterface::class),
        $c->get(EncryptionInterface::class)
    ),

    // ========== SMTP ==========

    SmtpClientInterface::class => autowire(PHPMailerSmtpClient::class),

    // Global SMTP settings: admin settings (DB) first, then the config file
    'smtp.config' => function (ContainerInterface $c) {
        $dbConfig = $c->get(Services\SystemSettingsService::class)->getSmtpConfig();

        if (!empty($dbConfig['host'])) {
            // DB stores 'ssl' (bool), SmtpConfig expects 'encryption'
            $encryption = 'none';
            if (!empty($dbConfig['ssl'])) {
                $encryption = ((int) $dbConfig['port'] === 465) ? 'ssl' : 'tls';
            }
            return SmtpConfig::fromArray([
                'host' => $dbConfig['host'],
                'port' => $dbConfig['port'],
                'username' => $dbConfig['username'] ?? '',
                'password' => $dbConfig['password'] ?? '',
                'encryption' => $encryption,
                'from_email' => $dbConfig['from_email'],
                'from_name' => $dbConfig['from_name'],
            ]);
        }

        return SmtpConfig::fromArray(require __DIR__ . '/../modules/smtp/config/smtp.config.php');
    },
    SmtpConfig::class => get('smtp.config'),

    // ========== LABELS / WEBCRON ==========

    LabelManagerInterface::class => fn (ContainerInterface $c) => new LabelManager(
        $c->get(Repositories\LabelRepository::class),
        $c->get(LoggerInterface::class),
        require __DIR__ . '/../modules/label/config/label.config.php'
    ),

    // Also read directly by src/routes/webcron.php
    'webcron.config' => fn () => require __DIR__ . '/../modules/webcron/config/webcron.config.php',

    WebcronManagerInterface::class => autowire(WebcronManager::class)
        ->constructorParameter('config', get('webcron.config')),
    WebcronManager::class => get(WebcronManagerInterface::class),

    // ========== PUSH NOTIFICATIONS (PWA) ==========

    Services\WebPushService::class => function (ContainerInterface $c) {
        $appUrl = (string) $c->get(ConfigInterface::class)->get('APP_URL', '');
        $host = parse_url($appUrl, PHP_URL_HOST) ?: 'localhost';
        // VAPID subject must be an https URL or a mailto: address
        $subject = str_starts_with($appUrl, 'https://') ? $appUrl : 'mailto:admin@' . $host;

        return new Services\WebPushService(
            $c->get(Repositories\SystemSettingRepositoryInterface::class),
            $c->get(LoggerInterface::class),
            $subject
        );
    },
    Services\PushSenderInterface::class => get(Services\WebPushService::class),

    // ========== HEALTH ==========

    Services\SystemHealthService::class => function (ContainerInterface $c) {
        $healthService = new Services\SystemHealthService($c->get(LoggerInterface::class));

        // Only modules implementing ModuleHealthInterface can report health
        foreach ([LoggerInterface::class, ConfigInterface::class, EncryptionInterface::class] as $moduleId) {
            $module = $c->get($moduleId);
            if ($module instanceof \CiInbox\App\Interfaces\ModuleHealthInterface) {
                $healthService->registerModule($module);
            }
        }

        return $healthService;
    },

    // ========== THEME ==========

    ThemeServiceInterface::class => get(ThemeService::class),

    // ========== OPTIONAL DEPENDENCIES ==========
    // PHP-DI leaves optional (nullable, default null) constructor
    // parameters empty, so these have to be passed explicitly.

    Services\ThreadApiService::class => autowire()
        ->constructorParameter('webhookService', get(Services\WebhookService::class)),
    Services\ImapSyncService::class => autowire()
        ->constructorParameter('oauth', get(Services\MailOAuthService::class))
        ->constructorParameter('blockedSenders', get(Services\BlockedSenderService::class)),
    Services\MailboxSmtp::class => autowire()
        ->constructorParameter('oauth', get(Services\MailOAuthService::class)),
    Services\TeamMailboxService::class => fn (ContainerInterface $c) => new Services\TeamMailboxService(
        $c->get(EncryptionInterface::class),
        $c->get(LoggerInterface::class),
        fn () => $c->get(Imap\ImapClientInterface::class),
        $c->get(Services\MailOAuthService::class)
    ),
    Services\EmailSendService::class => autowire()
        ->constructorParameter('webhookService', get(Services\WebhookService::class))
        ->constructorParameter('mailboxSmtp', get(Services\MailboxSmtp::class))
        ->constructorParameter('sentFolder', get(Services\SentFolderService::class)),
    // Own IMAP connection (not the shared instance the import uses)
    Services\SentFolderService::class => fn (ContainerInterface $c) => new Services\SentFolderService(
        $c->get(Services\TeamMailboxService::class),
        fn () => new Imap\ImapClient($c->get(LoggerService::class)),
        $c->get(LoggerInterface::class)
    ),
    Services\CronMonitorService::class => autowire()
        ->constructorParameter('settingsRepository', get(Repositories\SystemSettingRepositoryInterface::class)),
    Services\OAuthAdminService::class => autowire()
        ->constructorParameter('settingsRepository', get(Repositories\SystemSettingRepositoryInterface::class)),
    Services\HealthAdminService::class => autowire()
        ->constructorParameter('config', get(ConfigInterface::class)),

    // ========== MIDDLEWARE ==========

    // API requests per minute per signed-in user (anonymous: per IP)
    RateLimitMiddleware::class => autowire()
        ->constructorParameter('maxRequests', max(1, (int) (\CiInbox\Core\Env::get('RATE_LIMIT_REQUESTS', '100') ?? 100)))
        ->constructorParameter('windowSeconds', 60),
];

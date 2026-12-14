<?php

declare(strict_types=1);

/**
 * API Routes
 *
 * Every route maps to a controller method ([Controller::class, 'method']).
 * Slim resolves the controller from the DI container (autowired).
 *
 * Middleware per group, outermost first:
 *   $user  = rate limit -> login required -> CSRF check on writes
 *   $admin = rate limit -> login required -> admin role -> CSRF check
 */

use Slim\App;
use Slim\Interfaces\RouteCollectorProxyInterface as Group;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use CiInbox\Core\Container;
use CiInbox\App\Middleware\AuthMiddleware;
use CiInbox\App\Middleware\AdminMiddleware;
use CiInbox\App\Middleware\MailboxAccessMiddleware;
use CiInbox\App\Middleware\RateLimitMiddleware;
use CiInbox\App\Middleware\CsrfMiddleware;

use CiInbox\App\Controllers\BackupController;
use CiInbox\App\Controllers\CronMonitorController;
use CiInbox\App\Controllers\DatabaseAdminController;
use CiInbox\App\Controllers\EmailController;
use CiInbox\App\Controllers\HealthAdminController;
use CiInbox\App\Controllers\ImapController;
use CiInbox\App\Controllers\LabelController;
use CiInbox\App\Controllers\LoggerAdminController;
use CiInbox\App\Controllers\OAuthAdminController;
use CiInbox\App\Controllers\OAuthController;
use CiInbox\App\Controllers\OnboardingController;
use CiInbox\App\Controllers\PersonalImapAccountController;
use CiInbox\App\Controllers\PushController;
use CiInbox\App\Controllers\BlockedSenderController;
use CiInbox\App\Controllers\HousekeepingController;
use CiInbox\App\Controllers\PresenceController;
use CiInbox\App\Controllers\ReplyTemplateController;
use CiInbox\App\Controllers\SignatureController;
use CiInbox\App\Controllers\SystemSettingsController;
use CiInbox\App\Controllers\SystemStatusController;
use CiInbox\App\Controllers\TeamMailboxController;
use CiInbox\App\Controllers\ThemeController;
use CiInbox\App\Controllers\ThreadController;
use CiInbox\App\Controllers\TwoFactorController;
use CiInbox\App\Controllers\UserController;
use CiInbox\App\Controllers\UserProfileController;
use CiInbox\App\Controllers\WebhookController;

return function (App $app) {
    $container = Container::getInstance();
    $auth = $container->get(AuthMiddleware::class);
    $adminOnly = $container->get(AdminMiddleware::class);
    $rateLimit = $container->get(RateLimitMiddleware::class);
    $csrf = $container->get(CsrfMiddleware::class);

    // Slim runs the middleware added last first
    $user = fn ($group) => $group->add($csrf)->add($auth)->add($rateLimit);
    $admin = fn ($group) => $group->add($csrf)->add($adminOnly)->add($auth)->add($rateLimit);
    // Thread/e-mail routes: additionally only threads of the user's team mailboxes
    $mailboxAccess = $container->get(MailboxAccessMiddleware::class);
    $mailbox = fn ($group) => $user($group->add($mailboxAccess));

    // Threads: bulk operations (before /api/threads so /bulk is not taken as an {id})
    $mailbox($app->group('/api/threads/bulk', function (Group $group) {
        $group->post('/update',                             [ThreadController::class, 'bulkUpdate']);
        $group->post('/delete',                             [ThreadController::class, 'bulkDelete']);
        $group->post('/assign',                             [ThreadController::class, 'bulkAssign']);
        $group->post('/status',                             [ThreadController::class, 'bulkSetStatus']);
        $group->post('/labels/add',                         [ThreadController::class, 'bulkAddLabel']);
        $group->post('/labels/remove',                      [ThreadController::class, 'bulkRemoveLabel']);
    }));

    // Threads, notes, assignment, reply/forward
    $mailbox($app->group('/api/threads', function (Group $group) {
        $group->post('',                                    [ThreadController::class, 'create']);
        $group->get('',                                     [ThreadController::class, 'list']);
        $group->get('/{id}',                                [ThreadController::class, 'get']);
        $group->get('/{id}/details',                        [ThreadController::class, 'getDetails']);
        $group->put('/{id}',                                [ThreadController::class, 'update']);
        $group->delete('/{id}',                             [ThreadController::class, 'delete']);
        $group->post('/{id}/notes',                         [ThreadController::class, 'addNote']);
        $group->put('/{id}/notes/{noteId}',                 [ThreadController::class, 'updateNote']);
        $group->delete('/{id}/notes/{noteId}',              [ThreadController::class, 'deleteNote']);
        $group->post('/{id}/mark-read',                     [ThreadController::class, 'markAsRead']);
        $group->post('/{id}/mark-unread',                   [ThreadController::class, 'markAsUnread']);
        $group->post('/{id}/assign',                        [ThreadController::class, 'assignUsers']);
        $group->post('/{id}/emails/{emailId}/assign',       [ThreadController::class, 'assignEmailToThread']);
        $group->post('/{id}/split',                         [ThreadController::class, 'splitThread']);
        $group->post('/{targetId}/merge',                   [ThreadController::class, 'mergeThreads']);
        $group->post('/{id}/reply',                         [EmailController::class, 'reply']);
        $group->post('/{id}/forward',                       [EmailController::class, 'forward']);
        $group->post('/{id}/presence',                      [PresenceController::class, 'ping']);
        $group->post('/{id}/block-sender',                  [BlockedSenderController::class, 'blockThreadSender']);
    }));

    // Single emails
    $mailbox($app->group('/api/emails', function (Group $group) {
        $group->post('/send',                               [EmailController::class, 'send']);
        $group->post('/{id}/read',                          [EmailController::class, 'markAsRead']);
        $group->post('/{id}/unread',                        [EmailController::class, 'markAsUnread']);
        $group->get('/{id}/attachments/{index}',            [EmailController::class, 'downloadAttachment']);
        $group->patch('/{emailId}/thread',                  [ThreadController::class, 'moveEmailToThread']);
    }));

    // Manual IMAP sync
    $user($app->group('/api/imap', function (Group $group) {
        $group->post('/accounts/{id}/sync',                 [ImapController::class, 'syncAccount']);
    }));

    // Labels
    $user($app->group('/api/labels', function (Group $group) {
        $group->get('/stats',                               [LabelController::class, 'stats']);
        $group->post('',                                    [LabelController::class, 'create']);
        $group->get('',                                     [LabelController::class, 'index']);
        $group->get('/{id}',                                [LabelController::class, 'show']);
        $group->put('/{id}',                                [LabelController::class, 'update']);
        $group->delete('/{id}',                             [LabelController::class, 'delete']);
    }));

    // User management (admin)
    $admin($app->group('/api/users', function (Group $group) {
        $group->get('',                                     [UserController::class, 'index']);
        $group->get('/{id}',                                [UserController::class, 'show']);
        $group->post('',                                    [UserController::class, 'create']);
        $group->put('/{id}',                                [UserController::class, 'update']);
        $group->delete('/{id}',                             [UserController::class, 'delete']);
        $group->post('/{id}/password',                      [UserController::class, 'changePassword']);
    }));

    // Personal IMAP accounts
    $user($app->group('/api/user/imap-accounts', function (Group $group) {
        $group->get('',                                     [PersonalImapAccountController::class, 'index']);
        $group->get('/{id}',                                [PersonalImapAccountController::class, 'show']);
        $group->post('',                                    [PersonalImapAccountController::class, 'create']);
        $group->put('/{id}',                                [PersonalImapAccountController::class, 'update']);
        $group->delete('/{id}',                             [PersonalImapAccountController::class, 'delete']);
        $group->post('/{id}/test-connection',               [PersonalImapAccountController::class, 'testConnection']);
    }));

    // Own profile
    $user($app->group('/api/user/profile', function (Group $group) {
        $group->get('',                                     [UserProfileController::class, 'getProfile']);
        $group->put('',                                     [UserProfileController::class, 'updateProfile']);
        $group->post('/avatar',                             [UserProfileController::class, 'uploadAvatar']);
        $group->delete('/avatar',                           [UserProfileController::class, 'deleteAvatar']);
        $group->post('/change-password',                    [UserProfileController::class, 'changePassword']);
    }));

    // Own theme preference
    $user($app->group('/api/user', function (Group $group) {
        $group->get('/theme',                               [ThemeController::class, 'get']);
        $group->post('/theme',                              [ThemeController::class, 'set']);
    }));

    // Two-factor authentication
    $user($app->group('/api/user/2fa', function (Group $group) {
        $group->get('/status',                              [TwoFactorController::class, 'status']);
        $group->post('/setup',                              [TwoFactorController::class, 'setup']);
        $group->post('/enable',                             [TwoFactorController::class, 'enable']);
        $group->post('/disable',                            [TwoFactorController::class, 'disable']);
        $group->post('/verify',                             [TwoFactorController::class, 'verify']);
        $group->post('/backup-codes/regenerate',            [TwoFactorController::class, 'regenerateBackupCodes']);
    }));

    // Guided tour progress
    $user($app->group('/api/user/onboarding', function (Group $group) {
        $group->post('/progress',                           [OnboardingController::class, 'saveProgress']);
        $group->get('/status',                              [OnboardingController::class, 'status']);
    }));

    // Status for admin cron/logger pages
    $admin($app->group('/api/system', function (Group $group) {
        $group->get('/health',                              [SystemStatusController::class, 'health']);
        $group->get('/cron-status',                         [SystemStatusController::class, 'cronStatus']);
        $group->get('/errors',                              [SystemStatusController::class, 'errors']);
    }));

    // Team mailboxes (admin): CRUD, user assignment, OAuth2 sign-in
    // Blocked senders ("digitales Hausrecht")
    $admin($app->group('/api/admin/blocked-senders', function (Group $group) {
        $group->get('',                                     [BlockedSenderController::class, 'index']);
        $group->post('',                                    [BlockedSenderController::class, 'store']);
        $group->delete('/{id}',                             [BlockedSenderController::class, 'delete']);
    }));

    // Reminders, auto-archive, retention (DSGVO)
    $admin($app->group('/api/admin/housekeeping', function (Group $group) {
        $group->get('',                                     [HousekeepingController::class, 'show']);
        $group->put('',                                     [HousekeepingController::class, 'update']);
        $group->post('/run',                                [HousekeepingController::class, 'run']);
    }));

    $admin($app->group('/api/admin/mailboxes', function (Group $group) {
        $group->get('',                                     [TeamMailboxController::class, 'index']);
        $group->post('',                                    [TeamMailboxController::class, 'store']);
        $group->put('/oauth-config',                        [TeamMailboxController::class, 'saveOAuthConfig']);
        $group->get('/oauth/callback',                      [TeamMailboxController::class, 'oauthCallback']);
        $group->put('/{id:[0-9]+}',                         [TeamMailboxController::class, 'update']);
        $group->delete('/{id:[0-9]+}',                      [TeamMailboxController::class, 'delete']);
        $group->post('/{id:[0-9]+}/test',                   [TeamMailboxController::class, 'test']);
        $group->get('/{id:[0-9]+}/oauth/start',             [TeamMailboxController::class, 'oauthStart']);
    }));

    // System settings: IMAP/SMTP
    $admin($app->group('/api/admin/settings', function (Group $group) {
        $group->get('/imap',                                [SystemSettingsController::class, 'getImapConfig']);
        $group->put('/imap',                                [SystemSettingsController::class, 'updateImapConfig']);
        $group->post('/imap/test',                          [SystemSettingsController::class, 'testImapConnection']);
        $group->post('/imap/autodiscover',                  [SystemSettingsController::class, 'autodiscoverImap']);
        $group->get('/smtp',                                [SystemSettingsController::class, 'getSmtpConfig']);
        $group->put('/smtp',                                [SystemSettingsController::class, 'updateSmtpConfig']);
        $group->post('/smtp/test',                          [SystemSettingsController::class, 'testSmtpConnection']);
        $group->post('/smtp/autodiscover',                  [SystemSettingsController::class, 'autodiscoverSmtp']);
        $group->get('',                                     [SystemSettingsController::class, 'getAllSettings']);
    }));

    // Cron monitor
    $admin($app->group('/api/admin/cron', function (Group $group) {
        $group->get('/status',                              [CronMonitorController::class, 'getStatus']);
        $group->get('/history',                             [CronMonitorController::class, 'getHistory']);
        $group->get('/statistics',                          [CronMonitorController::class, 'getStatistics']);
        $group->get('/webhook',                             [CronMonitorController::class, 'getWebhook']);
        $group->post('/webhook/regenerate',                 [CronMonitorController::class, 'regenerateWebhook']);
    }));

    // Database maintenance
    $admin($app->group('/api/admin/database', function (Group $group) {
        $group->get('/status',                              [DatabaseAdminController::class, 'getStatus']);
        $group->get('/tables',                              [DatabaseAdminController::class, 'getTables']);
        $group->post('/optimize',                           [DatabaseAdminController::class, 'optimize']);
        $group->post('/analyze',                            [DatabaseAdminController::class, 'analyze']);
        $group->get('/orphaned',                            [DatabaseAdminController::class, 'checkOrphaned']);
        $group->get('/migrations',                          [DatabaseAdminController::class, 'getMigrations']);
        $group->post('/migrations/run',                     [DatabaseAdminController::class, 'runMigrations']);
    }));

    // Logs
    $admin($app->group('/api/admin/logger', function (Group $group) {
        $group->get('/level',                               [LoggerAdminController::class, 'getLevel']);
        $group->put('/level',                               [LoggerAdminController::class, 'setLevel']);
        $group->get('/stream',                              [LoggerAdminController::class, 'getStream']);
        $group->get('/stats',                               [LoggerAdminController::class, 'getStats']);
        $group->post('/clear',                              [LoggerAdminController::class, 'clearLogs']);
        $group->post('/download',                           [LoggerAdminController::class, 'downloadLogs']);
    }));

    // OAuth / SSO
    $admin($app->group('/api/admin/oauth', function (Group $group) {
        $group->get('/config',                              [OAuthAdminController::class, 'getConfig']);
        $group->put('/config',                              [OAuthAdminController::class, 'updateConfig']);
        $group->put('/providers/{provider:[a-zA-Z_-]+}',    [OAuthAdminController::class, 'updateProvider']);
        $group->get('/stats',                               [OAuthAdminController::class, 'getStats']);
        $group->get('/users',                               [OAuthAdminController::class, 'getUsers']);
    }));

    // Backups
    $admin($app->group('/api/admin/backup', function (Group $group) {
        $group->post('/create',                             [BackupController::class, 'create']);
        $group->get('/list',                                [BackupController::class, 'list']);
        $group->get('/download/{filename}',                 [BackupController::class, 'download']);
        $group->delete('/delete/{filename}',                [BackupController::class, 'delete']);
        $group->post('/cleanup',                            [BackupController::class, 'cleanup']);
        $group->get('/schedule',                            [BackupController::class, 'getSchedule']);
        $group->put('/schedule',                            [BackupController::class, 'updateSchedule']);
        $group->get('/usage',                               [BackupController::class, 'usage']);
        $group->get('/storage',                             [BackupController::class, 'getStorage']);
        $group->put('/storage',                             [BackupController::class, 'updateStorage']);
        $group->post('/storage/test',                       [BackupController::class, 'testStorage']);
        $group->delete('/storage',                          [BackupController::class, 'deleteStorage']);
    }));

    // Health checks
    $admin($app->group('/api/admin/health', function (Group $group) {
        $group->get('/summary',                             [HealthAdminController::class, 'getSummary']);
        $group->get('/status',                              [HealthAdminController::class, 'getStatus']);
        $group->get('/schedule',                            [HealthAdminController::class, 'getSchedule']);
        $group->put('/schedule',                            [HealthAdminController::class, 'updateSchedule']);
        $group->post('/test/{testName}',                    [HealthAdminController::class, 'runTest']);
        $group->get('/reports',                             [HealthAdminController::class, 'getReports']);
        $group->post('/heal/{healType}',                    [HealthAdminController::class, 'selfHeal']);
        $group->get('/healing-log',                         [HealthAdminController::class, 'getHealingLog']);
        $group->delete('/healing-log',                      [HealthAdminController::class, 'clearHealingLog']);
        $group->get('/export',                              [HealthAdminController::class, 'exportReport']);
    }));

    // User statistics
    $admin($app->group('/api/admin/users', function (Group $group) {
        $group->get('/stats',                               [UserController::class, 'stats']);
    }));

    // Outgoing webhooks (admin)
    $admin($app->group('/api/webhooks', function (Group $group) {
        $group->post('',                                    [WebhookController::class, 'create']);
        $group->get('',                                     [WebhookController::class, 'index']);
        $group->get('/{id}',                                [WebhookController::class, 'show']);
        $group->put('/{id}',                                [WebhookController::class, 'update']);
        $group->delete('/{id}',                             [WebhookController::class, 'delete']);
        $group->get('/{id}/deliveries',                     [WebhookController::class, 'deliveries']);
        $group->post('/deliveries/{id}/retry',              [WebhookController::class, 'retry']);
    }));

    // Text templates (Textbausteine): team-wide and personal
    $user($app->group('/api/templates', function (Group $group) {
        $group->get('',                                     [ReplyTemplateController::class, 'index']);
        $group->post('',                                    [ReplyTemplateController::class, 'store']);
        $group->put('/{id}',                                [ReplyTemplateController::class, 'update']);
        $group->delete('/{id}',                             [ReplyTemplateController::class, 'delete']);
    }));

    // Personal signatures
    $user($app->group('/api/user/signatures', function (Group $group) {
        $group->get('/smtp-status',                         [SignatureController::class, 'getSmtpStatus']);
        $group->get('',                                     [SignatureController::class, 'getPersonalSignatures']);
        $group->post('',                                    [SignatureController::class, 'createPersonalSignature']);
        $group->get('/{id}',                                [SignatureController::class, 'getSignature']);
        $group->put('/{id}',                                [SignatureController::class, 'updateSignature']);
        $group->delete('/{id}',                             [SignatureController::class, 'deleteSignature']);
        $group->post('/{id}/set-default',                   [SignatureController::class, 'setAsDefault']);
    }));

    // Global signatures
    $admin($app->group('/api/admin/signatures', function (Group $group) {
        $group->get('',                                     [SignatureController::class, 'getGlobalSignatures']);
        $group->post('',                                    [SignatureController::class, 'createGlobalSignature']);
        $group->put('/{id}',                                [SignatureController::class, 'updateGlobalSignature']);
        $group->delete('/{id}',                             [SignatureController::class, 'deleteGlobalSignature']);
        $group->post('/{id}/set-default',                   [SignatureController::class, 'setGlobalAsDefault']);
    }));

    // OAuth / SSO
    $admin($app->group('/api/admin/oauth', function (Group $group) {
        $group->post('/providers',                          [OAuthController::class, 'createProvider']);
        $group->put('/providers/{id:[0-9]+}',               [OAuthController::class, 'updateProvider']);
        $group->delete('/providers/{id:[0-9]+}',            [OAuthController::class, 'deleteProvider']);
    }));

    // Web Push (PWA)
    $user($app->group('/api/push', function (Group $group) {
        $group->get('/public-key',                          [PushController::class, 'publicKey']);
        $group->post('/subscribe',                          [PushController::class, 'subscribe']);
        $group->post('/unsubscribe',                        [PushController::class, 'unsubscribe']);
        $group->post('/test',                               [PushController::class, 'test']);
    }));

    // OAuth login flow and provider list (public: used on the login page)
    $app->get('/api/oauth/providers', [OAuthController::class, 'listProviders']);
    $app->get('/oauth/authorize/{provider}', [OAuthController::class, 'authorize']);
    $app->get('/oauth/callback/{provider}', [OAuthController::class, 'callback']);

    // API index: lists all registered routes
    $app->get('/api', function (Request $request, Response $response) use ($app) {
        $endpoints = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            $endpoints[] = implode('|', $route->getMethods()) . ' ' . $route->getPattern();
        }
        sort($endpoints);
        $response->getBody()->write(json_encode([
            'name' => 'CI-Inbox API',
            'endpoints' => $endpoints,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return $response->withHeader('Content-Type', 'application/json');
    });
};

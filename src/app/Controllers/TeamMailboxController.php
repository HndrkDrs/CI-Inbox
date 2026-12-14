<?php

declare(strict_types=1);

namespace CiInbox\App\Controllers;

use CiInbox\App\Models\ImapAccount;
use CiInbox\App\Services\MailOAuthService;
use CiInbox\App\Services\TeamMailboxService;
use CiInbox\Core\Env;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * Admin > Team-Postfächer: CRUD, user assignment, connection test and
 * OAuth2 sign-in (Microsoft 365 / Google).
 */
class TeamMailboxController extends Controller
{
    public function __construct(
        private TeamMailboxService $mailboxes,
        private MailOAuthService $oauth,
        private LoggerInterface $logger
    ) {}

    /** GET /api/admin/mailboxes */
    public function index(Request $request, Response $response): Response
    {
        return $this->success($response, $this->mailboxes->list(), 200, [
            'oauth' => $this->oauth->getConfig(),
            'oauth_redirect_uri' => self::redirectUri($request),
        ]);
    }

    /** POST /api/admin/mailboxes */
    public function store(Request $request, Response $response): Response
    {
        try {
            return $this->success($response, $this->mailboxes->save(null, $this->body($request), (int) $this->userId($request)), 201);
        } catch (\InvalidArgumentException $e) {
            return $this->error($response, $e->getMessage(), 422);
        }
    }

    /** PUT /api/admin/mailboxes/{id} */
    public function update(Request $request, Response $response, array $args): Response
    {
        try {
            return $this->success($response, $this->mailboxes->save((int) $args['id'], $this->body($request), (int) $this->userId($request)));
        } catch (\InvalidArgumentException $e) {
            return $this->error($response, $e->getMessage(), 422);
        }
    }

    /** DELETE /api/admin/mailboxes/{id} */
    public function delete(Request $request, Response $response, array $args): Response
    {
        try {
            $this->mailboxes->delete((int) $args['id']);

            return $this->success($response);
        } catch (\InvalidArgumentException $e) {
            return $this->error($response, $e->getMessage(), 404);
        } catch (\RuntimeException $e) {
            return $this->error($response, $e->getMessage(), 409);
        }
    }

    /** POST /api/admin/mailboxes/{id}/test */
    public function test(Request $request, Response $response, array $args): Response
    {
        $result = $this->mailboxes->test((int) $args['id']);

        return $this->json($response, [
            'success' => $result['success'],
            'message' => $result['message'],
            'data' => $result['folders'] ?? [],
        ]);
    }

    /** PUT /api/admin/mailboxes/oauth-config */
    public function saveOAuthConfig(Request $request, Response $response): Response
    {
        try {
            return $this->success($response, $this->oauth->saveConfig($this->body($request)));
        } catch (\InvalidArgumentException $e) {
            return $this->error($response, $e->getMessage(), 422);
        }
    }

    /**
     * GET /api/admin/mailboxes/{id}/oauth/start
     * Redirects the admin to Microsoft/Google.
     */
    public function oauthStart(Request $request, Response $response, array $args): Response
    {
        $account = ImapAccount::where('id', (int) $args['id'])->where('is_shared', true)->first();
        if ($account === null || !$account->usesOAuth()) {
            return $this->backToAdmin($response, 'error', 'Postfach nutzt kein OAuth2');
        }
        try {
            $url = $this->oauth->authorizationUrl($account, self::redirectUri($request));
        } catch (\RuntimeException $e) {
            return $this->backToAdmin($response, 'error', $e->getMessage());
        }

        return $response->withHeader('Location', $url)->withStatus(302);
    }

    /**
     * GET /api/admin/mailboxes/oauth/callback
     * Microsoft/Google send the admin back here.
     */
    public function oauthCallback(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        if (!empty($query['error'])) {
            $message = (string) ($query['error_description'] ?? $query['error']);

            return $this->backToAdmin($response, 'error', 'Anmeldung abgebrochen: ' . mb_substr(strtok($message, "\r\n") ?: '', 0, 200));
        }

        try {
            $account = $this->oauth->handleCallback(
                (string) ($query['code'] ?? ''),
                (string) ($query['state'] ?? ''),
                self::redirectUri($request)
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Mail OAuth callback failed', ['error' => $e->getMessage()]);

            return $this->backToAdmin($response, 'error', $e->getMessage());
        }

        return $this->backToAdmin($response, 'connected', (string) $account->email);
    }

    /**
     * Redirect URI to register at Microsoft/Google: APP_URL if set,
     * otherwise the current host.
     */
    public static function redirectUri(Request $request): string
    {
        $base = rtrim((string) Env::get('APP_URL', ''), '/');
        if ($base === '') {
            $uri = $request->getUri();
            $base = $uri->getScheme() . '://' . $uri->getHost() . ($uri->getPort() ? ':' . $uri->getPort() : '');
        }

        return $base . '/api/admin/mailboxes/oauth/callback';
    }

    private function backToAdmin(Response $response, string $key, string $message): Response
    {
        return $response
            ->withHeader('Location', '/admin-settings.php?' . http_build_query(['oauth_' . $key => $message]) . '#imap')
            ->withStatus(302);
    }
}

<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

use CiInbox\App\Models\ImapAccount;
use CiInbox\App\Repositories\SystemSettingRepositoryInterface;
use CiInbox\Modules\Encryption\EncryptionInterface;
use Psr\Log\LoggerInterface;

/**
 * OAuth2 sign-in for team mailboxes at Microsoft 365 and Google
 * (IMAP and SMTP with XOAUTH2 instead of a password).
 *
 * Each installation registers its own app at Microsoft (Entra ID) or
 * Google Cloud and enters client id and secret in Admin > Team-Postfächer.
 * The admin then clicks "Verbinden" on a mailbox and signs in as that
 * mailbox once; the refresh token is stored encrypted on the mailbox.
 *
 * Settings (system_settings, secret encrypted):
 *   mail_oauth.microsoft.client_id / .client_secret / .tenant (default "common")
 *   mail_oauth.google.client_id / .client_secret
 */
class MailOAuthService
{
    public const PROVIDERS = [
        'microsoft' => [
            'authorize' => 'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/authorize',
            'token' => 'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token',
            'scope' => 'offline_access https://outlook.office.com/IMAP.AccessAsUser.All https://outlook.office.com/SMTP.Send',
            'extra' => ['prompt' => 'select_account'],
        ],
        'google' => [
            'authorize' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token' => 'https://oauth2.googleapis.com/token',
            'scope' => 'https://mail.google.com/',
            // offline + consent: Google only returns a refresh token then
            'extra' => ['access_type' => 'offline', 'prompt' => 'consent'],
        ],
    ];

    private const SESSION_KEY = 'mail_oauth_pending';

    /** @var \Closure(string, array<string, string>): array<string, mixed> */
    private \Closure $http;

    /**
     * @param (\Closure(string, array<string, string>): array<string, mixed>)|null $http
     *        POST form to URL, return decoded JSON (tests inject a fake)
     */
    public function __construct(
        private SystemSettingRepositoryInterface $settings,
        private EncryptionInterface $encryption,
        private LoggerInterface $logger,
        ?\Closure $http = null
    ) {
        $this->http = $http ?? self::curlPost(...);
    }

    /**
     * App registration per provider, secret never returned.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getConfig(): array
    {
        $result = [];
        foreach (array_keys(self::PROVIDERS) as $provider) {
            $result[$provider] = [
                'client_id' => (string) $this->settings->getValue("mail_oauth.{$provider}.client_id", ''),
                'has_secret' => (string) $this->settings->getValue("mail_oauth.{$provider}.client_secret", '') !== '',
                'configured' => $this->isConfigured($provider),
            ];
        }
        $result['microsoft']['tenant'] = $this->tenant();

        return $result;
    }

    /**
     * @param array<string, mixed> $data provider => [client_id, client_secret, tenant]
     */
    public function saveConfig(array $data): array
    {
        foreach (array_keys(self::PROVIDERS) as $provider) {
            if (!isset($data[$provider]) || !is_array($data[$provider])) {
                continue;
            }
            $values = $data[$provider];
            if (array_key_exists('client_id', $values)) {
                $this->settings->set("mail_oauth.{$provider}.client_id", trim((string) $values['client_id']));
            }
            if (!empty($values['client_secret'])) {
                $this->settings->set(
                    "mail_oauth.{$provider}.client_secret",
                    $this->encryption->encrypt(trim((string) $values['client_secret']))
                );
            }
            if ($provider === 'microsoft' && array_key_exists('tenant', $values)) {
                $tenant = trim((string) $values['tenant']) ?: 'common';
                if (!preg_match('/^[A-Za-z0-9.\-]+$/', $tenant)) {
                    throw new \InvalidArgumentException('Ungültige Tenant-ID');
                }
                $this->settings->set('mail_oauth.microsoft.tenant', $tenant);
            }
        }
        $this->logger->info('Mail OAuth app registration saved');

        return $this->getConfig();
    }

    public function isConfigured(string $provider): bool
    {
        return isset(self::PROVIDERS[$provider])
            && (string) $this->settings->getValue("mail_oauth.{$provider}.client_id", '') !== ''
            && (string) $this->settings->getValue("mail_oauth.{$provider}.client_secret", '') !== '';
    }

    /**
     * Start the sign-in for a mailbox: URL to redirect the admin to.
     * State and PKCE verifier are kept in the session.
     */
    public function authorizationUrl(ImapAccount $account, string $redirectUri): string
    {
        $provider = (string) $account->oauth_provider;
        if (!$this->isConfigured($provider)) {
            throw new \RuntimeException('Für diesen Anbieter sind Client-ID und Secret noch nicht eingetragen');
        }

        $state = bin2hex(random_bytes(16));
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $_SESSION[self::SESSION_KEY] = [
            'state' => $state,
            'verifier' => $verifier,
            'account_id' => (int) $account->id,
            'at' => time(),
        ];

        $params = [
            'client_id' => $this->clientId($provider),
            'response_type' => 'code',
            'redirect_uri' => $redirectUri,
            'scope' => self::PROVIDERS[$provider]['scope'],
            'state' => $state,
            'login_hint' => (string) $account->email,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ] + self::PROVIDERS[$provider]['extra'];

        return $this->url($provider, 'authorize') . '?' . http_build_query($params);
    }

    /**
     * Finish the sign-in: exchange the code and store the tokens.
     *
     * @return ImapAccount the connected mailbox
     */
    public function handleCallback(string $code, string $state, string $redirectUri): ImapAccount
    {
        $pending = $_SESSION[self::SESSION_KEY] ?? null;
        unset($_SESSION[self::SESSION_KEY]);
        if (!is_array($pending) || !hash_equals((string) $pending['state'], $state) || time() - (int) $pending['at'] > 900) {
            throw new \RuntimeException('Anmeldung abgelaufen oder ungültig. Bitte erneut verbinden.');
        }

        $account = ImapAccount::where('id', (int) $pending['account_id'])->where('is_shared', true)->first();
        if ($account === null) {
            throw new \RuntimeException('Postfach nicht gefunden');
        }
        $provider = (string) $account->oauth_provider;

        $tokens = $this->tokenRequest($provider, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => (string) $pending['verifier'],
            'scope' => self::PROVIDERS[$provider]['scope'],
        ]);
        if (empty($tokens['refresh_token'])) {
            throw new \RuntimeException('Der Anbieter hat keinen Refresh-Token geliefert (Berechtigung offline_access fehlt?)');
        }

        $this->storeTokens($account, $tokens);
        $account->last_error = null;
        $account->save();
        $this->logger->info('Team mailbox connected via OAuth2', ['id' => $account->id, 'provider' => $provider]);

        return $account;
    }

    /**
     * Valid access token for IMAP/SMTP, refreshed when it expires.
     */
    public function accessToken(ImapAccount $account): string
    {
        if (empty($account->oauth_refresh_token_encrypted)) {
            throw new \RuntimeException('Postfach ist noch nicht mit ' . $this->providerName((string) $account->oauth_provider) . ' verbunden');
        }

        $expires = $account->oauth_expires_at;
        if (!empty($account->oauth_access_token_encrypted) && $expires !== null && $expires->getTimestamp() > time() + 60) {
            return $this->encryption->decrypt((string) $account->oauth_access_token_encrypted);
        }

        $provider = (string) $account->oauth_provider;
        try {
            $tokens = $this->tokenRequest($provider, [
                'grant_type' => 'refresh_token',
                'refresh_token' => $this->encryption->decrypt((string) $account->oauth_refresh_token_encrypted),
                'scope' => self::PROVIDERS[$provider]['scope'] ?? '',
            ]);
        } catch (\RuntimeException $e) {
            $account->last_error = 'Anmeldung bei ' . $this->providerName($provider) . ' abgelaufen, bitte neu verbinden: ' . $e->getMessage();
            $account->save();
            throw $e;
        }

        $this->storeTokens($account, $tokens);
        $account->save();

        return (string) $tokens['access_token'];
    }

    public function providerName(string $provider): string
    {
        return $provider === 'google' ? 'Google' : 'Microsoft';
    }

    /**
     * @param array<string, mixed> $tokens
     */
    private function storeTokens(ImapAccount $account, array $tokens): void
    {
        if (empty($tokens['access_token'])) {
            throw new \RuntimeException('Der Anbieter hat keinen Access-Token geliefert');
        }
        $account->oauth_access_token_encrypted = $this->encryption->encrypt((string) $tokens['access_token']);
        $account->oauth_expires_at = \Carbon\Carbon::now()->addSeconds(max(60, (int) ($tokens['expires_in'] ?? 3600)));
        // Microsoft rotates refresh tokens, Google keeps the old one
        if (!empty($tokens['refresh_token'])) {
            $account->oauth_refresh_token_encrypted = $this->encryption->encrypt((string) $tokens['refresh_token']);
        }
    }

    /**
     * @param array<string, string> $params
     * @return array<string, mixed>
     */
    private function tokenRequest(string $provider, array $params): array
    {
        if (!$this->isConfigured($provider)) {
            throw new \RuntimeException('Client-ID und Secret für ' . $this->providerName($provider) . ' fehlen');
        }
        $params += [
            'client_id' => $this->clientId($provider),
            'client_secret' => $this->encryption->decrypt((string) $this->settings->getValue("mail_oauth.{$provider}.client_secret", '')),
        ];

        $response = ($this->http)($this->url($provider, 'token'), $params);
        if (isset($response['error'])) {
            $message = (string) ($response['error_description'] ?? $response['error']);
            $this->logger->warning('OAuth token request failed', ['provider' => $provider, 'error' => $response['error']]);
            throw new \RuntimeException(strtok($message, "\r\n") ?: 'Token-Anfrage fehlgeschlagen');
        }

        return $response;
    }

    private function clientId(string $provider): string
    {
        return (string) $this->settings->getValue("mail_oauth.{$provider}.client_id", '');
    }

    private function tenant(): string
    {
        return (string) $this->settings->getValue('mail_oauth.microsoft.tenant', '') ?: 'common';
    }

    private function url(string $provider, string $kind): string
    {
        return str_replace('{tenant}', rawurlencode($this->tenant()), self::PROVIDERS[$provider][$kind]);
    }

    /**
     * @param array<string, string> $form
     * @return array<string, mixed>
     */
    private static function curlPost(string $url, array $form): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($form),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
        ]);
        $body = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false || $body === '') {
            return ['error' => 'network', 'error_description' => 'Keine Antwort vom Anbieter: ' . $error];
        }
        $data = json_decode((string) $body, true);

        return is_array($data) ? $data : ['error' => 'invalid_response', 'error_description' => 'Ungültige Antwort vom Anbieter'];
    }
}

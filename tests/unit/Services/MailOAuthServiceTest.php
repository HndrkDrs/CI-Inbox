<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Models\ImapAccount;
use CiInbox\App\Services\MailboxSmtp;
use CiInbox\App\Services\MailOAuthService;
use CiInbox\Modules\Smtp\SmtpConfig;
use CiInbox\Tests\Unit\Support\FakeEncryption;
use CiInbox\Tests\Unit\Support\FakeSettings;
use CiInbox\Tests\Unit\Support\MigratedDatabase;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * OAuth2 for team mailboxes: authorize URL, callback, token refresh, SMTP.
 */
final class MailOAuthServiceTest extends TestCase
{
    use MigratedDatabase;

    private FakeSettings $settings;
    /** @var array<int, array{0: string, 1: array<string, string>}> */
    private array $requests = [];
    /** @var array<int, array<string, mixed>> */
    private array $responses = [];
    private MailOAuthService $oauth;
    private ImapAccount $mailbox;

    protected function setUp(): void
    {
        $this->migrateDatabase();
        $_SESSION = [];
        $this->settings = new FakeSettings();
        $this->settings->values = [
            'mail_oauth.microsoft.client_id' => 'app-id',
            'mail_oauth.microsoft.client_secret' => 'enc:app-secret',
            'mail_oauth.microsoft.tenant' => 'contoso.onmicrosoft.com',
        ];
        $this->oauth = new MailOAuthService(
            $this->settings,
            new FakeEncryption(),
            new NullLogger(),
            function (string $url, array $form): array {
                $this->requests[] = [$url, $form];
                return array_shift($this->responses) ?? ['error' => 'unexpected'];
            }
        );
        $this->mailbox = ImapAccount::find($this->makeMailbox('info@verein.de', [
            'auth_type' => 'oauth', 'oauth_provider' => 'microsoft', 'imap_password_encrypted' => '',
        ]));
    }

    public function testAuthorizationUrlUsesPkceStateAndLoginHint(): void
    {
        $url = $this->oauth->authorizationUrl($this->mailbox, 'https://inbox.example.org/cb');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        $this->assertStringStartsWith('https://login.microsoftonline.com/contoso.onmicrosoft.com/oauth2/v2.0/authorize?', $url);
        $this->assertSame('app-id', $q['client_id']);
        $this->assertSame('info@verein.de', $q['login_hint']);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertStringContainsString('IMAP.AccessAsUser.All', $q['scope']);
        $this->assertStringContainsString('SMTP.Send', $q['scope']);
        $this->assertSame($_SESSION['mail_oauth_pending']['state'], $q['state']);
    }

    public function testCallbackStoresEncryptedTokens(): void
    {
        $url = $this->oauth->authorizationUrl($this->mailbox, 'https://x/cb');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $verifier = $_SESSION['mail_oauth_pending']['verifier'];
        $this->responses[] = ['access_token' => 'AT1', 'refresh_token' => 'RT1', 'expires_in' => 3600];

        $account = $this->oauth->handleCallback('the-code', $q['state'], 'https://x/cb');

        [$tokenUrl, $form] = $this->requests[0];
        $this->assertStringEndsWith('/oauth2/v2.0/token', $tokenUrl);
        $this->assertSame('authorization_code', $form['grant_type']);
        $this->assertSame($verifier, $form['code_verifier']);
        $this->assertSame('app-secret', $form['client_secret']);
        $this->assertSame('enc:RT1', $account->fresh()->oauth_refresh_token_encrypted);
        $this->assertSame('AT1', $this->oauth->accessToken($account->fresh()));
        $this->assertCount(1, $this->requests, 'valid token is reused');
    }

    public function testCallbackWithWrongStateIsRejected(): void
    {
        $this->oauth->authorizationUrl($this->mailbox, 'https://x/cb');
        $this->expectException(\RuntimeException::class);
        $this->oauth->handleCallback('code', 'forged', 'https://x/cb');
    }

    public function testExpiredTokenIsRefreshedAndRotated(): void
    {
        $this->mailbox->fill([
            'oauth_refresh_token_encrypted' => 'enc:RT1',
            'oauth_access_token_encrypted' => 'enc:OLD',
            'oauth_expires_at' => Carbon::now()->subMinute(),
        ])->save();
        $this->responses[] = ['access_token' => 'AT2', 'refresh_token' => 'RT2', 'expires_in' => 3600];

        $this->assertSame('AT2', $this->oauth->accessToken($this->mailbox));
        $this->assertSame('refresh_token', $this->requests[0][1]['grant_type']);
        $this->assertSame('RT1', $this->requests[0][1]['refresh_token']);
        $this->assertSame('enc:RT2', $this->mailbox->fresh()->oauth_refresh_token_encrypted);
    }

    public function testRevokedRefreshTokenIsShownOnTheMailbox(): void
    {
        $this->mailbox->fill(['oauth_refresh_token_encrypted' => 'enc:RT1'])->save();
        $this->responses[] = ['error' => 'invalid_grant', 'error_description' => "AADSTS70008: expired\r\nTrace ID: 1"];

        try {
            $this->oauth->accessToken($this->mailbox);
            $this->fail('expected exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('AADSTS70008: expired', $e->getMessage());
        }
        $this->assertStringContainsString('neu verbinden', (string) $this->mailbox->fresh()->last_error);
    }

    public function testSmtpUsesProviderServerWithXoauth2(): void
    {
        $this->mailbox->fill([
            'name' => 'Info',
            'oauth_refresh_token_encrypted' => 'enc:RT1',
            'oauth_access_token_encrypted' => 'enc:AT1',
            'oauth_expires_at' => Carbon::now()->addHour(),
        ])->save();
        $global = new SmtpConfig('mail.host', 587, 'u', 'p', 'tls', 'noreply@verein.de', 'Verein');

        $config = (new MailboxSmtp($global, new FakeEncryption(), $this->oauth))->configFor((int) $this->mailbox->id);

        $this->assertSame('smtp.office365.com', $config->host);
        $this->assertSame('xoauth2', $config->authType);
        $this->assertSame('AT1', $config->password);
        $this->assertSame('info@verein.de', $config->fromEmail);
        $this->assertSame('Info', $config->fromName);
    }

    public function testPasswordMailboxWithoutOwnSmtpUsesGlobalServerAndOwnAddress(): void
    {
        $kasse = $this->makeMailbox('kasse@verein.de');
        $global = new SmtpConfig('mail.host', 587, 'u', 'p', 'tls', 'noreply@verein.de', 'Verein');
        $smtp = new MailboxSmtp($global, new FakeEncryption(), $this->oauth);

        $config = $smtp->configFor($kasse);
        $this->assertSame('mail.host', $config->host);
        $this->assertSame('kasse@verein.de', $config->fromEmail);
        $this->assertSame($global, $smtp->configFor(null));
    }
}

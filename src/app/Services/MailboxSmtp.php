<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

use CiInbox\App\Models\ImapAccount;
use CiInbox\Modules\Encryption\EncryptionInterface;
use CiInbox\Modules\Smtp\SmtpConfig;

/**
 * SMTP settings for sending from a team mailbox.
 *
 * - OAuth2 mailbox (Microsoft 365 / Google): the provider's SMTP server
 *   with XOAUTH2, From = mailbox address.
 * - Mailbox with its own SMTP server: that server, From = mailbox address.
 * - Otherwise the global SMTP settings (Admin > SMTP); From = the mailbox
 *   address if it is one, so replies come from the address the customer
 *   wrote to. (The global SMTP account must be allowed to send as that
 *   address, otherwise give the mailbox its own SMTP server.)
 * - No mailbox (personal account, none known): global settings unchanged.
 */
class MailboxSmtp
{
    public function __construct(
        private SmtpConfig $global,
        private EncryptionInterface $encryption,
        private ?MailOAuthService $oauth = null
    ) {}

    public function configFor(?int $accountId): SmtpConfig
    {
        $account = $accountId ? ImapAccount::find($accountId) : null;
        if ($account === null || !$account->is_shared) {
            return $this->global;
        }

        $fromEmail = str_contains((string) $account->email, '@') ? (string) $account->email : $this->global->fromEmail;
        $fromName = $account->name ? (string) $account->name : $this->global->fromName;

        if ($account->usesOAuth()) {
            // Microsoft 365 / Google: their SMTP server with the mailbox's token
            if ($this->oauth === null) {
                throw new \RuntimeException('OAuth2 not available');
            }
            $servers = TeamMailboxService::OAUTH_SERVERS[(string) $account->oauth_provider] ?? null;
            if ($servers === null) {
                throw new \RuntimeException('Unknown OAuth provider');
            }

            return new SmtpConfig(
                $servers['smtp_host'],
                $servers['smtp_port'],
                (string) $account->email,
                $this->oauth->accessToken($account),
                $servers['smtp_encryption'],
                (string) $account->email,
                $fromName,
                'xoauth2'
            );
        }

        if (!empty($account->smtp_host)) {
            $password = '';
            if (!empty($account->smtp_password_encrypted)) {
                $password = $this->encryption->decrypt((string) $account->smtp_password_encrypted);
            }

            return new SmtpConfig(
                (string) $account->smtp_host,
                (int) ($account->smtp_port ?: 587),
                (string) ($account->smtp_username ?? ''),
                $password,
                (string) ($account->smtp_encryption ?: 'tls'),
                $fromEmail,
                $fromName
            );
        }

        return new SmtpConfig(
            $this->global->host,
            $this->global->port,
            $this->global->username,
            $this->global->password,
            $this->global->encryption,
            $fromEmail,
            $fromName
        );
    }
}

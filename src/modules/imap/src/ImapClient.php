<?php

declare(strict_types=1);

namespace CiInbox\Modules\Imap;

use CiInbox\Core\Env;
use CiInbox\Modules\Imap\Exceptions\ImapException;
use CiInbox\Modules\Logger\LoggerService;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\MessageInterface as EngineMessage;
use DirectoryTree\ImapEngine\MessageQueryInterface;

/**
 * IMAP client on top of directorytree/imapengine (pure PHP, no ext-imap).
 *
 * ext-imap is no longer part of PHP core since 8.4 and missing on many
 * shared hosts, so the client speaks IMAP over a plain socket stream.
 *
 * Encryption: port 993 (or $ssl with any other port where STARTTLS is not
 * offered) uses implicit TLS, other ports with $ssl use STARTTLS, $ssl=false
 * connects unencrypted. Certificates are validated unless the account
 * says otherwise or IMAP_VALIDATE_CERT=false is set in .env.
 */
class ImapClient implements ImapClientInterface
{
    private ?Mailbox $mailbox = null;

    private ?FolderInterface $folder = null;

    private ?string $lastError = null;

    public function __construct(
        private LoggerService $logger
    ) {}

    public function connect(
        string $host,
        int $port,
        string $username,
        string $password,
        bool $ssl = true,
        bool $validateCert = true,
        string $authentication = 'plain'
    ): bool {
        $this->disconnect();

        $encryption = self::encryptionFor($port, $ssl);
        // IMAP_VALIDATE_CERT=false in .env switches validation off globally
        $validateCert = $validateCert && self::validateCertificates();

        $this->logger->info('Connecting to IMAP server', [
            'host' => $host,
            'port' => $port,
            'encryption' => $encryption,
            'validate_cert' => $validateCert,
        ]);

        $mailbox = new Mailbox([
            'host' => $host,
            'port' => $port,
            'username' => $username,
            'password' => $password,
            'encryption' => $encryption,
            'validate_cert' => $validateCert,
            'authentication' => $authentication === 'oauth' ? 'oauth' : 'plain',
            'timeout' => (int) (Env::get('IMAP_TIMEOUT', '30') ?? 30),
        ]);

        try {
            $mailbox->connect();
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            $this->logger->error('IMAP connection failed', [
                'host' => $host,
                'port' => $port,
                'encryption' => $encryption,
                'error' => $e->getMessage(),
            ]);

            throw ImapException::connectionFailed($host, $port, self::explain($e, $validateCert));
        }

        $this->mailbox = $mailbox;
        $this->lastError = null;
        $this->logger->info('IMAP connection established', ['host' => $host, 'port' => $port]);

        return true;
    }

    /**
     * Encryption mode for ImapEngine: ssl = implicit TLS, starttls, or tcp.
     */
    public static function encryptionFor(int $port, bool $ssl): string
    {
        if (!$ssl) {
            return 'tcp';
        }

        return $port === 143 ? 'starttls' : 'ssl';
    }

    public static function validateCertificates(): bool
    {
        $value = strtolower(trim((string) Env::get('IMAP_VALIDATE_CERT', 'true')));

        return !in_array($value, ['0', 'false', 'no', 'off'], true);
    }

    private static function explain(\Throwable $e, bool $validateCert): string
    {
        $message = $e->getMessage();
        if ($validateCert && preg_match('/certificate|ssl|tls|crypto/i', $message)) {
            $message .= ' (Zertifikat ungültig? Für selbstsignierte Server IMAP_VALIDATE_CERT=false in .env setzen.)';
        }

        return $message;
    }

    public function disconnect(): void
    {
        if ($this->mailbox !== null) {
            try {
                $this->mailbox->disconnect();
            } catch (\Throwable $e) {
                $this->logger->debug('IMAP disconnect failed', ['error' => $e->getMessage()]);
            }
        }

        $this->mailbox = null;
        $this->folder = null;
    }

    public function isConnected(): bool
    {
        return $this->mailbox !== null && $this->mailbox->connected();
    }

    public function getFolders(): array
    {
        $mailbox = $this->mailbox();

        try {
            return $mailbox->folders()->get()
                ->map(fn (FolderInterface $folder) => $folder->path())
                ->values()
                ->all();
        } catch (\Throwable $e) {
            throw $this->fail('getFolders', $e);
        }
    }

    /** Usual names of the sent folder, checked when no folder is flagged \Sent */
    private const SENT_NAMES = ['Sent', 'Gesendet', 'Sent Items', 'Sent Messages', 'Gesendete Elemente', 'Gesendete Objekte', 'INBOX.Sent', 'INBOX/Sent', 'INBOX.Gesendet'];

    public function findSentFolder(): ?string
    {
        $mailbox = $this->mailbox();

        try {
            $folders = $mailbox->folders()->get()->all();
        } catch (\Throwable $e) {
            throw $this->fail('findSentFolder', $e);
        }

        foreach ($folders as $folder) {
            foreach ($folder->flags() as $flag) {
                if (strcasecmp((string) $flag, '\\Sent') === 0) {
                    return $folder->path();
                }
            }
        }

        $byName = [];
        foreach ($folders as $folder) {
            $byName[mb_strtolower($folder->path())] = $folder->path();
        }
        foreach (self::SENT_NAMES as $name) {
            if (isset($byName[mb_strtolower($name)])) {
                return $byName[mb_strtolower($name)];
            }
        }

        return null;
    }

    public function appendMessage(string $folder, string $rawMessage, array $flags = ['\\Seen']): bool
    {
        $mailbox = $this->mailbox();

        try {
            $target = $mailbox->folders()->find($folder);
            if ($target === null) {
                throw ImapException::folderNotFound($folder);
            }
            $target->messages()->append($rawMessage, $flags);
        } catch (ImapException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw $this->fail('appendMessage', $e);
        }

        $this->logger->debug('Message appended', ['folder' => $folder, 'bytes' => strlen($rawMessage)]);

        return true;
    }

    public function selectFolder(string $folder): void
    {
        $mailbox = $this->mailbox();

        try {
            $found = strcasecmp($folder, 'INBOX') === 0
                ? $mailbox->inbox()
                : $mailbox->folders()->find($folder);
        } catch (\Throwable $e) {
            throw $this->fail('selectFolder', $e);
        }

        if ($found === null) {
            throw ImapException::folderNotFound($folder);
        }

        try {
            $found->select(true);
        } catch (\Throwable $e) {
            throw ImapException::folderNotFound($folder);
        }

        $this->folder = $found;
        $this->logger->debug('Folder selected', ['folder' => $found->path()]);
    }

    public function getCurrentFolder(): ?string
    {
        return $this->folder?->path();
    }

    public function getMessageCount(): int
    {
        try {
            return $this->folder()->messages()->count();
        } catch (\Throwable $e) {
            throw $this->fail('getMessageCount', $e);
        }
    }

    public function getMessages(int $limit = 100, bool $unreadOnly = false): array
    {
        $query = $this->query();
        if ($unreadOnly) {
            $query->unseen();
        }

        try {
            $uids = $query->uids()->all();
        } catch (\Throwable $e) {
            throw $this->fail('getMessages', $e);
        }

        rsort($uids);

        return $this->getMessagesByUids(array_slice($uids, 0, max(0, $limit)));
    }

    public function getMessagesByUids(array $uids): array
    {
        $uids = array_values(array_unique(array_map('intval', $uids)));
        if ($uids === []) {
            return [];
        }

        try {
            $query = $this->query();
            $query->uid($uids);
            $messages = $query->get();
        } catch (\Throwable $e) {
            throw $this->fail('getMessagesByUids', $e);
        }

        $byUid = [];
        foreach ($messages as $message) {
            /** @var EngineMessage $message */
            $byUid[$message->uid()] = new ImapMessage($message);
        }

        // Keep the caller's order
        $result = [];
        foreach ($uids as $uid) {
            if (isset($byUid[$uid])) {
                $result[] = $byUid[$uid];
            }
        }

        return $result;
    }

    public function getMessage(string $uid): ImapMessageInterface
    {
        try {
            $message = $this->query()->find((int) $uid);
        } catch (\Throwable $e) {
            throw $this->fail('getMessage', $e);
        }

        if ($message === null) {
            throw ImapException::messageNotFound($uid);
        }

        return new ImapMessage($message);
    }

    public function moveMessage(string $uid, string $targetFolder): bool
    {
        return $this->attempt('moveMessage', function () use ($uid, $targetFolder) {
            $message = $this->folder()->messages()->find((int) $uid);
            if (!$message instanceof \DirectoryTree\ImapEngine\Message) {
                throw ImapException::messageNotFound($uid);
            }
            $message->move($targetFolder, true);
        });
    }

    public function deleteMessage(string $uid): bool
    {
        return $this->attempt('deleteMessage', function () use ($uid) {
            $this->folder()->messages()->destroy((int) $uid, true);
        });
    }

    public function markAsRead(string $uid): bool
    {
        return $this->store($uid, '\\Seen', '+');
    }

    public function markAsUnread(string $uid): bool
    {
        return $this->store($uid, '\\Seen', '-');
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Supported criteria (space separated, combined with AND):
     * ALL, SEEN, UNSEEN, FLAGGED, UNFLAGGED, ANSWERED, UNANSWERED,
     * KEYWORD <atom>, UNKEYWORD <atom>.
     */
    public function search(string $criteria): array
    {
        $query = $this->query();
        $tokens = preg_split('/\s+/', trim($criteria)) ?: [];

        for ($i = 0; $i < count($tokens); $i++) {
            $token = strtoupper($tokens[$i]);
            match ($token) {
                '', 'ALL' => null,
                'SEEN' => $query->seen(),
                'UNSEEN' => $query->unseen(),
                'FLAGGED' => $query->flagged(),
                'UNFLAGGED' => $query->unflagged(),
                'ANSWERED' => $query->answered(),
                'UNANSWERED' => $query->unanswered(),
                'KEYWORD' => $query->keyword($tokens[++$i] ?? ''),
                'UNKEYWORD' => $query->unkeyword($tokens[++$i] ?? ''),
                default => throw new \InvalidArgumentException("Unsupported IMAP search criterion: {$tokens[$i]}"),
            };
        }

        try {
            $uids = $query->uids()->all();
        } catch (\Throwable $e) {
            throw $this->fail('search', $e);
        }

        sort($uids);

        return array_map('strval', $uids);
    }

    public function addKeyword(string $uid, string $keyword): bool
    {
        return $this->store($uid, $keyword, '+');
    }

    public function addKeywordToMany(array $uids, string $keyword): bool
    {
        $uids = array_values(array_map('intval', $uids));
        if ($uids === []) {
            return true;
        }

        return $this->attempt('addKeyword', function () use ($uids, $keyword) {
            $this->folder();
            $this->mailbox()->connection()->store($keyword, $uids, mode: '+');
        });
    }

    public function removeKeyword(string $uid, string $keyword): bool
    {
        return $this->store($uid, $keyword, '-');
    }

    public function getKeywords(string $uid): array
    {
        try {
            $message = $this->folder()->messages()->withFlags()->find((int) $uid);
        } catch (\Throwable $e) {
            throw $this->fail('getKeywords', $e);
        }

        if ($message === null) {
            throw ImapException::messageNotFound($uid);
        }

        return array_values(array_filter(
            $message->flags(),
            fn (string $flag) => !str_starts_with($flag, '\\')
        ));
    }

    /**
     * Query on the selected folder that fetches everything the import needs.
     * Messages are read with BODY.PEEK, so they stay unread on the server.
     */
    private function query(): MessageQueryInterface
    {
        return $this->folder()->messages()
            ->withHeaders()
            ->withBody()
            ->withFlags()
            ->withSize()
            ->leaveUnread();
    }

    private function store(string $uid, string $flag, string $mode): bool
    {
        return $this->attempt('store', function () use ($uid, $flag, $mode) {
            $this->folder();
            $this->mailbox()->connection()->store($flag, (int) $uid, mode: $mode);
        });
    }

    /**
     * Run a write operation, logging failures instead of throwing.
     */
    private function attempt(string $operation, callable $callback): bool
    {
        try {
            $callback();

            return true;
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            $this->logger->warning('IMAP operation failed', [
                'operation' => $operation,
                'folder' => $this->folder?->path(),
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function fail(string $operation, \Throwable $e): ImapException
    {
        $this->lastError = $e->getMessage();
        $this->logger->error('IMAP operation failed', [
            'operation' => $operation,
            'folder' => $this->folder?->path(),
            'error' => $e->getMessage(),
        ]);

        return ImapException::operationFailed($operation, $e->getMessage());
    }

    private function mailbox(): Mailbox
    {
        if ($this->mailbox === null) {
            throw ImapException::notConnected();
        }

        return $this->mailbox;
    }

    private function folder(): FolderInterface
    {
        $this->mailbox();
        if ($this->folder === null) {
            throw ImapException::noFolderSelected();
        }

        // Re-select if another call (e.g. getFolders) changed the selection
        $this->folder->select();

        return $this->folder;
    }

    public function __destruct()
    {
        $this->disconnect();
    }
}

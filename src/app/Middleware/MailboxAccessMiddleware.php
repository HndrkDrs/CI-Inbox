<?php

declare(strict_types=1);

namespace CiInbox\App\Middleware;

use CiInbox\App\Services\MailboxAccess;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Response as SlimResponse;
use Slim\Routing\RouteContext;

/**
 * Blocks access to threads and e-mails of team mailboxes the user is not
 * assigned to (see MailboxAccess). Runs after AuthMiddleware.
 *
 * Checks route arguments (thread ids: id, targetId; e-mail ids: emailId,
 * and id under /api/emails) and the thread ids in request bodies
 * (thread_ids, email_ids, source_thread_id, new_thread_id, imap_account_id).
 * Unknown ids pass, so the controller can answer 404 as before.
 */
class MailboxAccessMiddleware implements MiddlewareInterface
{
    public function __construct(
        private MailboxAccess $access,
        private LoggerInterface $logger
    ) {}

    public function process(Request $request, RequestHandlerInterface $handler): Response
    {
        $userId = (int) $request->getAttribute('user_id', 0);
        $role = (string) $request->getAttribute('user_role', 'user');
        if ($role === 'admin' || $userId === 0) {
            return $handler->handle($request);
        }

        $route = RouteContext::fromRequest($request)->getRoute();
        $args = $route?->getArguments() ?? [];
        $emailsGroup = str_starts_with($request->getUri()->getPath(), '/api/emails');

        $threadIds = [];
        $emailIds = [];
        if ($emailsGroup) {
            foreach (['id', 'emailId'] as $key) {
                if (isset($args[$key]) && ctype_digit((string) $args[$key])) {
                    $emailIds[] = (int) $args[$key];
                }
            }
        } else {
            foreach (['id', 'targetId'] as $key) {
                if (isset($args[$key]) && ctype_digit((string) $args[$key])) {
                    $threadIds[] = (int) $args[$key];
                }
            }
            if (isset($args['emailId']) && ctype_digit((string) $args['emailId'])) {
                $emailIds[] = (int) $args['emailId'];
            }
        }

        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = json_decode((string) $request->getBody(), true);
            $request->getBody()->rewind();
        }
        // Multipart (mail with attachments): fields are JSON in "payload"
        if (is_array($body) && isset($body['payload']) && is_string($body['payload'])) {
            $body = json_decode($body['payload'], true);
        }
        $mailboxIds = [];
        if (is_array($body)) {
            foreach ((array) ($body['thread_ids'] ?? []) as $id) {
                $threadIds[] = (int) $id;
            }
            foreach ((array) ($body['email_ids'] ?? []) as $id) {
                $emailIds[] = (int) $id;
            }
            foreach (['source_thread_id', 'new_thread_id', 'thread_id'] as $key) {
                if (!empty($body[$key])) {
                    $threadIds[] = (int) $body[$key];
                }
            }
            if (!empty($body['imap_account_id'])) {
                $mailboxIds[] = (int) $body['imap_account_id'];
            }
        }

        $allowed = true;
        foreach ($threadIds as $id) {
            $allowed = $allowed && $this->access->canSeeThread($userId, $role, $id);
        }
        foreach ($emailIds as $id) {
            $allowed = $allowed && $this->access->canSeeEmail($userId, $role, $id);
        }
        foreach ($mailboxIds as $id) {
            // Personal accounts are checked by EmailSendService
            $isTeamMailbox = \CiInbox\App\Models\ImapAccount::where('id', $id)->where('is_shared', true)->exists();
            $allowed = $allowed && (!$isTeamMailbox || $this->access->canSeeMailbox($userId, $role, $id));
        }

        if (!$allowed) {
            $this->logger->warning('Mailbox access denied', [
                'user_id' => $userId,
                'path' => $request->getUri()->getPath(),
            ]);
            $response = new SlimResponse();
            $response->getBody()->write((string) json_encode([
                'success' => false,
                'error' => 'Not found',
            ]));

            // 404 instead of 403: do not confirm that the thread exists
            return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
        }

        return $handler->handle($request);
    }
}

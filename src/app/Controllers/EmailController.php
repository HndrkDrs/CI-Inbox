<?php

declare(strict_types=1);

namespace CiInbox\App\Controllers;

use CiInbox\App\Services\AttachmentStorage;
use CiInbox\App\Services\EmailSendService;
use Psr\Log\LoggerInterface;
use CiInbox\App\Repositories\EmailRepositoryInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Email Send API Controller
 */
class EmailController extends Controller
{
    public function __construct(
        private EmailSendService $emailSendService,
        private LoggerInterface $logger,
        private EmailRepositoryInterface $emailRepository,
        private AttachmentStorage $attachmentStorage
    ) {}

    /** Raster images that may be shown inline (never SVG: it can carry script) */
    public const INLINE_IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/jpg', 'image/gif', 'image/webp'];

    /**
     * Download an attachment of an imported email
     * GET /api/emails/{id}/attachments/{index}[?inline=1]
     *
     * Sent as download, so an HTML or SVG attachment cannot run script in
     * the app's origin. ?inline=1 (embedded images in the mail body) only
     * for raster image types, with their own Content-Type.
     */
    public function downloadAttachment(Request $request, Response $response, array $args): Response
    {
        $emailId = (int) $args['id'];
        $index = (int) $args['index'];

        $email = $this->emailRepository->findById($emailId);
        $meta = $email ? ((array) $email->attachment_metadata)[$index] ?? null : null;
        $path = is_array($meta) ? $this->attachmentStorage->path($emailId, $index) : null;

        if ($path === null) {
            return $this->json($response, ['success' => false, 'error' => 'Attachment not found'], 404);
        }

        $filename = (string) ($meta['filename'] ?? 'attachment');
        $ascii = preg_replace('/[^A-Za-z0-9._ -]/u', '_', $filename) ?: 'attachment';

        $response->getBody()->write((string) file_get_contents($path));

        $mime = strtolower((string) ($meta['mime_type'] ?? ''));
        if (($request->getQueryParams()['inline'] ?? '') === '1' && in_array($mime, self::INLINE_IMAGE_TYPES, true)) {
            return $response
                ->withHeader('Content-Type', $mime)
                ->withHeader('Content-Disposition', 'inline')
                ->withHeader('Content-Length', (string) filesize($path))
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('Content-Security-Policy', "default-src 'none'")
                ->withHeader('Cache-Control', 'private, max-age=3600');
        }

        return $response
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Disposition', sprintf(
                'attachment; filename="%s"; filename*=UTF-8\'\'%s',
                $ascii,
                rawurlencode($filename)
            ))
            ->withHeader('Content-Length', (string) filesize($path))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * Body as JSON or multipart (fields in "payload" as JSON, files in
     * "attachments[]"); the uploaded files are accepted into $files.
     *
     * @return array<string, mixed>
     */
    private function payload(Request $request, ?\CiInbox\App\Services\OutgoingAttachments $files = null): array
    {
        $data = $this->body($request);
        if (isset($data['payload']) && is_string($data['payload'])) {
            $decoded = json_decode($data['payload'], true);
            $data = is_array($decoded) ? $decoded : [];
        }
        // Attachments only as uploads, never as server paths from the body
        unset($data['attachments']);

        if ($files !== null) {
            $files->accept($request->getUploadedFiles()['attachments'] ?? []);
        }

        return $data;
    }

    private function newAttachments(): \CiInbox\App\Services\OutgoingAttachments
    {
        return new \CiInbox\App\Services\OutgoingAttachments($this->attachmentStorage);
    }

    /**
     * Send new email
     * POST /api/emails/send
     */
    public function send(Request $request, Response $response): Response
    {
        $files = $this->newAttachments();
        try {
            $data = $this->payload($request, $files);

            // Validation
            if (empty($data['subject'])) {
                return $this->json($response, [
                    'error' => 'Subject is required'
                ], 400);
            }

            if (empty($data['to'])) {
                return $this->json($response, [
                    'error' => 'Recipients required'
                ], 400);
            }

            if (empty($data['body_text']) && empty($data['body_html'])) {
                return $this->json($response, [
                    'error' => 'Body is required'
                ], 400);
            }

            $userId = $request->getAttribute('user_id');
            $userId = $userId !== null ? (int) $userId : null;
            $data['user_id'] = $userId; // never trust a user_id from the body
            $data['imap_account_id'] = $this->emailSendService->resolveSendAccountId(
                isset($data['imap_account_id']) ? (int) $data['imap_account_id'] : null,
                $userId
            );

            $email = $this->emailSendService->sendEmail($data, $files);

            $this->logger->info('Email send service completed', [
                'email_id' => $email->id,
                'thread_id' => $email->thread_id
            ]);

            return $this->json($response, [
                'success' => true,
                'email' => $email->toArray()
            ], 201);

        } catch (\InvalidArgumentException $e) {
            // Attachment too large etc.: message for the user
            return $this->json($response, ['success' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to send email', [
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]);
            return $this->json($response, [
                'error' => $e->getMessage()
            ], 500);
        } finally {
            $files->cleanup();
        }
    }

    /**
     * Reply to thread
     * POST /api/threads/{id}/reply
     */
    public function reply(Request $request, Response $response, array $args): Response
    {
        $files = $this->newAttachments();
        try {
            $threadId = (int)$args['id'];
            $data = $this->payload($request, $files);

            // Validation
            if (empty($data['body'])) {
                return $this->json($response, [
                    'error' => 'Body is required'
                ], 400);
            }

            $imapAccountId = $this->emailSendService->resolveImapAccountId(
                $threadId,
                isset($data['imap_account_id']) ? (int) $data['imap_account_id'] : null,
                $request->getAttribute('user_id') !== null ? (int) $request->getAttribute('user_id') : null
            );

            $email = $this->emailSendService->replyToThread(
                $threadId,
                $data['body'],
                $imapAccountId,
                $files
            );

            return $this->json($response, [
                'success' => true,
                'email' => $email->toArray()
            ], 201);

        } catch (\InvalidArgumentException $e) {
            // Attachment too large etc.: message for the user
            return $this->json($response, ['success' => false, 'error' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            $this->logger->error('Failed to reply to thread', [
                'error' => $e->getMessage(),
                'thread_id' => $args['id'] ?? null
            ]);
            return $this->json($response, [
                'error' => $e->getMessage()
            ], 500);
        } finally {
            $files->cleanup();
        }
    }

    /**
     * Forward thread
     * POST /api/threads/{id}/forward
     */
    public function forward(Request $request, Response $response, array $args): Response
    {
        $files = $this->newAttachments();
        try {
            $threadId = (int)$args['id'];
            $data = $this->payload($request, $files);

            // Validation
            if (empty($data['recipients'])) {
                return $this->json($response, [
                    'error' => 'Recipients required'
                ], 400);
            }

            $imapAccountId = $this->emailSendService->resolveImapAccountId(
                $threadId,
                isset($data['imap_account_id']) ? (int) $data['imap_account_id'] : null,
                $request->getAttribute('user_id') !== null ? (int) $request->getAttribute('user_id') : null
            );

            $email = $this->emailSendService->forwardThread(
                $threadId,
                $data['recipients'],
                $data['note'] ?? null,
                $imapAccountId,
                $files
            );

            return $this->json($response, [
                'success' => true,
                'email' => $email->toArray()
            ], 201);

        } catch (\InvalidArgumentException $e) {
            // Attachment too large etc.: message for the user
            return $this->json($response, ['success' => false, 'error' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            $this->logger->error('Failed to forward thread', [
                'error' => $e->getMessage(),
                'thread_id' => $args['id'] ?? null
            ]);
            return $this->json($response, [
                'error' => $e->getMessage()
            ], 500);
        } finally {
            $files->cleanup();
        }
    }

    /**
     * Mark email as read
     * POST /api/emails/{id}/read
     */
    public function markAsRead(Request $request, Response $response, array $args): Response
    {
        try {
            $emailId = (int)$args['id'];
            
            $email = $this->emailRepository->findById($emailId);
            
            if (!$email) {
                return $this->json($response, [
                    'error' => 'Email not found'
                ], 404);
            }
            
            // Update is_read flag
            $email->is_read = true;
            $email->save();
            
            $this->logger->info('Email marked as read', ['email_id' => $emailId]);
            
            return $this->json($response, [
                'success' => true,
                'email' => $email->toArray()
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('Failed to mark email as read', [
                'error' => $e->getMessage(),
                'email_id' => $args['id'] ?? null
            ]);
            return $this->json($response, [
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Mark email as unread
     * POST /api/emails/{id}/unread
     */
    public function markAsUnread(Request $request, Response $response, array $args): Response
    {
        try {
            $emailId = (int)$args['id'];
            
            $email = $this->emailRepository->findById($emailId);
            
            if (!$email) {
                return $this->json($response, [
                    'error' => 'Email not found'
                ], 404);
            }
            
            // Update is_read flag
            $email->is_read = false;
            $email->save();
            
            $this->logger->info('Email marked as unread', ['email_id' => $emailId]);
            
            return $this->json($response, [
                'success' => true,
                'email' => $email->toArray()
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('Failed to mark email as unread', [
                'error' => $e->getMessage(),
                'email_id' => $args['id'] ?? null
            ]);
            return $this->json($response, [
                'error' => $e->getMessage()
            ], 500);
        }
    }

}

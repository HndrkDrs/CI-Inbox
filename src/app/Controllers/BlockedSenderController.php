<?php

declare(strict_types=1);

namespace CiInbox\App\Controllers;

use CiInbox\App\Services\BlockedSenderService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Blocked senders ("digitales Hausrecht").
 *
 * POST /api/threads/{id}/block-sender {scope: address|domain, reason?}  every user
 * GET|POST /api/admin/blocked-senders, DELETE /api/admin/blocked-senders/{id}  admins
 */
class BlockedSenderController extends Controller
{
    public function __construct(private BlockedSenderService $blocked)
    {
    }

    public function blockThreadSender(Request $request, Response $response, array $args): Response
    {
        $body = $this->body($request);
        try {
            $pattern = $this->blocked->blockThreadSender(
                (int) $args['id'],
                ($body['scope'] ?? 'address') === 'domain' ? 'domain' : 'address',
                isset($body['reason']) ? (string) $body['reason'] : null,
                $this->userId($request)
            );
        } catch (\InvalidArgumentException $e) {
            return $this->error($response, $e->getMessage(), 422);
        }

        return $this->success($response, ['pattern' => $pattern]);
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->success($response, $this->blocked->list());
    }

    public function store(Request $request, Response $response): Response
    {
        $body = $this->body($request);
        try {
            $pattern = $this->blocked->add((string) ($body['pattern'] ?? ''), isset($body['reason']) ? (string) $body['reason'] : null, $this->userId($request));
        } catch (\InvalidArgumentException $e) {
            return $this->error($response, $e->getMessage(), 422);
        }

        return $this->success($response, ['pattern' => $pattern], 201);
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        return $this->blocked->remove((int) $args['id'])
            ? $this->success($response)
            : $this->error($response, 'Nicht gefunden', 404);
    }
}

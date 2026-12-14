<?php

declare(strict_types=1);

namespace CiInbox\App\Controllers;

use CiInbox\App\Models\Email;
use CiInbox\App\Services\PresenceService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * POST /api/threads/{id}/presence {state: viewing|composing|left}
 *
 * Answers who else is looking at or replying to the thread, and the
 * newest mail id, so the composer can say "meanwhile Anna has replied".
 */
class PresenceController extends Controller
{
    public function __construct(private PresenceService $presence)
    {
    }

    public function ping(Request $request, Response $response, array $args): Response
    {
        $threadId = (int) $args['id'];
        $state = (string) ($this->body($request)['state'] ?? 'viewing');
        $others = $this->presence->ping($threadId, (int) $this->userId($request), $state);

        $latest = Email::where('thread_id', $threadId)->orderByDesc('id')->first(['id', 'direction', 'from_name', 'from_email', 'sent_at']);

        return $this->success($response, [
            'others' => $others,
            'latest_email' => $latest ? [
                'id' => (int) $latest->id,
                'direction' => $latest->direction,
                'from' => $latest->from_name ?: $latest->from_email,
            ] : null,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace CiInbox\App\Controllers;

use CiInbox\App\Services\OnboardingService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Guided tour progress (/api/user/onboarding/*).
 * Failures are swallowed on purpose: a broken tour must never block the UI.
 */
class OnboardingController extends Controller
{
    public function __construct(private OnboardingService $onboarding) {}

    /** POST /api/user/onboarding/progress {tour_id, completed, current_step} */
    public function saveProgress(Request $request, Response $response): Response
    {
        $body = $this->body($request);
        try {
            $this->onboarding->saveProgress(
                (int) $this->userId($request),
                (string) ($body['tour_id'] ?? ''),
                (bool) ($body['completed'] ?? false),
                (int) ($body['current_step'] ?? 0)
            );
        } catch (\Exception) {
            // not critical
        }
        return $this->json($response, ['success' => true]);
    }

    /** GET /api/user/onboarding/status */
    public function status(Request $request, Response $response): Response
    {
        try {
            $progress = $this->onboarding->getProgress((int) $this->userId($request));
        } catch (\Exception) {
            $progress = [];
        }
        return $this->success($response, $progress);
    }
}

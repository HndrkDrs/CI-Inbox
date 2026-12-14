<?php

declare(strict_types=1);

namespace CiInbox\App\Controllers;

use CiInbox\App\Services\HousekeepingService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * /api/admin/housekeeping: reminder, auto-archive and retention settings.
 */
class HousekeepingController extends Controller
{
    public function __construct(
        private HousekeepingService $housekeeping,
        private LoggerInterface $logger
    ) {
    }

    public function show(Request $request, Response $response): Response
    {
        return $this->success($response, $this->housekeeping->settings());
    }

    public function update(Request $request, Response $response): Response
    {
        try {
            $settings = $this->housekeeping->saveSettings($this->body($request));
        } catch (\InvalidArgumentException $e) {
            return $this->error($response, $e->getMessage(), 422);
        }
        $this->logger->info('Housekeeping settings saved', $settings + ['user_id' => $this->userId($request)]);

        return $this->success($response, $settings);
    }

    /** POST /run: run the jobs now (otherwise hourly via webcron) */
    public function run(Request $request, Response $response): Response
    {
        return $this->success($response, $this->housekeeping->run());
    }
}

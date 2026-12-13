<?php

declare(strict_types=1);

namespace CiInbox\App\Controllers;

use CiInbox\Modules\Logger\LoggerInterface;
use CiInbox\Modules\Theme\ThemeServiceInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Per-user theme preference (/api/user/theme): auto, light or dark.
 */
class ThemeController extends Controller
{
    public function __construct(
        private ThemeServiceInterface $themeService,
        private LoggerInterface $logger
    ) {}

    /** GET /api/user/theme */
    public function get(Request $request, Response $response): Response
    {
        try {
            $themeMode = $this->themeService->getUserTheme((int) $this->userId($request));
            return $this->success($response, ['theme_mode' => $themeMode]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to get user theme', ['error' => $e->getMessage()]);
            return $this->error($response, 'Failed to retrieve theme preference', 500);
        }
    }

    /** POST /api/user/theme {theme_mode} */
    public function set(Request $request, Response $response): Response
    {
        $themeMode = $this->body($request)['theme_mode'] ?? null;
        if ($themeMode === null) {
            return $this->error($response, 'theme_mode is required');
        }
        if (!$this->themeService->isValidThemeMode((string) $themeMode)) {
            return $this->error($response, 'Invalid theme_mode. Must be: auto, light, or dark');
        }

        try {
            if (!$this->themeService->setUserTheme((int) $this->userId($request), (string) $themeMode)) {
                throw new \RuntimeException('Failed to save theme preference');
            }
            return $this->success($response, ['theme_mode' => $themeMode]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to set user theme', ['error' => $e->getMessage()]);
            return $this->error($response, 'Failed to save theme preference', 500);
        }
    }
}

<?php

declare(strict_types=1);

namespace CiInbox\App\Controllers;

use CiInbox\App\Services\ReplyTemplateService;
use Psr\Log\LoggerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * /api/templates: text templates (Textbausteine) for the composer.
 */
class ReplyTemplateController extends Controller
{
    public function __construct(
        private ReplyTemplateService $templates,
        private LoggerInterface $logger
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->success($response, $this->templates->listFor((int) $this->userId($request)));
    }

    public function store(Request $request, Response $response): Response
    {
        $userId = (int) $this->userId($request);
        try {
            $template = $this->templates->create($this->body($request), $userId);
        } catch (\InvalidArgumentException $e) {
            return $this->error($response, $e->getMessage(), 422);
        }
        $this->logger->info('Text template created', ['template_id' => $template->id, 'user_id' => $userId]);

        return $this->success($response, $this->templates->present($template), 201);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $userId = (int) $this->userId($request);
        $template = $this->templates->find((int) $args['id'], $userId);
        if ($template === null) {
            return $this->error($response, 'Textbaustein nicht gefunden', 404);
        }
        try {
            $this->templates->update($template, $this->body($request), $userId);
        } catch (\InvalidArgumentException $e) {
            return $this->error($response, $e->getMessage(), 422);
        }
        $this->logger->info('Text template updated', ['template_id' => $template->id, 'user_id' => $userId]);

        return $this->success($response, $this->templates->present($template));
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $userId = (int) $this->userId($request);
        $template = $this->templates->find((int) $args['id'], $userId);
        if ($template === null) {
            return $this->error($response, 'Textbaustein nicht gefunden', 404);
        }
        $this->templates->delete($template);
        $this->logger->info('Text template deleted', ['template_id' => (int) $args['id'], 'user_id' => $userId]);

        return $this->success($response);
    }
}

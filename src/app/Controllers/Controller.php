<?php

declare(strict_types=1);

namespace CiInbox\App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Shared helpers for JSON API controllers.
 *
 * Response shape used across the API:
 *   success: {"success": true, "data": ...}
 *   error:   {"success": false, "error": "..."}
 */
abstract class Controller
{
    /**
     * Write $data as JSON.
     */
    protected function json(Response $response, mixed $data, int $status = 200): Response
    {
        $response->getBody()->write((string) json_encode($data));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }

    /**
     * {"success": true, "data": $data} plus optional extra top-level keys.
     */
    protected function success(Response $response, mixed $data = null, int $status = 200, array $extra = []): Response
    {
        $payload = ['success' => true];
        if ($data !== null) {
            $payload['data'] = $data;
        }
        return $this->json($response, $payload + $extra, $status);
    }

    /**
     * {"success": false, "error": $message}
     */
    protected function error(Response $response, string $message, int $status = 400, array $extra = []): Response
    {
        return $this->json($response, ['success' => false, 'error' => $message] + $extra, $status);
    }

    /**
     * Logged-in user id, set by AuthMiddleware.
     */
    protected function userId(Request $request): ?int
    {
        $id = $request->getAttribute('user_id');
        return $id !== null ? (int) $id : null;
    }

    /**
     * Parsed request body as array (JSON or form), never null.
     */
    protected function body(Request $request): array
    {
        $data = $request->getParsedBody();
        return is_array($data) ? $data : [];
    }
}

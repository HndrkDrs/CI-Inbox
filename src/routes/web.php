<?php

/**
 * Web Routes
 * 
 * Frontend web pages.
 */

use Slim\App;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use CiInbox\App\Controllers\AuthController;
use CiInbox\Core\Container;

return function (App $app) {
    
    // Get container for dependency injection
    $container = Container::getInstance();
    
    // ============================================
    // Authentication Routes
    // ============================================
    
    // Redirect root to login or inbox
    $app->get('/', function (Request $request, Response $response) use ($container) {
        $authController = $container->get(AuthController::class);
        if ($authController->isAuthenticated()) {
            return $response
                ->withHeader('Location', '/inbox')
                ->withStatus(302);
        } else {
            return $response
                ->withHeader('Location', '/auth/login')
                ->withStatus(302);
        }
    });
    
    // GET /auth/login - Redirect to full-featured login page
    $app->get('/auth/login', function (Request $request, Response $response) use ($container) {
        $authController = $container->get(AuthController::class);
        
        // Redirect if already logged in
        if ($authController->isAuthenticated()) {
            return $response
                ->withHeader('Location', '/inbox')
                ->withStatus(302);
        }
        
        // Redirect to standalone login page (has CSRF, rate limiting, OAuth, honeypot, i18n)
        return $response
            ->withHeader('Location', '/login.php')
            ->withStatus(302);
    });
    
    // POST /auth/login - Redirect to login page (form submits directly to /login.php)
    $app->post('/auth/login', function (Request $request, Response $response) {
        return $response
            ->withHeader('Location', '/login.php')
            ->withStatus(302);
    });
    
    // GET /auth/logout - Redirect to standalone logout
    $app->get('/auth/logout', function (Request $request, Response $response) {
        return $response
            ->withHeader('Location', '/logout.php')
            ->withStatus(302);
    });
    
    // POST /auth/logout - Redirect to standalone logout
    $app->post('/auth/logout', function (Request $request, Response $response) {
        return $response
            ->withHeader('Location', '/logout.php')
            ->withStatus(302);
    });
    
    // ============================================
    // Main Application Routes
    // ============================================
    
    // GET /inbox - Main inbox view
    $app->get('/inbox', function (Request $request, Response $response) use ($container) {
        $authController = $container->get(AuthController::class);
        
        // Check authentication
        if (!$authController->isAuthenticated()) {
            return $response
                ->withStatus(302)
                ->withHeader('Location', '/auth/login');
        }
        
        // Include inbox.php directly
        ob_start();
        include __DIR__ . '/../public/inbox.php';
        $html = ob_get_clean();
        
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html');
    });
};

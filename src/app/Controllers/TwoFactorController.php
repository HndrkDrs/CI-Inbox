<?php

declare(strict_types=1);

namespace CiInbox\App\Controllers;

use CiInbox\App\Services\TwoFactorAuthService;
use CiInbox\App\Models\User;
use Psr\Log\LoggerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Two-Factor Authentication Controller
 * 
 * Handles 2FA setup, verification, and management.
 */
class TwoFactorController extends Controller
{
    private TwoFactorAuthService $twoFactorService;
    private LoggerInterface $logger;

    public function __construct(
        TwoFactorAuthService $twoFactorService,
        LoggerInterface $logger
    ) {
        $this->twoFactorService = $twoFactorService;
        $this->logger = $logger;
    }

    /**
     * GET /api/user/2fa/status
     * Check if 2FA is enabled for current user
     */
    public function status(Request $request, Response $response): Response
    {
        try {
            $userId = $_SESSION['user_id'] ?? null;
            
            if (!$userId) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'Not authenticated'
                ], 401);
            }
            
            $user = User::find($userId);
            
            if (!$user) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'User not found'
                ], 404);
            }
            
            return $this->json($response, [
                'success' => true,
                'data' => [
                    'enabled' => $this->twoFactorService->isEnabled($user),
                    'verified_at' => $user->totp_verified_at?->toIso8601String(),
                    'backup_codes_remaining' => $this->twoFactorService->getBackupCodeCount($user)
                ]
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('Error checking 2FA status', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => 'Internal server error'
            ], 500);
        }
    }

    /**
     * POST /api/user/2fa/setup
     * Initialize 2FA setup - generates secret and QR code
     */
    public function setup(Request $request, Response $response): Response
    {
        try {
            $userId = $_SESSION['user_id'] ?? null;
            
            if (!$userId) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'Not authenticated'
                ], 401);
            }
            
            $user = User::find($userId);
            
            if (!$user) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'User not found'
                ], 404);
            }
            
            // Check if already enabled
            if ($this->twoFactorService->isEnabled($user)) {
                return $this->json($response, [
                    'success' => false,
                    'error' => '2FA is already enabled. Disable it first to reconfigure.'
                ], 400);
            }
            
            // Generate secret and backup codes
            $setupData = $this->twoFactorService->generateSecret($user);
            
            // Store in session for verification step
            $_SESSION['2fa_setup'] = [
                'secret' => $setupData['secret'],
                'backup_codes_hashed' => $setupData['backup_codes_hashed'],
                'expires' => time() + 600 // 10 minutes
            ];
            
            return $this->json($response, [
                'success' => true,
                'data' => [
                    'qr_uri' => $setupData['qr_uri'],
                    'qr_svg' => $this->renderQrSvg($setupData['qr_uri']),
                    'secret' => $setupData['secret'], // For manual entry
                    'backup_codes' => $setupData['backup_codes'] // Show once!
                ]
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('Error setting up 2FA', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => 'Internal server error'
            ], 500);
        }
    }

    /**
     * POST /api/user/2fa/enable
     * Enable 2FA after verifying code
     */
    public function enable(Request $request, Response $response): Response
    {
        try {
            $userId = $_SESSION['user_id'] ?? null;
            
            if (!$userId) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'Not authenticated'
                ], 401);
            }
            
            // Check setup session
            $setupData = $_SESSION['2fa_setup'] ?? null;
            
            if (!$setupData || time() > ($setupData['expires'] ?? 0)) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'Setup session expired. Please start again.'
                ], 400);
            }
            
            $user = User::find($userId);
            $body = json_decode($request->getBody()->getContents(), true);
            $code = $body['code'] ?? '';
            
            if (empty($code)) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'Verification code required'
                ], 400);
            }
            
            // Enable 2FA
            $enabled = $this->twoFactorService->enable(
                $user,
                $setupData['secret'],
                $setupData['backup_codes_hashed'],
                $code
            );
            
            if (!$enabled) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'Invalid verification code. Please try again.'
                ], 400);
            }
            
            // Clear setup session
            unset($_SESSION['2fa_setup']);
            
            return $this->json($response, [
                'success' => true,
                'message' => 'Two-factor authentication enabled successfully'
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('Error enabling 2FA', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => 'Internal server error'
            ], 500);
        }
    }

    /**
     * POST /api/user/2fa/disable
     * Disable 2FA (requires current code)
     */
    public function disable(Request $request, Response $response): Response
    {
        try {
            $userId = $_SESSION['user_id'] ?? null;
            
            if (!$userId) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'Not authenticated'
                ], 401);
            }
            
            $user = User::find($userId);
            $body = json_decode($request->getBody()->getContents(), true);
            $code = $body['code'] ?? '';
            
            if (empty($code)) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'Verification code required'
                ], 400);
            }
            
            $disabled = $this->twoFactorService->disable($user, $code);
            
            if (!$disabled) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'Invalid verification code'
                ], 400);
            }
            
            return $this->json($response, [
                'success' => true,
                'message' => 'Two-factor authentication disabled'
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('Error disabling 2FA', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => 'Internal server error'
            ], 500);
        }
    }

    /**
     * POST /api/user/2fa/verify
     * Verify 2FA code (for login or sensitive operations)
     */
    public function verify(Request $request, Response $response): Response
    {
        try {
            $userId = $_SESSION['user_id'] ?? null;
            
            if (!$userId) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'Not authenticated'
                ], 401);
            }
            
            $user = User::find($userId);
            $body = json_decode($request->getBody()->getContents(), true);
            $code = $body['code'] ?? '';
            
            if (empty($code)) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'Verification code required'
                ], 400);
            }
            
            $verified = $this->twoFactorService->verify($user, $code);
            
            if (!$verified) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'Invalid verification code'
                ], 400);
            }
            
            // Mark session as 2FA verified
            $_SESSION['2fa_verified'] = true;
            $_SESSION['2fa_verified_at'] = time();
            
            return $this->json($response, [
                'success' => true,
                'message' => 'Verification successful'
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('Error verifying 2FA', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => 'Internal server error'
            ], 500);
        }
    }

    /**
     * POST /api/user/2fa/backup-codes/regenerate
     * Regenerate backup codes (requires current code)
     */
    public function regenerateBackupCodes(Request $request, Response $response): Response
    {
        try {
            $userId = $_SESSION['user_id'] ?? null;
            
            if (!$userId) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'Not authenticated'
                ], 401);
            }
            
            $user = User::find($userId);
            $body = json_decode($request->getBody()->getContents(), true);
            $code = $body['code'] ?? '';
            
            // Verify current code first
            if (!$this->twoFactorService->verify($user, $code)) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'Invalid verification code'
                ], 400);
            }
            
            $newCodes = $this->twoFactorService->regenerateBackupCodes($user);
            
            return $this->json($response, [
                'success' => true,
                'data' => [
                    'backup_codes' => $newCodes
                ]
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('Error regenerating backup codes', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => 'Internal server error'
            ], 500);
        }
    }

    /**
     * QR code as SVG data URI, rendered locally: the TOTP secret must never
     * be sent to an external QR service.
     */
    private function renderQrSvg(string $uri): ?string
    {
        try {
            $options = new \chillerlan\QRCode\QROptions([
                'outputType' => \chillerlan\QRCode\Output\QROutputInterface::MARKUP_SVG,
                'outputBase64' => true,
                'eccLevel' => \chillerlan\QRCode\Common\EccLevel::M,
                'addQuietzone' => true,
            ]);
            return (new \chillerlan\QRCode\QRCode($options))->render($uri);
        } catch (\Throwable $e) {
            $this->logger->warning('QR code rendering failed', ['error' => $e->getMessage()]);
            return null;
        }
    }
}

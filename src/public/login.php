<?php
/**
 * Login Page
 * 
 * Security features:
 * - Session-based authentication
 * - Brute-force protection per account and IP (LoginThrottle)
 * - Honeypot field (anti-bot)
 * - CSRF protection
 * - Secure password verification
 */

require_once __DIR__ . '/../bootstrap/page.php';
i18n_init();

// ============================================================================
// RATE LIMITING
// ============================================================================

// Failed attempts are counted per account and per client IP in a sliding
// window (LoginThrottle). The IP limit is checked on every page view so the
// form can be shown as locked; the account limit once the e-mail is known.
$throttle = new \CiInbox\App\Services\LoginThrottle();
$clientIp = \CiInbox\Core\ClientIp::from($_SERVER);
$lockoutRemaining = $throttle->retryAfter(['login:ip' => $clientIp]);
$isLocked = $lockoutRemaining > 0;

// A browser that logged in to an account before carries a signed device
// cookie. Its failed attempts count on a per-device counter instead of the
// account counter, so attacks on an address cannot lock out the team member.
$deviceCookie = \CiInbox\App\Services\DeviceCookie::fromEnv();
$accountSubject = function (string $email) use ($deviceCookie): array {
    $account = \CiInbox\App\Services\LoginThrottle::account($email);
    $device = $deviceCookie?->deviceFor($_COOKIE[\CiInbox\App\Services\DeviceCookie::NAME] ?? null, $account);

    return $device !== null ? ['login:device' => $device] : ['login:account' => $account];
};

// ============================================================================
// CSRF TOKEN
// ============================================================================

$csrfToken = ci_csrf_token();

// ============================================================================
// HONEYPOT TRACKING
// ============================================================================

$honeypotTriggered = false;

// ============================================================================
// AUTHENTICATION
// ============================================================================

$error = null;

/**
 * Complete login: session fixation protection + session data.
 */
$completeLogin = function (array $user) use ($throttle, $deviceCookie, $accountSubject): void {
    session_regenerate_id(true);
    unset($_SESSION['2fa_pending_user_id'], $_SESSION['2fa_pending_at']);
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_role'] = $user['role'];
    $_SESSION['logged_in_at'] = time();

    // Regenerate CSRF token after login
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    // Successful login resets the account counter (the IP counter stays,
    // so one valid account cannot be used to reset password spraying)
    $throttle->clear('login:account', \CiInbox\App\Services\LoginThrottle::account((string) $user['email']));
    foreach ($accountSubject((string) $user['email']) as $scope => $id) {
        $throttle->clear($scope, $id);
    }
    $deviceCookie?->send(\CiInbox\App\Services\LoginThrottle::account((string) $user['email']));

    // Shown in user management and the user statistics
    try {
        \CiInbox\App\Models\User::where('id', $user['id'])
            ->update(['last_login_at' => \Carbon\Carbon::now()]);
    } catch (Throwable $e) {
        error_log('Could not record last login: ' . $e->getMessage());
    }

    header('Location: /inbox.php');
    exit;
};

/**
 * Count a failed attempt (password or 2FA code) and re-check the limits.
 */
$registerFailedAttempt = function (string $email) use ($throttle, $clientIp, $accountSubject, &$isLocked, &$lockoutRemaining): void {
    $subjects = ['login:ip' => $clientIp] + $accountSubject($email);
    $throttle->hit($subjects);
    $lockoutRemaining = $throttle->retryAfter($subjects);
    $isLocked = $lockoutRemaining > 0;
    error_log('Failed login attempt from ' . $clientIp);
};

/**
 * Is the account itself locked (attempts from many IPs)?
 */
$accountLocked = function (string $email) use ($throttle, $accountSubject, &$isLocked, &$lockoutRemaining): bool {
    $wait = $throttle->retryAfter($accountSubject($email));
    if ($wait > 0) {
        $isLocked = true;
        $lockoutRemaining = $wait;
    }
    return $wait > 0;
};

// Second factor pending? (password already verified, valid for 5 minutes)
$twoFactorPendingTtl = 300;
$show2fa = isset($_SESSION['2fa_pending_user_id'])
    && (time() - (int) ($_SESSION['2fa_pending_at'] ?? 0)) < $twoFactorPendingTtl;
if (!$show2fa) {
    unset($_SESSION['2fa_pending_user_id'], $_SESSION['2fa_pending_at']);
}

// Cancel 2FA step and go back to password form
if (isset($_GET['cancel2fa'])) {
    unset($_SESSION['2fa_pending_user_id'], $_SESSION['2fa_pending_at']);
    $show2fa = false;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isLocked) {
    // Verify CSRF token
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals($csrfToken, $submittedToken)) {
        $error = __('login.csrf_error');
    }
    // Check honeypot (should be empty)
    elseif (!empty($_POST['website'] ?? '')) {
        // Silently reject - don't reveal honeypot detection
        $honeypotTriggered = true;
        $error = __('login.generic_error');
        // Log honeypot trigger for security monitoring
        error_log('Honeypot triggered from IP: ' . $clientIp);
    }
    // Step 2: verify TOTP / backup code
    elseif ($show2fa && ($_POST['step'] ?? '') === '2fa') {
        try {
            $container = \CiInbox\Core\Container::getInstance();
            $container->get('database');

            $userModel = \CiInbox\App\Models\User::where('id', (int) $_SESSION['2fa_pending_user_id'])
                ->where('is_active', 1)
                ->first();
            $code = preg_replace('/\s+/', '', (string) ($_POST['code'] ?? ''));

            $twoFactor = $container->get(\CiInbox\App\Services\TwoFactorAuthService::class);
            $pendingEmail = $userModel ? (string) $userModel->email : '';

            if ($pendingEmail !== '' && $accountLocked($pendingEmail)) {
                // locked: message is shown by the form
            } elseif ($userModel && $code !== '' && $twoFactor->verify($userModel, $code)) {
                $completeLogin($userModel->toArray());
            } else {
                $error = __('login.2fa_invalid');
                $registerFailedAttempt($pendingEmail);
            }
        } catch (Throwable $e) {
            $error = __('login.generic_error');
            error_log('2FA login error: ' . $e->getMessage());
        }
    }
    // Account locked (attempts from many IPs)? Same message as an IP lock,
    // shown whether or not the account exists.
    elseif ($accountLocked((string) filter_var($_POST['email'] ?? '', FILTER_SANITIZE_EMAIL))) {
        $error = null;
    }
    else {
        $email = filter_var($_POST['email'] ?? '', FILTER_SANITIZE_EMAIL);
        $password = $_POST['password'] ?? '';
        
        try {
            // Database connection via Container (uses .env credentials)
            $container = \CiInbox\Core\Container::getInstance();
            $container->get('database');
            
            // Get user from database via Eloquent
            $userModel = \CiInbox\App\Models\User::where('email', $email)
                ->where('is_active', 1)
                ->first();
            
            // password_hash is in the model's $hidden list, so read it from the
            // model (toArray() would drop it).
            $passwordHash = $userModel ? (string) $userModel->password_hash : '';
            
            if ($userModel && $passwordHash !== '' && password_verify($password, $passwordHash)) {
                if ((bool) $userModel->totp_enabled) {
                    // Password OK, but second factor required before the session is authenticated
                    session_regenerate_id(true);
                    $_SESSION['2fa_pending_user_id'] = $userModel->id;
                    $_SESSION['2fa_pending_at'] = time();
                    $show2fa = true;
                } else {
                    $completeLogin($userModel->toArray());
                }
            } else {
                $error = __('login.invalid_credentials');
                $registerFailedAttempt((string) $email);
            }
        } catch (Throwable $e) {
            $error = __('login.generic_error');
            error_log('Login error: ' . $e->getMessage());
        }
    }
}

if (isset($_SESSION['user_email'])) {
    header('Location: /inbox.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="<?= i18n_lang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= __('login.title') ?></title>
    <link rel="stylesheet" href="/assets/css/main.css<?= asset_version() ?>">
    <!-- Honeypot CSS - hide field from users but keep it accessible to bots -->
    <style>
        .hp-field { opacity: 0; position: absolute; top: 0; left: 0; height: 0; width: 0; z-index: -1; }
    </style>
<?php include __DIR__ . '/../views/partials/pwa-head.php'; ?>
</head>
<body class="l-auth">
    <div class="l-auth__container">
        <div class="c-auth-card">
            <!-- Header -->
            <div class="c-auth-card__header">
                <svg class="c-auth-card__logo" width="48" height="48" viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <rect width="48" height="48" rx="8" fill="currentColor" opacity="0.1"/>
                    <path d="M12 18L24 26L36 18M12 18V30C12 30.5304 12.2107 31.0391 12.5858 31.4142C12.9609 31.7893 13.4696 32 14 32H34C34.5304 32 35.0391 31.7893 35.4142 31.4142C35.7893 31.0391 36 30.5304 36 30V18M12 18C12 17.4696 12.2107 16.9609 12.5858 16.5858C12.9609 16.2107 13.4696 16 14 16H34C34.5304 16 35.0391 16.2107 35.4142 16.5858C35.7893 16.9609 36 17.4696 36 18Z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                <h1 class="c-auth-card__title">CI-Inbox</h1>
                <p class="c-auth-card__subtitle"><?= __('login.subtitle') ?></p>
            </div>

            <!-- Login Form -->
            <form class="c-auth-card__form" method="POST" action="/login.php">
                <!-- CSRF Token -->
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                
                <!-- Honeypot Field (hidden from users, visible to bots) -->
                <div class="hp-field" aria-hidden="true">
                    <label for="website">Website (leave empty)</label>
                    <input type="text" name="website" id="website" tabindex="-1" autocomplete="off">
                </div>
                
                <?php if ($isLocked): ?>
                    <div class="c-alert c-alert--danger" role="alert">
                        <svg class="c-alert__icon" width="20" height="20" viewBox="0 0 20 20" fill="currentColor">
                            <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"/>
                        </svg>
                        <span><?= __('login.rate_limited', ['minutes' => ceil($lockoutRemaining / 60)]) ?></span>
                    </div>
                <?php elseif (isset($error)): ?>
                    <div class="c-alert c-alert--danger" role="alert">
                        <svg class="c-alert__icon" width="20" height="20" viewBox="0 0 20 20" fill="currentColor">
                            <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"/>
                        </svg>
                        <span><?= htmlspecialchars($error) ?></span>
                    </div>
                <?php endif; ?>

                <?php if ($show2fa): ?>
                <!-- Two-Factor Step -->
                <input type="hidden" name="step" value="2fa">
                <p class="c-auth-card__subtitle" style="margin-bottom: 16px;"><?= __('login.2fa_hint') ?></p>
                <div class="c-input-group">
                    <label for="code" class="c-input-group__label">
                        <?= __('login.2fa_code') ?>
                    </label>
                    <input
                        type="text"
                        id="code"
                        name="code"
                        class="c-input"
                        inputmode="numeric"
                        autocomplete="one-time-code"
                        placeholder="123456"
                        required
                        autofocus
                        <?= $isLocked ? 'disabled' : '' ?>
                    >
                </div>
                <button type="submit" class="c-button c-button--primary c-button--block" <?= $isLocked ? 'disabled' : '' ?>>
                    <?= __('login.2fa_submit') ?>
                </button>
                <p style="margin-top: 16px; text-align: center;">
                    <a href="/login.php?cancel2fa=1" class="c-link"><?= __('login.2fa_cancel') ?></a>
                </p>
                <?php else: ?>
                <!-- Email Input -->
                <div class="c-input-group">
                    <label for="email" class="c-input-group__label">
                        <?= __('login.email') ?>
                    </label>
                    <input 
                        type="email" 
                        id="email" 
                        name="email" 
                        class="c-input" 
                        placeholder="<?= __('login.email_placeholder') ?>"
                        required
                        autofocus
                        autocomplete="email"
                        value="<?= htmlspecialchars($_POST['email'] ?? '') ?>"
                        <?= $isLocked ? 'disabled' : '' ?>
                    >
                </div>

                <!-- Password Input -->
                <div class="c-input-group">
                    <label for="password" class="c-input-group__label">
                        <?= __('login.password') ?>
                    </label>
                    <input 
                        type="password" 
                        id="password" 
                        name="password" 
                        class="c-input" 
                        placeholder="••••••••"
                        required
                        autocomplete="current-password"
                        <?= $isLocked ? 'disabled' : '' ?>
                    >
                </div>

                <!-- Remember Me & Forgot Password -->
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
                    <div class="c-checkbox">
                        <input 
                            type="checkbox" 
                            id="remember" 
                            name="remember" 
                            class="c-checkbox__input"
                            <?= $isLocked ? 'disabled' : '' ?>
                        >
                        <label for="remember" class="c-checkbox__label">
                            <?= __('login.remember_me') ?>
                        </label>
                    </div>
                    <a href="/forgot-password.php" class="c-link" style="font-size: 14px;">
                        <?= __('login.forgot_password') ?>
                    </a>
                </div>

                <!-- Submit Button -->
                <button type="submit" class="c-button c-button--primary c-button--block" <?= $isLocked ? 'disabled' : '' ?>>
                    <?= __('login.submit') ?>
                </button>

                <?php endif; ?>

                <!-- OAuth Providers (loaded dynamically) -->
                <div id="oauth-providers" style="margin-top: 20px;"></div>


            </form>
        </div>

        <!-- System Info Footer -->
        <footer class="l-auth__footer">
            <p class="l-auth__footer-text">
                CI-Inbox v1.0.0 | 
                <a href="/status" class="c-link c-link--muted">Status</a> |
                <a href="/api" class="c-link c-link--muted">API</a>
            </p>
        </footer>
    </div>
    
    <!-- Load OAuth Providers -->
    <script>
    (async function() {
        try {
            const response = await fetch('/api/oauth/providers');
            const data = await response.json();
            
            if (data.success && data.providers && data.providers.length > 0) {
                const container = document.getElementById('oauth-providers');
                
                // Add divider
                container.innerHTML = `
                    <div style="display: flex; align-items: center; margin: 20px 0; color: #9ca3af;">
                        <div style="flex: 1; height: 1px; background: #e5e7eb;"></div>
                        <span style="padding: 0 16px; font-size: 13px;"><?= htmlspecialchars(__('login.oauth_divider')) ?></span>
                        <div style="flex: 1; height: 1px; background: #e5e7eb;"></div>
                    </div>
                `;
                
                // Add provider buttons
                const buttonsHtml = data.providers.map(provider => `
                    <a href="/oauth/authorize/${encodeURIComponent(provider.name)}" 
                       class="c-button c-button--block" 
                       style="background: ${provider.button_color}; color: white; margin-bottom: 8px;">
                        ${provider.display_name}
                    </a>
                `).join('');
                
                container.innerHTML += buttonsHtml;
            }
        } catch (error) {
            console.error('Failed to load OAuth providers:', error);
        }
    })();
    </script>
</body>
</html>

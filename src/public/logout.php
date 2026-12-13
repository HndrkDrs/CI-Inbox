<?php
/**
 * Logout
 *
 * Only a POST with the session's CSRF token ends the session, so a link or
 * image on another site cannot log users out. A plain GET (old bookmark,
 * /auth/logout redirect) shows a confirmation button instead.
 */

require_once __DIR__ . '/../bootstrap/page.php';
i18n_init();

if (empty($_SESSION['user_id'])) {
    ci_redirect('/login.php');
}

$csrfToken = ci_csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && hash_equals($csrfToken, (string) ($_POST['csrf_token'] ?? ''))) {
    ci_end_session();
    ci_redirect('/login.php');
}
?>
<!DOCTYPE html>
<html lang="<?= i18n_lang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= __('nav.logout') ?></title>
    <link rel="stylesheet" href="/assets/css/main.css<?= asset_version() ?>">
<?php include __DIR__ . '/../views/partials/pwa-head.php'; ?>
</head>
<body class="l-auth">
    <div class="l-auth__container">
        <div class="c-auth-card">
            <div class="c-auth-card__header">
                <h1 class="c-auth-card__title"><?= __('logout.confirm') ?></h1>
            </div>
            <form class="c-auth-card__form" method="POST" action="/logout.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <button type="submit" class="c-button c-button--primary c-button--block"><?= __('nav.logout') ?></button>
                <p class="c-auth-card__footer" style="margin-top: 16px; text-align: center;">
                    <a href="/inbox.php" class="c-link"><?= __('logout.back') ?></a>
                </p>
            </form>
        </div>
    </div>
</body>
</html>

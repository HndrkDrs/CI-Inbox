<?php
/**
 * Legacy user management page.
 *
 * The old page depended on Bootstrap from a CDN and rendered unstyled and
 * broken without it. User management lives in the admin settings now.
 */
header('Location: /admin-settings.php#users', true, 301);
exit;

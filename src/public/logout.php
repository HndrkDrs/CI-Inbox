<?php
/**
 * Logout: end the session and go back to the login page.
 */

require_once __DIR__ . '/../bootstrap/page.php';

ci_end_session();
ci_redirect('/login.php');

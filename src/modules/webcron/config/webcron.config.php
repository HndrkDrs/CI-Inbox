<?php
declare(strict_types=1);

/**
 * Webcron Configuration
 * 
 * Konfiguration für automatisches E-Mail-Polling
 */

return [
    // Internal API Base URL (for HTTP calls to sync endpoints)
    'api_base_url' => $_ENV['APP_URL'] ?? 'http://ci-inbox.local',
    
    // Polling-Intervall (Minuten) - für Dokumentation
    // (Actual interval wird vom externen Webcron-Service gesteuert)
    'polling_interval' => 5,
    
    // Max. E-Mails pro Polling-Durchlauf
    'max_emails_per_run' => 50,
    
    // Max. Accounts pro Durchlauf (für Rate-Limiting)
    'max_accounts_per_run' => 10,
    
    // Timeout pro Account (Sekunden)
    'account_timeout' => 30,
    
    // Ordner zum Abrufen
    'folders' => [
        'INBOX',
        // 'Sent',  // Optional: Sent-Mails abrufen
    ],
    
    // Fehler-Behandlung
    'retry_failed_accounts' => true,
    'max_retries' => 3,
    'retry_delay_minutes' => 15,
    
    // Job-Status Tracking
    'track_job_history' => true,
    'job_history_retention_days' => 30,
    
    // Security: optional IP allow-list for the webcron endpoints.
    // Empty = any IP (token is still required). Set WEBCRON_ALLOWED_IPS in .env
    // as a comma-separated list, e.g. the IPs of cron-job.org.
    'allowed_ips' => array_values(array_filter(array_map('trim', explode(',',
        (string) ($_ENV['WEBCRON_ALLOWED_IPS'] ?? getenv('WEBCRON_ALLOWED_IPS') ?: '')
    )))),

    // The webcron token lives in system_settings (Admin > Cron) or in
    // WEBCRON_API_KEY in .env. There is no default on purpose.

    // Job-Locking (verhindert parallele Ausführung)
    'enable_job_lock' => true,
    'job_lock_timeout_seconds' => 300,  // Max. 5 Minuten
];

<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit;

use Dotenv\Dotenv;
use PHPUnit\Framework\TestCase;

/**
 * The .env written by the setup wizard must use the keys the app reads
 * (it once wrote DB_NAME/DB_USER/DB_PASS while the app reads DB_DATABASE/
 * DB_USERNAME/DB_PASSWORD) and must survive passwords with special chars.
 */
final class SetupEnvFileTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../src/public/setup/includes/functions.php';
    }

    public function testWizardEnvIsReadBackCorrectly(): void
    {
        $data = [
            'db_host' => 'db.example.org', 'db_port' => 3306, 'db_name' => 'ci_inbox',
            'db_user' => 'ci', 'db_password' => 'p#ss w"rd $HOME \\x',
            'encryption_key' => base64_encode(random_bytes(32)),
            'smtp_host' => 'smtp.example.org', 'smtp_port' => 465, 'smtp_username' => 'team@example.org',
            'smtp_password' => "it's secret", 'smtp_encryption' => 'tls',
            'smtp_from_email' => '', 'smtp_from_name' => 'Team Inbox', 'imap_email' => 'team@example.org',
        ];

        $dir = sys_get_temp_dir() . '/ci-inbox-env-test-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/.env', generateEnvFile($data, 'https://inbox.example.org/'));
        $env = Dotenv::createArrayBacked($dir)->load();
        unlink($dir . '/.env');
        rmdir($dir);

        $this->assertSame('db.example.org', $env['DB_HOST']);
        $this->assertSame('ci_inbox', $env['DB_DATABASE']);
        $this->assertSame('ci', $env['DB_USERNAME']);
        $this->assertSame('p#ss w"rd $HOME \\x', $env['DB_PASSWORD']);
        $this->assertSame($data['encryption_key'], $env['ENCRYPTION_KEY']);
        $this->assertSame('team@example.org', $env['SMTP_USERNAME']);
        $this->assertSame("it's secret", $env['SMTP_PASSWORD']);
        $this->assertSame('ssl', $env['SMTP_ENCRYPTION'], 'port 465 means implicit TLS');
        $this->assertSame('team@example.org', $env['SMTP_FROM_EMAIL']);
        $this->assertSame('Team Inbox', $env['SMTP_FROM_NAME']);
        $this->assertSame('https://inbox.example.org', $env['APP_URL']);
        $this->assertSame('false', $env['APP_DEBUG']);
    }

    public function testKeysMatchWhatTheAppReads(): void
    {
        $env = generateEnvFile(['db_name' => 'x']);
        foreach (['DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'SMTP_USERNAME', 'SMTP_PASSWORD'] as $key) {
            $this->assertMatchesRegularExpression('/^' . $key . '=/m', $env);
        }
        $database = file_get_contents(__DIR__ . '/../../src/config/database.php');
        $this->assertStringContainsString("'DB_DATABASE'", $database);
        $this->assertStringContainsString("'DB_USERNAME'", $database);
        $this->assertStringContainsString("'DB_PASSWORD'", $database);
    }

    public function testConfigServiceReadsTheWizardEnv(): void
    {
        $password = 'p#ss w"rd $HOME \\x';
        $dir = sys_get_temp_dir() . '/ci-inbox-env-test-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/.env', generateEnvFile(['db_password' => $password, 'db_name' => 'zz_test_db']));

        $backup = $_ENV;
        // Other tests may have loaded the developer's .env into the process
        unset($_ENV['DB_PASSWORD'], $_ENV['DB_DATABASE']);
        putenv('DB_PASSWORD');
        putenv('DB_DATABASE');
        try {
            $config = new \CiInbox\Modules\Config\ConfigService($dir, __DIR__ . '/../../src/config');
            $this->assertSame($password, $config->getString('DB_PASSWORD'));
            $this->assertSame('zz_test_db', $config->getString('DB_DATABASE'));
        } finally {
            $_ENV = $backup;
            putenv('DB_PASSWORD');
            putenv('DB_DATABASE');
            unlink($dir . '/.env');
            rmdir($dir);
        }
    }
}

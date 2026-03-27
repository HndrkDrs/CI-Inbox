<?php
/**
 * Fix User Passwords
 * 
 * WARNING: Development utility only!
 * Uses known passwords for debugging. Do NOT use in production.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use CiInbox\Core\Container;
use CiInbox\App\Models\User;

echo "Fixing User Passwords\n";
echo "=====================\n\n";

try {
    // Database connection via Container (uses .env credentials)
    $container = Container::getInstance();
    $container->get('database');
    
    // Generate proper password hashes
    $demoHash = password_hash('demo123', PASSWORD_BCRYPT);
    $adminHash = password_hash('admin123', PASSWORD_BCRYPT);
    
    echo "Generated password hashes:\n";
    echo "Demo Hash: $demoHash\n";
    echo "Admin Hash: $adminHash\n\n";
    
    // Update demo user
    $demoUser = User::where('email', 'demo@ci-inbox.local')->first();
    if ($demoUser) {
        $demoUser->password_hash = $demoHash;
        $demoUser->save();
        echo "✓ Updated demo@ci-inbox.local\n";
    } else {
        echo "⚠ demo@ci-inbox.local not found\n";
    }
    
    // Update admin user
    $adminUser = User::where('email', 'admin@ci-inbox.local')->first();
    if ($adminUser) {
        $adminUser->password_hash = $adminHash;
        $adminUser->save();
        echo "✓ Updated admin@ci-inbox.local\n";
    } else {
        echo "⚠ admin@ci-inbox.local not found\n";
    }
    
    echo "\n=====================\n";
    echo "Passwords fixed successfully!\n";
    
} catch (Exception $e) {
    echo "✗ Error: " . $e->getMessage() . "\n";
    exit(1);
}

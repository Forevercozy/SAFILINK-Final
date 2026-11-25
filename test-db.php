<?php
// Enable error reporting for terminal visibility
error_reporting(E_ALL);
ini_set('display_errors', '1');

echo "Attempting to connect to the database...\n";

// Include your existing database connection file
require_once 'db.php';

// Check if $pdo was successfully created
if (isset($pdo) && $pdo instanceof PDO) {
    echo "SUCCESS: Database connection established successfully!\n";
    
    // Optional: Test a quick query to verify table access
    $stmt = $pdo->query("SELECT COUNT(*) FROM users");
    $count = $stmt->fetchColumn();
    echo "INFO: Found {$count} user(s) in the 'users' table.\n";
} else {
    echo "ERROR: Failed to establish database connection.\n";
}
?>
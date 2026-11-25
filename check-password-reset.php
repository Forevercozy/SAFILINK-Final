<?php
require_once __DIR__ . '/session_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

$email = strtolower(trim((string) ($_GET['email'] ?? '')));
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['approved' => false]);
    exit;
}

$stmt = $pdo->prepare("
    SELECT id
    FROM password_change_requests
    WHERE LOWER(email) = :email
      AND LOWER(status) = 'approved'
    LIMIT 1
");
$stmt->execute([':email' => $email]);
echo json_encode(['approved' => (bool) $stmt->fetch()]);
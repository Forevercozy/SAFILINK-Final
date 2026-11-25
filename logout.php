<?php
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);
session_start();
session_unset();
session_destroy();
header('Location: index.php');
exit;
?>
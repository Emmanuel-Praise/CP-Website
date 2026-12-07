<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS, PUT, DELETE");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Origin, Accept");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Use the same PDO connection and deployment-specific credentials as the main app.
// Keeping an independent localhost/root connection here made messaging fail online.
require_once dirname(__DIR__) . '/includes/db.php';
$pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("SET SESSION character_set_connection = utf8mb4");
$pdo->exec("SET SESSION collation_connection = utf8mb4_unicode_ci");

// Set Cloudinary credentials in the hosting environment; keep them out of Git.
define('CLOUDINARY_CLOUD_NAME', (string)(getenv('CLOUDINARY_CLOUD_NAME') ?: ''));
define('CLOUDINARY_API_KEY', (string)(getenv('CLOUDINARY_API_KEY') ?: ''));
define('CLOUDINARY_API_SECRET', (string)(getenv('CLOUDINARY_API_SECRET') ?: ''));

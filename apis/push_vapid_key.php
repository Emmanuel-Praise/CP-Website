<?php
// GET — returns the VAPID public key (safe to expose).
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../includes/push_config.php';
echo json_encode(['ok' => true, 'publicKey' => PUSH_VAPID_PUBLIC_KEY]);

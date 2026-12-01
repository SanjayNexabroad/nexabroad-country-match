<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('nexa_countrymatch');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once dirname(__DIR__, 2) . '/private_config/central-identity.php';
$row = nx_consume_countrymatch_handoff(nx_parent_pdo(), (string)($_GET['token'] ?? ''));
if (!$row) {
    http_response_code(403);
    exit('This Country Match sign-in link is invalid or expired.');
}

session_regenerate_id(true);
$_SESSION['cm_student_id'] = (string)$row['public_student_id'];
$_SESSION['cm_student_db_id'] = (int)$row['student_id'];
$_SESSION['cm_central_authenticated_at'] = time();
header('Location: ' . (string)$row['return_path'], true, 303);
exit;
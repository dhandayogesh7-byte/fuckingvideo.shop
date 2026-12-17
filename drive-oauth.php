<?php
declare(strict_types=1);

require __DIR__ . '/platform.php';
require __DIR__ . '/drive.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('Content-Type: text/plain; charset=utf-8');
if (!secure_connection() || !community_available()) {
    http_response_code(403);
    exit('HTTPS is required.');
}
start_session();
if ((user()['role'] ?? null) !== 'admin') {
    http_response_code(403);
    exit('Sign in to the website as an administrator first.');
}

try {
    $config = drive_config();
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['state'])) {
        $state = $_SESSION['drive_oauth'] ?? null;
        unset($_SESSION['drive_oauth']);
        if (!$state || $state['expires'] < time() || !is_string($_GET['state'])
            || !hash_equals($state['value'], $_GET['state']) || !is_string($_GET['code'] ?? null)) {
            throw new RuntimeException('Authorization was declined or the request expired.');
        }
        $tokens = drive_token_request($config, [
            'grant_type' => 'authorization_code', 'code' => $_GET['code'],
            'redirect_uri' => DRIVE_CALLBACK, 'code_verifier' => $state['verifier'],
        ]);
        if (empty($tokens['refresh_token'])
            || !in_array(DRIVE_SCOPE, explode(' ', $tokens['scope'] ?? ''), true)) {
            throw new RuntimeException('Google did not grant offline file access.');
        }
        drive_write_private('drive-refresh-token', $tokens['refresh_token']);
        exit('Google Drive authorization saved.');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_string($_POST['csrf'] ?? null)
        && hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
        $state = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        $_SESSION['drive_oauth'] = ['value' => $state, 'verifier' => $verifier, 'expires' => time() + 600];
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => $config['client_id'], 'redirect_uri' => DRIVE_CALLBACK, 'response_type' => 'code',
            'scope' => DRIVE_SCOPE, 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state,
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986));
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(403);
        exit('Invalid request.');
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Connect Google Drive</title>';
    echo '<form method="post"><input type="hidden" name="csrf" value="'
        . htmlspecialchars($_SESSION['csrf'], ENT_QUOTES, 'UTF-8')
        . '"><button>Connect Google Drive</button></form></html>';
} catch (RuntimeException $error) {
    http_response_code(503);
    exit($error->getMessage());
}

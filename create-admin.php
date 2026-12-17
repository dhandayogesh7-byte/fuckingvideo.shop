<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/platform.php';

[$script, $username, $email] = array_pad($argv, 3, '');
if (!preg_match('/^[a-zA-Z0-9_]{3,24}$/D', $username) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage: php create-admin.php USERNAME EMAIL (reads the password from standard input)\n");
    exit(1);
}

$password = rtrim((string)fgets(STDIN), "\r\n");
if (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
    fwrite(STDERR, "Use a password between 12 and 72 bytes.\n");
    exit(1);
}

$result = query("INSERT INTO users (username, email, password_hash, role, created_at)
    VALUES (?, ?, ?, 'admin', ?) ON CONFLICT DO NOTHING",
    [$username, $email, password_hash($password, PASSWORD_DEFAULT), time()]);

if ($result->rowCount() !== 1) {
    fwrite(STDERR, "That username or email is already registered.\n");
    exit(1);
}

echo "Administrator created.\n";

<?php
declare(strict_types=1);

require __DIR__ . '/platform.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

if (!community_available()) {
    http_response_code(403);
    exit('HTTPS is required for administrator setup.');
}

try {
    $tokenFile = private_directory() . '/install-token.sha256';
    if (!is_file($tokenFile) || time() - (int)filemtime($tokenFile) > 86400
        || query("SELECT 1 FROM users WHERE role = 'admin' LIMIT 1")->fetchColumn()) {
        http_response_code(404);
        exit('Administrator setup is unavailable.');
    }

    start_session();
    $message = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_POST['token'] ?? null;
        $username = $_POST['username'] ?? null;
        $email = $_POST['email'] ?? null;
        $password = $_POST['password'] ?? null;
        $csrf = $_POST['csrf'] ?? null;
        if (!is_string($csrf) || !hash_equals($_SESSION['csrf'], $csrf)
            || !is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)
            || !hash_equals(trim(file_get_contents($tokenFile)), hash('sha256', $token))) {
            http_response_code(403);
            $message = 'That setup code is invalid or has expired.';
        } elseif (!is_string($username) || !preg_match('/^[A-Za-z0-9_]{3,24}$/D', $username)
            || !is_string($email) || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || !is_string($password) || strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
            http_response_code(422);
            $message = 'Enter a valid email, a 3–24 character username and a password of 12–72 bytes.';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $created = query("INSERT OR IGNORE INTO users (username, email, password_hash, role, created_at)
                SELECT ?, ?, ?, 'admin', ? WHERE NOT EXISTS (SELECT 1 FROM users WHERE role = 'admin')
                RETURNING id", [$username, $email, $hash, time()])->fetchColumn();
            if ($created) {
                @unlink($tokenFile);
                session_regenerate_id(true);
                $_SESSION['user_id'] = $created;
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                header('Location: ./', true, 303);
                exit;
            }
            http_response_code(409);
            $message = 'That username or email is already in use, or an administrator has already been created.';
        }
    }
} catch (Throwable $error) {
    error_log('FuckingVideo setup: ' . $error->getMessage());
    http_response_code(500);
    exit('Administrator setup could not start.');
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>Administrator setup · FuckingVideo</title>
  <link rel="stylesheet" href="styles.css?v=4">
</head>
<body>
  <main class="shell library">
    <section class="empty setup-card">
      <h1>Create your administrator account</h1>
      <form method="post" class="stack">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf'], ENT_QUOTES, 'UTF-8') ?>">
        <label>One-time setup code<input type="password" name="token" minlength="64" maxlength="64" autocomplete="off" required></label>
        <label>Username<input name="username" minlength="3" maxlength="24" pattern="[A-Za-z0-9_]{3,24}" autocomplete="username" required></label>
        <label>Email<input type="email" name="email" maxlength="254" autocomplete="email" required></label>
        <label>New password<input type="password" name="password" minlength="12" maxlength="72" autocomplete="new-password" required></label>
        <?php if ($message !== ''): ?>
          <p role="alert"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <button type="submit" class="primary">Create administrator</button>
      </form>
    </section>
  </main>
</body>
</html>

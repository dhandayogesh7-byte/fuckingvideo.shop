<?php
declare(strict_types=1);
require __DIR__ . '/platform.php';
require __DIR__ . '/youtube.php';
require __DIR__ . '/drive.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function respond(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}

function reject(string $message, int $status = 422): never
{
    respond(['error' => $message], $status);
}

function field(array $input, string $name, int $limit, bool $required = true): string
{
    $raw = $input[$name] ?? '';
    if (!is_string($raw) || strlen($raw) > $limit || !preg_match('//u', $raw)) {
        reject("Invalid $name.");
    }
    $value = trim($raw);
    if ($required && $value === '') {
        reject("Enter a $name.");
    }
    return $value;
}

function throttle(string $scope, string $subject, int $limit, int $window): void
{
    $period = intdiv(time(), $window) * $window;
    $result = query('INSERT INTO rate_limits VALUES (?, ?, ?, 1)
        ON CONFLICT (scope, subject, window) DO UPDATE SET attempts = attempts + 1
        RETURNING attempts', [$scope, hash('sha256', $subject), $period]);
    if ((int)$result->fetchColumn() > $limit) {
        reject('Too many attempts. Try again later.', 429);
    }
}

function find_video(mixed $id, ?array $account, bool $publicOnly = false): array
{
    if (!is_string($id) || !preg_match('/^[a-z0-9-]{1,64}$/D', $id)) {
        reject('Video not found.', 404);
    }
    $row = query('SELECT v.*, u.username FROM videos v LEFT JOIN users u ON u.id = v.owner_id WHERE v.id = ?', [$id])->fetch();
    if (!$row || ($row['status'] !== 'approved' && ($publicOnly || !$account
        || ($account['role'] !== 'admin' && $account['id'] !== $row['owner_id'])))) {
        reject('Video not found.', 404);
    }
    return $row;
}

function discussion(string $id, ?array $account): array
{
    return [
        'comments' => query('SELECT c.id, c.body, c.created_at, u.username FROM comments c
            JOIN users u ON u.id = c.user_id WHERE c.video_id = ? AND c.removed = 0
            ORDER BY c.id DESC LIMIT 100', [$id])->fetchAll(),
        'likes' => (int)query('SELECT COUNT(*) FROM likes WHERE video_id = ?', [$id])->fetchColumn(),
        'liked' => $account !== null && (bool)query('SELECT 1 FROM likes WHERE video_id = ? AND user_id = ?', [$id, $account['id']])->fetchColumn(),
    ];
}

function upload_size(array $file, int $limit): string
{
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        reject('The file exceeds the server upload limit.', 413);
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        reject('Choose a file and try uploading again.');
    }
    if ($file['size'] <= 0 || $file['size'] > $limit) {
        reject('The file is empty or exceeds the upload limit.', 413);
    }
    return $file['tmp_name'];
}

function upload_chunk(array $account): never
{
    $id = $_POST['id'] ?? '';
    $offset = filter_var($_POST['offset'] ?? null, FILTER_VALIDATE_INT);
    $total = filter_var($_POST['total'] ?? null, FILTER_VALIDATE_INT);
    if (!is_string($id) || !preg_match('/^[a-f0-9-]{36}$/D', $id)
        || $offset === false || $offset < 0 || $total === false || $total <= $offset
        || $total > video_upload_limit()) {
        reject('Invalid video upload part.');
    }
    $chunk = upload_size($_FILES['chunk'] ?? ['error' => UPLOAD_ERR_NO_FILE], 8 * 1024 * 1024);
    $size = filesize($chunk);
    if ($size > $total - $offset) {
        reject('The upload part exceeds the declared video size.');
    }
    $directory = private_directory() . '/upload-parts';
    if (!is_dir($directory) && !mkdir($directory, 0700) && !is_dir($directory)) {
        throw new RuntimeException('Could not prepare private upload storage.');
    }
    $base = $directory . '/' . (int)$account['id'];
    $lock = fopen("$base.lock", 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Could not lock the pending upload.');
    }
    $path = "$base.part";
    $ticket = "$base.ticket";
    if ($offset === 0) {
        throttle('upload-parts-start', (string)$account['id'], 12, 3600);
        if (file_put_contents($ticket, "$id:$total") === false || !move_uploaded_file($chunk, $path)) {
            throw new RuntimeException('Could not stage the first video part.');
        }
    } else {
        clearstatcache(true, $path);
        if (!is_file($path) || filemtime($path) < time() - 3600
            || !is_file($ticket) || file_get_contents($ticket) !== "$id:$total"
            || filesize($path) !== $offset) {
            reject('The upload parts are out of sequence. Start the upload again.', 409);
        }
        $source = fopen($chunk, 'rb');
        $target = fopen($path, 'ab');
        if (!$source || !$target || stream_copy_to_stream($source, $target) !== $size) {
            throw new RuntimeException('Could not append the video part.');
        }
        fclose($source);
        fclose($target);
    }
    $next = $offset + $size;
    if ($next === $total) {
        register_shutdown_function(static function () use ($path, $ticket, $lock): void {
            if (is_file($path)) {
                unlink($path);
            }
            unlink($ticket);
            fclose($lock);
        });
        submit_upload($account, $path);
    }
    fclose($lock);
    respond(['offset' => $next]);
}

function submit_upload(array $account, ?string $assembled = null): never
{
    throttle('upload', (string)$account['id'], 8, 3600);
    $limit = video_upload_limit();
    $postLimit = php_ini_bytes('post_max_size');
    if ($limit === 0) {
        reject('Uploads are unavailable on the server.', 503);
    }
    if (!isset($_FILES['video']) && $postLimit > 0 && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $postLimit) {
        reject('The request exceeds the server upload limit.', 413);
    }
    $title = field($_POST, 'title', 120);
    $genre = field($_POST, 'genre', 30);
    $description = field($_POST, 'description', 1000, false);
    $duration = filter_var($_POST['duration'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 86400]]);
    if (!in_array($genre, GENRES, true) || $duration === false) {
        reject('Select a valid category and video.');
    }
    $video = $assembled ?? upload_size($_FILES['video'] ?? ['error' => UPLOAD_ERR_NO_FILE], $limit);
    $fileType = new finfo(FILEINFO_MIME_TYPE);
    $mime = $fileType->file($video);
    $extensions = ['video/mp4' => 'mp4', 'video/webm' => 'webm'];
    if (!isset($extensions[$mime])) {
        reject('Upload an MP4 or WebM video.');
    }
    $poster = null;
    $posterMime = null;
    if (isset($_FILES['poster']) && $_FILES['poster']['error'] !== UPLOAD_ERR_NO_FILE) {
        $poster = upload_size($_FILES['poster'], MAX_POSTER_BYTES);
        $image = @getimagesize($poster);
        if (!$image || $image[0] > 4096 || $image[1] > 4096) {
            reject('Choose a valid thumbnail up to 4096 × 4096 pixels.');
        }
        $posterMime = $image['mime'];
        if (!in_array($posterMime, ['image/jpeg', 'image/png', 'image/webp'], true)
            || $fileType->file($poster) !== $posterMime) {
            reject('Use a JPEG, PNG or WebP thumbnail.');
        }
    }
    $id = bin2hex(random_bytes(16));
    $filename = $id . '.' . $extensions[$mime];
    $posterName = $poster ? "$id.poster" : null;
    $directory = private_directory() . '/media/';
    if (!is_dir($directory) && !mkdir($directory, 0700) && !is_dir($directory)) {
        throw new RuntimeException('Could not create private media storage.');
    }
    $database = db();
    $useDrive = is_file(private_directory() . '/drive-uploads-enabled');
    $driveId = null;
    $transaction = false;
    try {
        if ($useDrive) {
            $pending = query("SELECT COUNT(*) FROM videos WHERE owner_id = ? AND status = 'pending'", [$account['id']])->fetchColumn();
            if ((int)$pending >= 5) {
                reject('You already have five videos waiting for review.', 409);
            }
            $driveId = drive_store_video($video, $filename, $mime);
        }
        $database->exec('BEGIN IMMEDIATE');
        $transaction = true;
        $pending = query("SELECT COUNT(*) FROM videos WHERE owner_id = ? AND status = 'pending'", [$account['id']])->fetchColumn();
        if ((int)$pending >= 5) {
            $database->exec('ROLLBACK');
            if ($driveId !== null) {
                drive_trash_video($driveId);
            }
            reject('You already have five videos waiting for review.', 409);
        }
        if ((!$useDrive && !($assembled === null
                ? move_uploaded_file($video, $directory . $filename)
                : rename($video, $directory . $filename)))
            || ($poster && !move_uploaded_file($poster, $directory . $posterName))) {
            throw new RuntimeException('Could not store the upload.');
        }
        query('INSERT INTO videos (id, owner_id, title, genre, description, duration, year, filename, mime,
            poster, poster_mime, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $id, $account['id'], $title, $genre, $description, $duration, (int)gmdate('Y'), $driveId === null ? $filename : "drive:$driveId",
            $mime, $posterName, $posterMime, 'pending', time(),
        ]);
        $database->exec('COMMIT');
    } catch (Throwable $error) {
        if ($transaction) {
            $database->exec('ROLLBACK');
        }
        if ($driveId !== null) {
            drive_trash_video($driveId);
        }
        @unlink($directory . $filename);
        if ($posterName) {
            @unlink($directory . $posterName);
        }
        throw $error;
    }
    respond(['video' => video_info(find_video($id, $account))], 201);
}

function admin_dashboard(): array
{
    return [
        'pending' => array_map('video_info', query("SELECT v.*, u.username FROM videos v
            JOIN users u ON u.id = v.owner_id WHERE v.status = 'pending' ORDER BY v.rowid")->fetchAll()),
        'reports' => query("SELECT r.id, r.video_id, r.comment_id, r.reason, r.details, r.created_at,
            v.title, v.status AS video_status, u.username, c.body AS comment
            FROM reports r JOIN videos v ON r.video_id = v.id JOIN users u ON r.user_id = u.id
            LEFT JOIN comments c ON c.id = r.comment_id WHERE r.status = 'open' ORDER BY r.id")->fetchAll(),
    ];
}

try {
    $action = $_GET['action'] ?? 'bootstrap';
    $method = $_SERVER['REQUEST_METHOD'];
    $available = community_available();
    if ($available && !in_array($action, ['media', 'poster', 'youtube'], true)) {
        start_session();
    }
    $account = user();
    if (in_array($action, ['media', 'poster'], true)) {
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            reject('Method not allowed.', 405);
        }
        $id = $_GET['id'] ?? '';
        if (is_string($id) && $available && isset($_COOKIE['fvideo_session'])
            && query("SELECT 1 FROM videos WHERE id = ? AND status = 'pending'", [$id])->fetchColumn()) {
            start_session();
            $account = user();
        }
        $film = find_video($id, $account);
        if (!in_array($film['status'], ['approved', 'pending'], true)) {
            reject('Video not found.', 404);
        }
        media_file($film, $action === 'poster');
    }
    if ($method === 'GET') {
        if ($action === 'bootstrap') {
            respond(['films' => catalog(), 'genres' => GENRES, 'account' => $account,
                'community' => $available, 'csrf' => $_SESSION['csrf'] ?? null,
                'youtube' => youtube_key() !== null, 'videoUploadBytes' => video_upload_limit()]);
        }
        if ($action === 'youtube') {
            if (($_COOKIE['fvideo_youtube_consent'] ?? '') !== '1') {
                reject('Accept the YouTube privacy terms to load suggestions.', 403);
            }
            $key = youtube_key();
            if (!$key) {
                respond(['videos' => []]);
            }
            try {
                respond(['videos' => youtube_popular($key)]);
            } catch (RuntimeException) {
                reject('YouTube suggestions are temporarily unavailable.', 503);
            }
        }
        if ($action === 'details') {
            $row = find_video($_GET['id'] ?? '', $account);
            $payload = ['video' => video_info($row), 'comments' => [], 'likes' => 0, 'liked' => false];
            if ($row['status'] === 'approved') {
                $payload = array_replace($payload, discussion($row['id'], $account));
                $payload['video']['likes'] = $payload['likes'];
            }
            respond($payload);
        }
        if ($action === 'profile') {
            $username = $_GET['username'] ?? '';
            if (!is_string($username) || strlen($username) > 24) {
                reject('Profile not found.', 404);
            }
            $profile = query('SELECT id, username, bio, created_at FROM users WHERE username = ?', [$username])->fetch();
            if (!$profile) {
                reject('Profile not found.', 404);
            }
            $own = $account && $account['id'] === $profile['id'];
            $uploads = query("SELECT v.*, u.username FROM videos v JOIN users u ON u.id = v.owner_id
                WHERE owner_id = ? AND (status = 'approved' OR ?) ORDER BY v.rowid DESC", [$profile['id'], (int)$own])->fetchAll();
            unset($profile['id']);
            respond(['profile' => $profile, 'own' => (bool)$own, 'uploads' => array_map('video_info', $uploads)]);
        }
        if ($action === 'admin' && ($account['role'] ?? null) === 'admin') {
            respond(admin_dashboard());
        }
        reject('Page not found.', 404);
    }
    if ($method !== 'POST') {
        reject('Method not allowed.', 405);
    }
    if (!$available) {
        reject('HTTPS is required for this action.', 403);
    }
    if (!hash_equals($_SESSION['csrf'], (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        reject('Your session expired. Reload the page and try again.', 403);
    }
    $input = in_array($action, ['upload', 'upload-chunk'], true) ? $_POST : json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        reject('Invalid request.', 400);
    }

    if (in_array($action, ['register', 'login'], true)) {
        throttle($action, $_SERVER['REMOTE_ADDR'] ?? '', $action === 'login' ? 20 : 8, 900);
        $email = field($input, 'email', 254);
        $password = $input['password'] ?? null;
        if (!is_string($password) || strlen($password) > 72 || str_contains($password, "\0")) {
            reject('Use a password between 12 and 72 bytes.');
        }
        if ($action === 'register') {
            $username = field($input, 'username', 24);
            if (!preg_match('/^[a-zA-Z0-9_]{3,24}$/D', $username) || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 12) {
                reject('Use a valid email, a 3–24 character username and a password of at least 12 characters.');
            }
            $registered = query('INSERT INTO users (username, email, password_hash, created_at)
                VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING RETURNING id', [$username, $email, password_hash($password, PASSWORD_DEFAULT), time()])->fetchColumn();
            if (!$registered) {
                reject('That email or username is already registered.', 409);
            }
            $id = $registered;
        } else {
            $found = query('SELECT id, password_hash FROM users WHERE email = ?', [$email])->fetch();
            $hash = $found['password_hash'] ?? '$2y$12$JgnjUaEVyG4UfP14Suhw7OYsk2UlECmpdlYs8N/mtv0iWeVE14T5q';
            if (!password_verify($password, $hash) || !$found) {
                reject('Email or password is incorrect.', 401);
            }
            $id = $found['id'];
            if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
                query('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $id]);
            }
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = $id;
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        respond(['account' => user(), 'csrf' => $_SESSION['csrf']]);
    }
    if ($action === 'view') {
        $film = find_video($input['id'] ?? '', $account, true);
        $now = time();
        $database = db();
        $database->beginTransaction();
        try {
            $changed = query('INSERT INTO view_events VALUES (?, ?, ?) ON CONFLICT (video_id, visitor)
                DO UPDATE SET last_view = excluded.last_view WHERE view_events.last_view <= ?',
                [$film['id'], $_SESSION['visitor'], $now, $now - 1800])->rowCount();
            if ($changed) {
                query('UPDATE videos SET views = views + 1 WHERE id = ?', [$film['id']]);
            }
            $views = (int)query('SELECT views FROM videos WHERE id = ?', [$film['id']])->fetchColumn();
            $database->commit();
        } catch (Throwable $error) {
            $database->rollBack();
            throw $error;
        }
        respond(['views' => $views]);
    }
    if (!$account) {
        reject('Sign in to continue.', 401);
    }
    if ($action === 'youtube-settings') {
        if ($account['role'] !== 'admin') {
            reject('Administrator access is required.', 403);
        }
        throttle('youtube-settings', (string)$account['id'], 5, 300);
        $key = field($input, 'key', 120);
        if (!preg_match('/^[A-Za-z0-9_-]{25,120}$/D', $key)) {
            reject('Enter a valid Google API key.');
        }
        try {
            $videos = youtube_request($key);
        } catch (RuntimeException $error) {
            reject($error->getMessage(), 422);
        }
        youtube_store('youtube-api.key', $key);
        youtube_write_cache($key, $videos);
        respond(['ok' => true, 'youtube' => true]);
    }
    if ($action === 'logout') {
        unset($_SESSION['user_id']);
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        respond(['account' => null, 'csrf' => $_SESSION['csrf']]);
    }
    if ($action === 'upload') {
        submit_upload($account);
    }
    if ($action === 'upload-chunk') {
        upload_chunk($account);
    }
    if ($action === 'profile') {
        query('UPDATE users SET bio = ? WHERE id = ?', [field($input, 'bio', 500, false), $account['id']]);
        respond(['ok' => true]);
    }
    if ($action === 'moderate') {
        if ($account['role'] !== 'admin') {
            reject('Administrator access is required.', 403);
        }
        $operation = $input['operation'] ?? null;
        if (in_array($operation, ['approve', 'reject'], true)) {
            $film = find_video($input['id'] ?? '', $account);
            $status = $operation === 'approve' ? 'approved' : 'rejected';
            $update = query("UPDATE videos SET status = ? WHERE id = ? AND status = 'pending'", [$status, $film['id']]);
            if ($update->rowCount() === 0) {
                reject('This video has already been reviewed.', 409);
            }
        } elseif (in_array($operation, ['dismiss', 'remove'], true)) {
            $reportId = filter_var($input['report'] ?? null, FILTER_VALIDATE_INT);
            $report = query("SELECT * FROM reports WHERE id = ? AND status = 'open'", [$reportId ?: 0])->fetch();
            if (!$report) {
                reject('This report has already been reviewed.', 409);
            }
            if ($operation === 'dismiss') {
                query("UPDATE reports SET status = 'dismissed' WHERE id = ? AND status = 'open'", [$reportId]);
            } else {
                $database = db();
                $database->beginTransaction();
                try {
                    if ($report['comment_id']) {
                        query('UPDATE comments SET removed = 1 WHERE id = ?', [$report['comment_id']]);
                        query("UPDATE reports SET status = 'resolved' WHERE comment_id = ? AND status = 'open'", [$report['comment_id']]);
                    } else {
                        query("UPDATE videos SET status = 'removed' WHERE id = ?", [$report['video_id']]);
                        query("UPDATE reports SET status = 'resolved' WHERE video_id = ? AND status = 'open'", [$report['video_id']]);
                    }
                    $database->commit();
                } catch (Throwable $error) {
                    $database->rollBack();
                    throw $error;
                }
            }
        } else {
            reject('Choose a moderation action.');
        }
        respond(admin_dashboard());
    }

    if (in_array($action, ['like', 'comment', 'report'], true)) {
        $film = find_video($input['id'] ?? '', $account, true);
        $id = $film['id'];
        if ($action === 'like') {
            if (!is_bool($input['liked'] ?? null)) {
                reject('Choose a like state.');
            }
            if ($input['liked']) {
                query('INSERT OR IGNORE INTO likes VALUES (?, ?, ?)', [$id, $account['id'], time()]);
            } else {
                query('DELETE FROM likes WHERE video_id = ? AND user_id = ?', [$id, $account['id']]);
            }
            respond(discussion($id, $account));
        }
        if ($action === 'comment') {
            throttle('comment', (string)$account['id'], 15, 600);
            query('INSERT INTO comments (video_id, user_id, body, created_at) VALUES (?, ?, ?, ?)',
                [$id, $account['id'], field($input, 'comment', 1000), time()]);
            respond(discussion($id, $account), 201);
        }
        throttle('report', (string)$account['id'], 10, 600);
        $reason = field($input, 'reason', 40);
        if (!in_array($reason, ['Spam', 'Copyright', 'Inappropriate content', 'Harassment', 'Other'], true)) {
            reject('Choose a report reason.');
        }
        $comment = $input['comment'] ?? null;
        if ($comment !== null && (!is_int($comment) || !query(
            'SELECT 1 FROM comments WHERE id = ? AND video_id = ? AND removed = 0', [$comment, $id]
        )->fetchColumn())) {
            reject('Comment not found.', 404);
        }
        $report = query('INSERT OR IGNORE INTO reports (video_id, comment_id, user_id, reason, details, created_at)
            VALUES (?, ?, ?, ?, ?, ?)', [$id, $comment, $account['id'], $reason, field($input, 'details', 1000, false), time()]);
        if ($report->rowCount() === 0) {
            reject('You already have an open report for this item.', 409);
        }
        respond(['ok' => true], 201);
    }
    reject('Page not found.', 404);
} catch (Throwable $error) {
    error_log('FuckingVideo: ' . $error->getMessage());
    reject('The server could not complete the request. Try again later.', 500);
}

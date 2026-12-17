<?php
declare(strict_types=1);

const GENRES = ['Sci-fi', 'Fantasy', 'Comedy', 'Action', 'Drama', 'Horror', 'Music', 'Other'];
const MAX_VIDEO_BYTES = 500 * 1024 * 1024;
const MAX_POSTER_BYTES = 5 * 1024 * 1024;

function php_ini_bytes(string $directive): int
{
    $value = trim((string)ini_get($directive));
    if (function_exists('ini_parse_quantity')) {
        return ini_parse_quantity($value);
    }
    if (!preg_match('/^([+-]?\d+)\s*([KMG]?)$/iD', $value, $matches)) {
        return 0;
    }
    $multiplier = match (strtoupper($matches[2])) {
        'K' => 1024,
        'M' => 1024 ** 2,
        'G' => 1024 ** 3,
        default => 1,
    };
    return (int)((int)$matches[1] * $multiplier);
}

function video_upload_limit(): int
{
    if (!ini_get('file_uploads')) {
        return 0;
    }
    $fileLimit = php_ini_bytes('upload_max_filesize');
    $postLimit = php_ini_bytes('post_max_size');
    $maxVideoFromPost = $postLimit > 0 ? max(0, $postLimit - MAX_POSTER_BYTES - 1024 * 1024) : MAX_VIDEO_BYTES;
    return min(MAX_VIDEO_BYTES, $fileLimit > 0 ? $fileLimit : MAX_VIDEO_BYTES, $maxVideoFromPost);
}

function private_directory(): string
{
    static $directory;
    if ($directory !== null) {
        return $directory;
    }
    $path = getenv('FVIDEO_DATA_DIR') ?: dirname(__DIR__) . '/fuckingvideo-private';
    if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
        throw new RuntimeException('Could not create the private data folder.');
    }
    $directory = realpath($path);
    $webRoot = realpath(($_SERVER['DOCUMENT_ROOT'] ?? '') ?: __DIR__);
    if (!$directory || !$webRoot || $directory === $webRoot
        || str_starts_with($directory . DIRECTORY_SEPARATOR, $webRoot . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('The data folder must be outside the document root.');
    }
    return $directory;
}

function db(): PDO
{
    static $database;
    if ($database instanceof PDO) {
        return $database;
    }
    $database = new PDO('sqlite:' . private_directory() . '/site.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $database->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;');
    $database->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY,
            username TEXT NOT NULL COLLATE NOCASE UNIQUE,
            email TEXT NOT NULL COLLATE NOCASE UNIQUE,
            password_hash TEXT NOT NULL,
            bio TEXT NOT NULL DEFAULT '',
            role TEXT NOT NULL DEFAULT 'member' CHECK (role IN ('member', 'admin')),
            created_at INTEGER NOT NULL
        );
        CREATE TABLE IF NOT EXISTS videos (
            id TEXT PRIMARY KEY,
            owner_id INTEGER REFERENCES users(id),
            title TEXT NOT NULL,
            genre TEXT NOT NULL,
            description TEXT NOT NULL DEFAULT '',
            duration INTEGER NOT NULL,
            year INTEGER NOT NULL,
            source TEXT,
            studio TEXT,
            filename TEXT,
            mime TEXT,
            poster TEXT,
            poster_mime TEXT,
            status TEXT NOT NULL CHECK (status IN ('pending', 'approved', 'rejected', 'removed')),
            created_at INTEGER NOT NULL,
            views INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE IF NOT EXISTS likes (
            video_id TEXT NOT NULL REFERENCES videos(id),
            user_id INTEGER NOT NULL REFERENCES users(id),
            created_at INTEGER NOT NULL,
            PRIMARY KEY (video_id, user_id)
        );
        CREATE TABLE IF NOT EXISTS comments (
            id INTEGER PRIMARY KEY,
            video_id TEXT NOT NULL REFERENCES videos(id),
            user_id INTEGER NOT NULL REFERENCES users(id),
            body TEXT NOT NULL,
            created_at INTEGER NOT NULL,
            removed INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE IF NOT EXISTS reports (
            id INTEGER PRIMARY KEY,
            video_id TEXT NOT NULL REFERENCES videos(id),
            comment_id INTEGER REFERENCES comments(id),
            user_id INTEGER NOT NULL REFERENCES users(id),
            reason TEXT NOT NULL,
            details TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'resolved', 'dismissed')),
            created_at INTEGER NOT NULL
        );
        CREATE UNIQUE INDEX IF NOT EXISTS open_report_once
            ON reports(user_id, video_id, COALESCE(comment_id, 0)) WHERE status = 'open';
        CREATE TABLE IF NOT EXISTS view_events (
            video_id TEXT NOT NULL REFERENCES videos(id),
            visitor TEXT NOT NULL,
            last_view INTEGER NOT NULL,
            PRIMARY KEY (video_id, visitor)
        );
        CREATE TABLE IF NOT EXISTS rate_limits (
            scope TEXT NOT NULL,
            subject TEXT NOT NULL,
            window INTEGER NOT NULL,
            attempts INTEGER NOT NULL,
            PRIMARY KEY (scope, subject, window)
        );
        CREATE TABLE IF NOT EXISTS settings (name TEXT PRIMARY KEY, value TEXT NOT NULL);
        CREATE INDEX IF NOT EXISTS video_status ON videos(status, created_at);
        CREATE INDEX IF NOT EXISTS video_comments ON comments(video_id, removed, created_at);
        CREATE INDEX IF NOT EXISTS comments_by_author ON comments(user_id, created_at);
        CREATE INDEX IF NOT EXISTS reports_status ON reports(status, created_at);
        SQL);
    if (!$database->query("SELECT 1 FROM settings WHERE name = 'catalog-seeded'")->fetchColumn()) {
        seed_catalog($database);
    }
    return $database;
}

function seed_catalog(PDO $database): void
{
    $entries = json_decode(file_get_contents(__DIR__ . '/catalog.json'), true, 512, JSON_THROW_ON_ERROR);
    $insert = $database->prepare('INSERT OR IGNORE INTO videos
        (id, title, genre, duration, year, source, studio, status, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $database->beginTransaction();
    try {
        foreach ($entries as $film) {
            [$minutes, $seconds] = explode(':', $film['time']);
            $insert->execute([
                $film['id'], $film['title'], $film['genre'], (int)$minutes * 60 + (int)$seconds,
                $film['year'], $film['media'], $film['studio'] ?? 'Blender Studio', 'approved',
                strtotime($film['year'] . '-01-01 UTC'),
            ]);
        }
        $database->exec("INSERT OR IGNORE INTO settings VALUES ('catalog-seeded', '1')");
        $database->commit();
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }
}

function query(string $sql, array $parameters = []): PDOStatement
{
    $statement = db()->prepare($sql);
    $statement->execute($parameters);
    return $statement;
}

function secure_connection(): bool
{
    return in_array(strtolower((string)($_SERVER['HTTPS'] ?? '')), ['on', '1'], true);
}

function community_available(): bool
{
    $local = PHP_SAPI === 'cli-server' && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    return secure_connection() || $local;
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $directory = private_directory() . '/sessions';
    if (!is_dir($directory) && !mkdir($directory, 0700) && !is_dir($directory)) {
        throw new RuntimeException('Session storage is unavailable.');
    }
    session_save_path($directory);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('fvideo_session');
    session_set_cookie_params([
        'path' => '/', 'httponly' => true, 'secure' => secure_connection(), 'samesite' => 'Lax',
    ]);
    session_start();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    $_SESSION['visitor'] ??= bin2hex(random_bytes(24));
}

function user(): ?array
{
    $id = $_SESSION['user_id'] ?? null;
    return $id === null ? null : (query('SELECT id, username, role FROM users WHERE id = ?', [$id])->fetch() ?: null);
}

function video_info(array $row): array
{
    $id = $row['id'];
    $studioFilm = $row['source'] !== null;
    return [
        'id' => $id, 'title' => $row['title'], 'genre' => $row['genre'], 'year' => (int)$row['year'],
        'description' => $row['description'], 'duration' => (int)$row['duration'],
        'time' => (int)$row['duration'] > 0 ? sprintf('%d:%02d', intdiv((int)$row['duration'], 60), (int)$row['duration'] % 60) : '',
        'studio' => $row['studio'], 'username' => $row['username'] ?? null, 'status' => $row['status'],
        'views' => (int)$row['views'], 'likes' => (int)($row['likes'] ?? 0),
        'trending' => (int)($row['trending'] ?? 0), 'created' => (int)$row['created_at'],
        'thumbnail' => $studioFilm ? "assets/$id.webp" : ($row['poster'] ? "api.php?action=poster&id=$id" : null),
        'playback' => $studioFilm
            ? "https://video.blender.org/download/web-videos/{$row['source']}.mp4"
            : "api.php?action=media&id=$id",
        'credit' => $studioFilm ? "https://studio.blender.org/projects/$id/" : null,
    ];
}

function catalog(): array
{
    $week = time() - 7 * 86400;
    $rows = query("SELECT v.*, u.username,
        (SELECT COUNT(*) FROM likes WHERE video_id = v.id) AS likes,
        ((SELECT COUNT(*) FROM view_events WHERE video_id = v.id AND last_view >= ?)
        + 3 * (SELECT COUNT(*) FROM likes WHERE video_id = v.id AND created_at >= ?)
        + 2 * (SELECT COUNT(*) FROM comments WHERE video_id = v.id AND removed = 0 AND created_at >= ?)) AS trending
        FROM videos v LEFT JOIN users u ON u.id = v.owner_id
        WHERE v.status = 'approved' ORDER BY v.rowid", [$week, $week, $week])->fetchAll();
    return array_map('video_info', $rows);
}

function media_file(array $film, bool $poster): never
{
    $filename = $film[$poster ? 'poster' : 'filename'];
    $mime = $film[$poster ? 'poster_mime' : 'mime'];
    if (!$poster && is_string($filename) && str_starts_with($filename, 'drive:')) {
        drive_stream_video(substr($filename, 6), $mime);
    }
    $file = $filename ? private_directory() . '/media/' . basename($filename) : null;
    if (!$file || !is_file($file) || !($stream = fopen($file, 'rb'))) {
        http_response_code(404);
        exit;
    }
    $size = filesize($file);
    $start = 0;
    $end = $size - 1;
    $range = $_SERVER['HTTP_RANGE'] ?? '';
    if ($range !== '') {
        $valid = preg_match('/^bytes=(\d*)-(\d*)$/D', $range, $parts)
            && ($parts[1] !== '' || (int)$parts[2] > 0);
        if ($valid) {
            if ($parts[1] === '') {
                $start = max(0, $size - (int)$parts[2]);
            } else {
                $start = (int)$parts[1];
                if ($parts[2] !== '') {
                    $end = min($end, (int)$parts[2]);
                }
            }
        }
        if (!$valid || $start > $end || $start >= $size) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            fclose($stream);
            exit;
        }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    session_write_close();
    header('Cache-Control: private, no-store');
    header('Accept-Ranges: bytes');
    header("Content-Type: $mime");
    header('Content-Length: ' . ($end - $start + 1));
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
        fseek($stream, $start);
        for ($remaining = $end - $start + 1; $remaining > 0 && !feof($stream) && !connection_aborted();) {
            $chunk = fread($stream, min(65536, $remaining));
            if ($chunk === false || $chunk === '') {
                break;
            }
            echo $chunk;
            $remaining -= strlen($chunk);
        }
    }
    fclose($stream);
    exit;
}

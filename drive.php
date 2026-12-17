<?php
declare(strict_types=1);

const DRIVE_CALLBACK = 'https://fuckingvideo.shop/drive-oauth.php';
const DRIVE_SCOPE = 'https://www.googleapis.com/auth/drive.file';

function drive_config(): array
{
    $path = private_directory() . '/drive-client.json';
    $config = is_file($path) ? (json_decode((string)file_get_contents($path), true)['web'] ?? []) : [];
    if (empty($config['client_id']) || empty($config['client_secret'])
        || !in_array(DRIVE_CALLBACK, $config['redirect_uris'] ?? [], true)) {
        throw new RuntimeException('The private Google OAuth client configuration is missing or invalid.');
    }
    return $config;
}

function drive_write_private(string $name, string $contents): void
{
    $directory = private_directory();
    $temporary = tempnam($directory, 'drive-');
    if ($temporary === false) {
        throw new RuntimeException('Could not prepare private Drive storage.');
    }
    try {
        if (!chmod($temporary, 0600) || file_put_contents($temporary, $contents) !== strlen($contents)
            || !rename($temporary, $directory . '/' . $name)) {
            throw new RuntimeException('Could not save the private Drive configuration.');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function drive_token_request(array $config, array $fields): array
{
    $curl = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields + [
            'client_id' => $config['client_id'], 'client_secret' => $config['client_secret'],
        ]),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 25,
    ]);
    $response = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $tokens = is_string($response) ? json_decode($response, true) : null;
    if ($status !== 200 || empty($tokens['access_token'])) {
        throw new RuntimeException('Google Drive authorization failed. Check the Google account and OAuth setup.');
    }
    return $tokens;
}

function drive_access_token(): string
{
    static $token;
    if ($token === null) {
        $path = private_directory() . '/drive-refresh-token';
        $refresh = is_file($path) ? trim((string)file_get_contents($path)) : '';
        if ($refresh === '') {
            throw new RuntimeException('Google Drive has not been connected.');
        }
        $token = drive_token_request(drive_config(), [
            'grant_type' => 'refresh_token', 'refresh_token' => $refresh,
        ])['access_token'];
    }
    return $token;
}

function drive_store_video(string $path, string $name, string $mime): string
{
    $token = drive_access_token();
    $size = filesize($path);
    $checksum = md5_file($path);
    $location = '';
    $curl = curl_init('https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id,size,md5Checksum');
    curl_setopt_array($curl, [
        CURLOPT_POSTFIELDS => json_encode(['name' => $name], JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => [
            "Authorization: Bearer $token", 'Content-Type: application/json',
            "X-Upload-Content-Type: $mime", "X-Upload-Content-Length: $size",
        ],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 25,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$location): int {
            if (str_starts_with(strtolower($line), 'location:')) {
                $location = trim(substr($line, 9));
            }
            return strlen($line);
        },
    ]);
    curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($status !== 200 || !str_starts_with($location, 'https://www.googleapis.com/upload/drive/')) {
        throw new RuntimeException('Google Drive could not start the video upload.');
    }
    $stream = fopen($path, 'rb');
    if (!$stream) {
        throw new RuntimeException('Could not read the video.');
    }
    try {
        $curl = curl_init($location);
        curl_setopt_array($curl, [
            CURLOPT_UPLOAD => true, CURLOPT_INFILE => $stream, CURLOPT_INFILESIZE => $size,
            CURLOPT_HTTPHEADER => ["Authorization: Bearer $token", "Content-Type: $mime"],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 480,
        ]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
    } finally {
        fclose($stream);
    }
    $file = is_string($body) ? json_decode($body, true) : null;
    if (!in_array($status, [200, 201], true) || empty($file['id'])
        || (int)($file['size'] ?? 0) !== $size || ($file['md5Checksum'] ?? '') !== $checksum) {
        throw new RuntimeException('Google Drive did not confirm the complete video upload.');
    }
    return $file['id'];
}

function drive_stream_video(string $id, string $mime): never
{
    session_write_close();
    $token = drive_access_token();
    $curl = curl_init('https://www.googleapis.com/drive/v3/files/' . rawurlencode($id) . '?alt=media');
    $headers = ["Authorization: Bearer $token"];
    $range = $_SERVER['HTTP_RANGE'] ?? '';
    if ($range !== '' && preg_match('/^bytes=(?:\d+-\d*|-\d+)$/D', $range)) {
        $headers[] = "Range: $range";
    }
    $status = 0;
    $responseHeaders = [];
    curl_setopt_array($curl, [
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 480,
        CURLOPT_NOBODY => $_SERVER['REQUEST_METHOD'] === 'HEAD',
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$status, &$responseHeaders): int {
            if (preg_match('/^HTTP\/\S+ (\d{3})/', $line, $match)) {
                $status = (int)$match[1];
                $responseHeaders = [];
            } elseif (preg_match('/^(Content-Length|Content-Range):\s*(.+)/i', trim($line), $match)) {
                $responseHeaders[] = $match[1] . ': ' . $match[2];
            }
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$status, &$responseHeaders, $mime): int {
            if (in_array($status, [200, 206], true)) {
                if (!headers_sent()) {
                    drive_media_headers($status, $mime, $responseHeaders);
                }
                echo $chunk;
            }
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($curl);
    curl_close($curl);
    if (!headers_sent()) {
        if ($ok && in_array($status, [200, 206, 416], true)) {
            drive_media_headers($status, $mime, $responseHeaders);
        } else {
            http_response_code($status === 404 ? 404 : 503);
        }
    }
    exit;
}

function drive_media_headers(int $status, string $mime, array $responseHeaders): void
{
    http_response_code($status);
    header('Cache-Control: private, no-store');
    header('Accept-Ranges: bytes');
    header("Content-Type: $mime");
    foreach ($responseHeaders as $header) {
        header($header);
    }
}

function drive_trash_video(string $id): void
{
    try {
        $token = drive_access_token();
        $curl = curl_init('https://www.googleapis.com/drive/v3/files/' . rawurlencode($id));
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => 'PATCH', CURLOPT_POSTFIELDS => '{"trashed":true}',
            CURLOPT_HTTPHEADER => ["Authorization: Bearer $token", 'Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
        ]);
        curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($status !== 200) {
            error_log('Could not trash an unregistered Drive video.');
        }
    } catch (Throwable $error) {
        error_log('Could not trash an unregistered Drive video.');
    }
}

<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/platform.php';
require __DIR__ . '/drive.php';

$release = ($argv[1] ?? '') === '--release';
$token = drive_access_token();
$directory = private_directory() . '/media/';
$videos = query("SELECT id, filename, mime FROM videos WHERE filename LIKE 'drive:%'")->fetchAll();
$bytes = 0;
$copies = 0;

foreach ($videos as $video) {
    $extension = match ($video['mime']) {
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        default => null,
    };
    if ($extension === null || !preg_match('/^[a-f0-9]{32}$/D', $video['id'])) {
        continue;
    }
    $path = $directory . $video['id'] . '.' . $extension;
    if (!is_file($path) || is_link($path)) {
        continue;
    }
    $id = rawurlencode(substr($video['filename'], 6));
    $curl = curl_init("https://www.googleapis.com/drive/v3/files/$id?fields=size,md5Checksum,trashed");
    curl_setopt_array($curl, [
        CURLOPT_HTTPHEADER => ["Authorization: Bearer $token"],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 25,
    ]);
    $response = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $remote = is_string($response) ? json_decode($response, true) : null;
    $size = filesize($path);
    if ($status !== 200 || ($remote['trashed'] ?? true) || $size !== (int)($remote['size'] ?? 0)
        || md5_file($path) !== ($remote['md5Checksum'] ?? '')) {
        fwrite(STDERR, "Retained original because the Drive checksum could not be verified: {$video['id']}\n");
        continue;
    }
    if ($release && !unlink($path)) {
        fwrite(STDERR, "Could not release the verified hosting copy: {$video['id']}\n");
        continue;
    }
    $copies++;
    $bytes += $size;
}

printf("Drive records: %d\n%s copies: %d\n%s bytes: %d\n", count($videos),
    $release ? 'Released' : 'Verified', $copies, $release ? 'Released' : 'Recoverable', $bytes);

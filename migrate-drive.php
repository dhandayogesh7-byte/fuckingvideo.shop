<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/platform.php';
require __DIR__ . '/drive.php';

try {
    if (($argv[1] ?? '') === '--enable-uploads') {
        drive_access_token();
        drive_write_private('drive-uploads-enabled', "enabled\n");
        exit("Drive storage enabled for new uploads.\n");
    }
    $lock = fopen(private_directory() . '/drive-migration.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Could not acquire the migration lock.');
    }
    $videos = query("SELECT id, filename, mime FROM videos
        WHERE filename IS NOT NULL AND filename NOT LIKE 'drive:%' ORDER BY created_at")->fetchAll();
    foreach ($videos as $video) {
        $name = basename($video['filename']);
        $path = private_directory() . '/media/' . $name;
        if ($name !== $video['filename'] || !is_file($path)) {
            throw new RuntimeException('A source video is missing or invalid. Video ID: ' . $video['id']);
        }
        $fileId = drive_store_video($path, $name, $video['mime']);
        try {
            $updated = query('UPDATE videos SET filename = ? WHERE id = ? AND filename = ?',
                ["drive:$fileId", $video['id'], $video['filename']])->rowCount();
            if ($updated !== 1) {
                throw new RuntimeException('The video changed during migration.');
            }
        } catch (Throwable $error) {
            drive_trash_video($fileId);
            throw $error;
        }
        printf("Copied and checksum verified: %s. HostyCare original retained.\n", $video['id']);
    }
    printf("Migrated %d videos. Verify website playback before removing HostyCare originals.\n", count($videos));
} catch (Throwable $error) {
    fwrite(STDERR, $error instanceof RuntimeException ? $error->getMessage() . "\n" : "Drive migration failed.\n");
    exit(1);
}

<?php
declare(strict_types=1);

const YOUTUBE_CACHE_TTL = 1800;
const YOUTUBE_STALE_TTL = 21600;

function youtube_key(): ?string
{
    $path = private_directory() . '/youtube-api.key';
    $key = is_file($path) ? trim((string)file_get_contents($path)) : '';
    return preg_match('/^[A-Za-z0-9_-]{25,120}$/D', $key) ? $key : null;
}

function youtube_request(string $key): array
{
    $url = 'https://www.googleapis.com/youtube/v3/videos?' . http_build_query([
        'part' => 'snippet',
        'chart' => 'mostPopular',
        'regionCode' => 'IN',
        'maxResults' => 8,
        'fields' => 'items(id,snippet(title,thumbnails))',
    ], '', '&', PHP_QUERY_RFC3986);
    $headers = ['Accept: application/json', 'X-Goog-Api-Key: ' . $key];
    if (function_exists('curl_init')) {
        $request = curl_init($url);
        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($request);
        $status = (int)curl_getinfo($request, CURLINFO_HTTP_CODE);
    } else {
        $context = stream_context_create(['http' => [
            'header' => $headers, 'timeout' => 6, 'follow_location' => 0, 'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($url, false, $context, 0, 262144);
        preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0] ?? '', $matches);
        $status = (int)($matches[1] ?? 0);
    }
    $response = is_string($body) ? json_decode($body, true) : null;
    if ($status !== 200 || !is_array($response['items'] ?? null)) {
        if ($status === 400 || $status === 403) {
            throw new RuntimeException('Google rejected the request. Check that YouTube Data API v3 is enabled and the key allows this server.');
        }
        throw new RuntimeException('YouTube could not be reached. Try again later.');
    }
    return youtube_cards($response['items']);
}

function youtube_cards(array $items): array
{
    $videos = [];
    foreach ($items as $item) {
        $id = $item['id'] ?? null;
        $title = $item['snippet']['title'] ?? null;
        $thumbnails = $item['snippet']['thumbnails'] ?? [];
        $thumbnail = $thumbnails['high']['url'] ?? $thumbnails['medium']['url'] ?? $thumbnails['default']['url'] ?? null;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{11}$/D', $id)
            || !is_string($title) || trim($title) === '' || !is_string($thumbnail)
            || !preg_match('~^https://i(?:\d)?\.ytimg\.com/vi(?:_webp)?/[A-Za-z0-9_-]{11}/[^\s]+$~D', $thumbnail)) {
            continue;
        }
        $videos[$id] = ['id' => $id, 'title' => $title, 'thumbnail' => $thumbnail];
    }
    return array_slice(array_values($videos), 0, 8);
}

function youtube_store(string $filename, string $content): void
{
    $directory = private_directory();
    $temp = tempnam($directory, 'youtube-');
    if ($temp === false) {
        throw new RuntimeException('Could not write YouTube settings.');
    }
    try {
        chmod($temp, 0600);
        if (file_put_contents($temp, $content) !== strlen($content)
            || !rename($temp, $directory . '/' . $filename)) {
            throw new RuntimeException('Could not write YouTube settings.');
        }
    } finally {
        if (is_file($temp)) {
            @unlink($temp);
        }
    }
}

function youtube_cache(string $key): ?array
{
    $path = private_directory() . '/youtube-popular.json';
    $result = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
    return is_array($result) && ($result['fingerprint'] ?? '') === hash('sha256', $key) ? $result : null;
}

function youtube_write_cache(string $key, array $videos): void
{
    youtube_store('youtube-popular.json', json_encode([
        'fingerprint' => hash('sha256', $key), 'fetched' => time(), 'videos' => $videos,
    ], JSON_THROW_ON_ERROR));
}

function youtube_popular(string $key): array
{
    $cache = youtube_cache($key);
    if ($cache && time() - $cache['fetched'] < YOUTUBE_CACHE_TTL) {
        return $cache['videos'];
    }

    $lock = fopen(private_directory() . '/youtube-refresh.lock', 'c');
    if (!$lock) {
        throw new RuntimeException('YouTube suggestions are temporarily unavailable.');
    }
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            if ($cache && time() - $cache['fetched'] < YOUTUBE_STALE_TTL) {
                return $cache['videos'];
            }
            throw new RuntimeException('YouTube suggestions are refreshing. Try again shortly.');
        }
        $cache = youtube_cache($key);
        if ($cache && time() - $cache['fetched'] < YOUTUBE_CACHE_TTL) {
            return $cache['videos'];
        }
        try {
            if (time() - (int)filemtime(private_directory() . '/youtube-refresh.lock') < 60
                && filesize(private_directory() . '/youtube-refresh.lock') > 0) {
                throw new RuntimeException('YouTube suggestions are refreshing. Try again shortly.');
            }
            rewind($lock);
            fwrite($lock, '1');
            fflush($lock);
            $videos = youtube_request($key);
            youtube_write_cache($key, $videos);
            return $videos;
        } catch (RuntimeException $error) {
            if ($cache && time() - $cache['fetched'] < YOUTUBE_STALE_TTL) {
                return $cache['videos'];
            }
            throw $error;
        }
    } finally {
        fclose($lock);
    }
}

<?php

function getRateLimitClientIp(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : 'unknown';
}

function getRateLimitFilePath(string $scope, string $identifier): string
{
    $dir = __DIR__ . '/../storage/ratelimit';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }

    $hash = hash('sha256', $scope . '|' . $identifier);
    return $dir . '/' . $hash . '.json';
}

function readRateLimitHits(string $file, int $windowSeconds, int $now): array
{
    if (!file_exists($file)) {
        return [];
    }

    $raw = @file_get_contents($file);
    $data = json_decode($raw ?: '[]', true);
    if (!is_array($data)) {
        return [];
    }

    $cutoff = $now - $windowSeconds;
    return array_values(array_filter($data, static function ($ts) use ($cutoff): bool {
        return is_int($ts) && $ts >= $cutoff;
    }));
}

function checkRateLimit(string $scope, string $identifier, int $maxAttempts, int $windowSeconds, string $message): void
{
    $now = time();
    $file = getRateLimitFilePath($scope, $identifier);
    $hits = readRateLimitHits($file, $windowSeconds, $now);

    if (count($hits) >= $maxAttempts) {
        $oldest = min($hits);
        $retryAfter = max(1, ($oldest + $windowSeconds) - $now);
        header('Retry-After: ' . $retryAfter);
        http_response_code(429);
        echo json_encode([
            'status' => 'error',
            'error' => 'too_many_requests',
            'message' => $message,
            'retry_after' => $retryAfter,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

function recordRateLimitHit(string $scope, string $identifier, int $windowSeconds): void
{
    $now = time();
    $file = getRateLimitFilePath($scope, $identifier);
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return;
    }

    if (flock($fp, LOCK_EX)) {
        $raw = stream_get_contents($fp);
        $data = json_decode($raw ?: '[]', true);
        if (!is_array($data)) {
            $data = [];
        }

        $cutoff = $now - $windowSeconds;
        $hits = array_values(array_filter($data, static function ($ts) use ($cutoff): bool {
            return is_int($ts) && $ts >= $cutoff;
        }));
        $hits[] = $now;

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($hits));
        fflush($fp);
        flock($fp, LOCK_UN);
    }

    fclose($fp);
}

function clearRateLimit(string $scope, string $identifier): void
{
    $file = getRateLimitFilePath($scope, $identifier);
    if (file_exists($file)) {
        @unlink($file);
    }
}

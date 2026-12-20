<?php

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../queries/get_songs_by_ids_v2.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method !== 'POST') {
        header('Allow: POST');
        sendV2Error(405, 'method_not_allowed', 'Gunakan method POST.');
    }

    $db = getV2Db();
    [$userId, $role] = authenticateSongUser(getV2SecretKey());

    $rawBody = file_get_contents('php://input');
    $body = json_decode($rawBody ?: '', true);
    if (!is_array($body) || !isset($body['ids']) || !is_array($body['ids'])) {
        sendV2Error(400, 'invalid_payload', "Body JSON wajib memiliki array 'ids'.");
    }

    $seen = [];
    $ids = [];
    foreach ($body['ids'] as $rawId) {
        if (!is_int($rawId) && !(is_string($rawId) && ctype_digit($rawId))) {
            continue;
        }
        $id = (int) $rawId;
        if ($id <= 0 || isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;
        $ids[] = $id;
    }

    if (empty($ids)) {
        sendV2Json([
            'status' => 'success',
            'data' => [],
            'meta' => [
                'requested' => 0,
                'returned' => 0,
            ],
        ]);
    }

    if (count($ids) > V2_MAX_BY_IDS) {
        sendV2Error(400, 'too_many_ids', 'Maksimal ' . V2_MAX_BY_IDS . ' ID per request.');
    }

    $songs = getSongsByIdsV2($db, $ids, $role);

    sendV2Json([
        'status' => 'success',
        'data' => $songs,
        'meta' => [
            'requested' => count($ids),
            'returned' => count($songs),
        ],
    ]);
} catch (Throwable $e) {
    error_log('Song by-ids API v2 error: ' . $e->getMessage());
    sendV2Error(500, 'server_error', 'Terjadi kesalahan server.');
} finally {
    if (isset($db)) {
        $db->close();
    }
}

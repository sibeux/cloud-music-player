<?php

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../queries/get_song_ids_v2.php';

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method !== 'GET') {
        header('Allow: GET');
        sendV2Error(405, 'method_not_allowed', 'Gunakan method GET.');
    }

    $db = getV2Db();
    [$userId, $role] = authenticateSongUser(getV2SecretKey());

    $type = isset($_GET['type']) ? strtolower(trim((string) $_GET['type'])) : '';
    $uid = isset($_GET['uid']) ? trim((string) $_GET['uid']) : '';
    $excludeAlac = parseBoolParam($_GET['exclude_alac'] ?? null);

    if ($type === '') {
        sendV2Error(400, 'type_not_provided', "Parameter 'type' wajib disediakan ('category', 'playlist', atau 'album').");
    }

    if ($uid === '' || !ctype_digit($uid) || (int) $uid <= 0) {
        sendV2Error(400, 'invalid_uid', "Parameter 'uid' wajib berupa integer positif.");
    }

    if ($type === 'playlist' && $userId <= 0) {
        sendV2Error(401, 'unauthorized', 'Autentikasi diperlukan untuk mengakses playlist.');
    }

    $ids = getSongIdsV2($db, $type, $uid, $userId, $role, $excludeAlac);

    $etag = '"' . sha1($type . ':' . $uid . ':' . $role . ':' . ($excludeAlac ? '1' : '0') . ':' . implode(',', $ids)) . '"';
    header('ETag: ' . $etag);
    header('Cache-Control: private, max-age=60, must-revalidate');

    $ifNoneMatch = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
    if ($ifNoneMatch !== '' && trim($ifNoneMatch) === $etag) {
        http_response_code(304);
        exit;
    }

    sendV2Json([
        'status' => 'success',
        'data' => $ids,
        'meta' => [
            'total' => count($ids),
        ],
    ]);
} catch (Throwable $e) {
    error_log('Song IDs API v2 error: ' . $e->getMessage());
    sendV2Error(500, 'server_error', 'Terjadi kesalahan server.');
} finally {
    if (isset($db)) {
        $db->close();
    }
}

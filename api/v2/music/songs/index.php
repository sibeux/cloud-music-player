<?php

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/queries/get_songs_by_category_v2.php';
require_once __DIR__ . '/queries/get_songs_by_playlist_v2.php';
require_once __DIR__ . '/queries/get_songs_by_album_v2.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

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
    $search = isset($_GET['search']) ? trim((string) $_GET['search']) : (isset($_GET['q']) ? trim((string) $_GET['q']) : '');
    $sort = isset($_GET['sort']) ? trim((string) $_GET['sort']) : (isset($_GET['sort_by']) ? trim((string) $_GET['sort_by']) : '');
    $order = isset($_GET['order']) ? trim((string) $_GET['order']) : (isset($_GET['sort_order']) ? trim((string) $_GET['sort_order']) : 'asc');
    $limit = parseV2Limit($_GET['limit'] ?? null);
    $rawCursor = isset($_GET['cursor']) ? trim((string) $_GET['cursor']) : '';
    $cursor = null;

    if ($rawCursor !== '') {
        $cursor = decodeV2Cursor($rawCursor);
        if ($cursor === null) {
            sendV2Error(400, 'invalid_cursor', 'Format cursor tidak valid.');
        }
    }

    $includeTotal = ($rawCursor === '') || parseBoolParam($_GET['include_total'] ?? null);

    if ($type === '') {
        sendV2Error(400, 'type_not_provided', "Parameter 'type' wajib disediakan ('category', 'playlist', atau 'album').");
    }

    if ($uid === '' || !ctype_digit($uid) || (int) $uid <= 0) {
        sendV2Error(400, 'invalid_uid', "Parameter 'uid' wajib berupa integer positif.");
    }

    [$canonicalSort, $direction] = normalizeV2SortAndOrder($sort, $order);

    if ($type === 'category') {
        $result = getSongsByCategoryV2($db, $uid, $role, $search, $canonicalSort, $direction, $limit, $cursor, $includeTotal);
    } elseif ($type === 'playlist') {
        if ($userId <= 0) {
            sendV2Error(401, 'unauthorized', 'Autentikasi diperlukan untuk mengakses playlist.');
        }
        $result = getSongsByPlaylistV2($db, (int) $uid, $userId, $search, $canonicalSort, $direction, $limit, $cursor, $includeTotal);
    } elseif ($type === 'album') {
        if ($search !== '' || $sort !== '') {
            sendV2Error(400, 'unsupported_album_type', "Fitur search dan sort lagu hanya berlaku untuk 'category' atau 'playlist'.");
        }
        $result = getSongsByAlbumV2($db, (int) $uid, $role, $limit, $cursor, $includeTotal);
    } else {
        sendV2Error(400, 'invalid_type', "Tipe tidak valid. Tipe yang didukung: 'category', 'playlist', atau 'album'.");
    }

    sendV2Json([
        'status' => 'success',
        'data' => $result['data'],
        'meta' => $result['meta'],
    ]);
} catch (Throwable $e) {
    error_log('Song API v2 error: ' . $e->getMessage());
    sendV2Error(500, 'server_error', 'Terjadi kesalahan server.');
} finally {
    if (isset($db)) {
        $db->close();
    }
}

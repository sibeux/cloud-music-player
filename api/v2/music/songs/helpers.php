<?php

require_once __DIR__ . '/../../../music/song/bootstrap.php';

const V2_DEFAULT_LIMIT = 50;
const V2_MAX_LIMIT = 100;
const V2_MAX_BY_IDS = 100;

function getV2Db(): mysqli
{
    global $db;
    return $db;
}

function getV2SecretKey(): string
{
    global $secretKey;
    return (string) $secretKey;
}

function sendV2Json(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function sendV2Error(int $status, string $error, string $message): void
{
    sendV2Json([
        'status' => 'error',
        'error' => $error,
        'message' => $message,
    ], $status);
}

function parseV2Limit($rawLimit, int $default = V2_DEFAULT_LIMIT, int $max = V2_MAX_LIMIT): int
{
    if ($rawLimit === null || $rawLimit === '') {
        return $default;
    }

    $limit = filter_var($rawLimit, FILTER_VALIDATE_INT);
    if ($limit === false || $limit <= 0) {
        return $default;
    }

    return min((int) $limit, $max);
}

function encodeV2Cursor(array $payload): string
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
}

function decodeV2Cursor(string $cursor): ?array
{
    if ($cursor === '') {
        return null;
    }

    $padded = strtr($cursor, '-_', '+/');
    $remainder = strlen($padded) % 4;
    if ($remainder !== 0) {
        $padded .= str_repeat('=', 4 - $remainder);
    }

    $decoded = base64_decode($padded, true);
    if ($decoded === false) {
        return null;
    }

    $data = json_decode($decoded, true);
    return is_array($data) ? $data : null;
}

function normalizeV2SortAndOrder(string $sortBy, string $sortOrder): array
{
    $normalizedSort = strtolower(trim($sortBy));
    $normalizedOrder = strtolower(trim($sortOrder));

    if ($normalizedSort === 'newest') {
        $normalizedSort = 'date_added';
        $normalizedOrder = 'desc';
    } elseif ($normalizedSort === 'oldest') {
        $normalizedSort = 'date_added';
        $normalizedOrder = 'asc';
    } elseif (str_ends_with($normalizedSort, '_desc')) {
        $normalizedSort = substr($normalizedSort, 0, -5);
        $normalizedOrder = 'desc';
    } elseif (str_ends_with($normalizedSort, '_asc')) {
        $normalizedSort = substr($normalizedSort, 0, -4);
        $normalizedOrder = 'asc';
    }

    $direction = ($normalizedOrder === 'desc') ? 'desc' : 'asc';

    switch ($normalizedSort) {
        case 'alphabetical':
        case 'title':
        case 'name':
            $canonicalSort = 'title';
            break;
        case 'artist':
            $canonicalSort = 'artist';
            break;
        case 'album':
            $canonicalSort = 'album';
            break;
        case 'disc_number':
        case 'disc':
            $canonicalSort = 'disc_number';
            break;
        case 'date_added':
        case 'recently_added':
        case 'created_at':
            $canonicalSort = 'date_added';
            break;
        case 'id':
            $canonicalSort = 'id';
            break;
        case 'default':
        case '':
        default:
            $canonicalSort = 'default';
            break;
    }

    return [$canonicalSort, $direction];
}

function verifyV2AlbumAccess(mysqli $db, int $albumId, string $role): void
{
    $stmt = $db->prepare('SELECT is_private FROM albums WHERE uid = ? LIMIT 1');
    $stmt->bind_param('i', $albumId);
    $stmt->execute();
    $album = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$album) {
        sendV2Error(404, 'not_found', 'Album tidak ditemukan.');
    }

    if ((int) $album['is_private'] === 1 && !in_array($role, ['premium', 'admin'], true)) {
        sendV2Error(403, 'no_access', 'Anda tidak memiliki akses untuk melihat album ini.');
    }
}

function verifyV2PlaylistAccess(mysqli $db, int $playlistId, int $userId): void
{
    $stmt = $db->prepare('SELECT playlist_id FROM playlists WHERE playlist_id = ? AND user_id = ? LIMIT 1');
    $stmt->bind_param('ii', $playlistId, $userId);
    $stmt->execute();
    $playlist = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$playlist) {
        sendV2Error(404, 'playlist_not_found', 'Playlist tidak ditemukan atau bukan milik Anda.');
    }
}

function buildV2PrivacyCondition(string $role): string
{
    return in_array($role, ['premium', 'admin'], true) ? '1=1' : 'a.is_private = 0';
}

function buildV2SearchClause(string $search, array &$params, string &$types): string
{
    $trimmed = trim($search);
    if ($trimmed === '') {
        return '';
    }

    $like = '%' . $trimmed . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $types .= 'sss';

    return 'AND (m.title LIKE ? OR m.artist LIKE ? OR a.name LIKE ?)';
}

function parseBoolParam($value): bool
{
    if ($value === null) {
        return false;
    }

    return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes'], true);
}

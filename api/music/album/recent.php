<?php

ob_start('ob_gzhandler');
ini_set('memory_limit', '256M');

require_once __DIR__ . '/../../../utils/utils.php';
require_once __DIR__ . '/../../init.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method !== 'GET') {
        header('Allow: GET');
        http_response_code(405);
        echo json_encode([
            'status' => 'error',
            'message' => 'Method tidak diizinkan. Gunakan GET.',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $auth = new BearerAuth($secretKey);
    $user = $auth->validate(false);
    $userId = isset($user['sub']) ? (int) $user['sub'] : 0;
    $role = isset($user['data']['role']) ? $user['data']['role'] : 'free';

    $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 30;
    if ($limit < 1) {
        $limit = 30;
    } elseif ($limit > 30) {
        $limit = 30;
    }

    if ($userId <= 0) {
        echo json_encode([
            'status' => 'success',
            'data' => [
                'albums' => [],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $privacyCondition = in_array($role, ['premium', 'admin'], true) ? '1=1' : 'a.is_private = 0';

    $query = "SELECT
        a.uid,
        a.name,
        a.image,
        a.author,
        a.have_disc,
        (SELECT MIN(dc.bg_color) FROM dominant_colors dc WHERE dc.image_url = a.image) AS bg_color,
        r.played_at,
        ap.created_at AS pin_at,
        (
            SELECT MIN(am.date_created)
            FROM album_musics am
            WHERE am.id_playlist = a.uid
        ) AS created_at
    FROM (
        SELECT
            rm.recentable_album_id AS album_id,
            MAX(rm.played_at) AS played_at
        FROM recent_musics rm
        WHERE rm.user_id = ?
            AND rm.recentable_album_type = 'album'
        GROUP BY rm.recentable_album_id
    ) r
    JOIN albums a ON a.uid = r.album_id
    LEFT JOIN album_pins ap
        ON ap.pinnable_album_id = a.uid
        AND ap.pinnable_album_type = 'album'
        AND ap.user_id = ?
    WHERE $privacyCondition
    ORDER BY r.played_at DESC, a.uid DESC
    LIMIT ?";

    $stmt = $db->prepare($query);
    $stmt->bind_param('iii', $userId, $userId, $limit);
    $stmt->execute();
    $result = $stmt->get_result();

    $albums = [];
    while ($row = $result->fetch_assoc()) {
        $albums[] = [
            'id' => (int) $row['uid'],
            'type' => 'album',
            'title' => $row['name'],
            'cover' => coverUrlFormatter($row['image']),
            'bg_color' => $row['bg_color'],
            'author' => $row['author'],
            'played_at' => $row['played_at'],
            'pin_at' => $row['pin_at'],
            'have_disc' => (int) $row['have_disc'],
            'created_at' => $row['created_at'],
        ];
    }
    $stmt->close();

    echo json_encode([
        'status' => 'success',
        'data' => [
            'albums' => $albums,
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Internal server error',
        'error' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} finally {
    if (isset($db) && $db instanceof mysqli) {
        $db->close();
    }
}
exit;

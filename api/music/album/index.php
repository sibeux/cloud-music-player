<?php
/**
 * Menambahkan unique index pada tabel `category_albums`.
 *
 * Constraint ini memastikan tidak ada duplikat data antara FK ID `categories` dan `albums`.
 *
 * @table category_albums
 * @constraint idx_unique_categoryalbum_id
 *
 * ALTER TABLE category_albums
 * ADD UNIQUE INDEX idx_unique_categoryalbum_id (category_id, album_id);
 */

ob_start('ob_gzhandler'); // aktifkan gzip (opsional)
ini_set('memory_limit', '256M'); // atau '512M' kalau perlu

require_once __DIR__ . '/../../../utils/utils.php';
require_once __DIR__ . '/../../init.php';

/** @var mysqli $db */
/** @var string $secretKey */

try {

    $auth = new BearerAuth($secretKey);
    $user = $auth->validate(false);
    $userId = isset($user['sub']) ? $user['sub'] : 0;
    $role = isset($user['data']['role']) ? $user['data']['role'] : 'free';
    $search = isset($_GET['search']) ? trim($_GET['search']) : '';
    $sort = isset($_GET['sort']) ? trim($_GET['sort']) : 'uid';
    $filter = isset($_GET['filter']) ? strtolower(trim($_GET['filter'])) : '';
    $rawLimit = $_GET['limit'] ?? null;
    $isPaginated = $rawLimit !== null && is_numeric($rawLimit) && (int) $rawLimit > 0;

    require_once __DIR__ . '/get_album.php';
    require_once __DIR__ . '/get_category.php';
    require_once __DIR__ . '/get_playlist.php';

    // id, type, name, author/jumlah_lagu, cover, have_disc, played_at";

    $meta = null;
    if ($isPaginated) {
        $limit = min(50, max(1, (int) $rawLimit));
        $offset = isset($_GET['offset']) && is_numeric($_GET['offset']) ? max(0, (int) $_GET['offset']) : 0;

        $fetchAlbums = ($filter === '' || $filter === 'album');
        $list_album = [];
        $hasMore = false;
        if ($fetchAlbums) {
            $list_album = get_album($db, $userId, $role, $search, $limit + 1, $offset, $sort);
            $hasMore = count($list_album) > $limit;
            if ($hasMore) {
                array_pop($list_album);
            }
        }

        $includeCollections = ($offset === 0 && empty($search));
        $list_category = ($includeCollections && ($filter === '' || $filter === 'category')) ? get_category($db, $userId, $role) : [];
        $list_playlist = ($includeCollections && ($filter === '' || $filter === 'playlist')) ? get_playlist($db, $userId) : [];

        $meta = [
            'limit' => $limit,
            'offset' => $offset,
            'next_offset' => $hasMore ? ($offset + count($list_album)) : null,
            'has_more' => $hasMore,
        ];
    } else {
        $list_album = get_album($db, $userId, $role, $search, null, 0, $sort);
        $list_category = empty($search) ? get_category($db, $userId, $role) : [];
        $list_playlist = empty($search) ? get_playlist($db, $userId) : [];
    }

    $data = [
        'album' => $list_album,
        'category' => $list_category,
        'playlist' => $list_playlist
    ];

    // Header anti-cache
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');

    $response = [
        "status" => "success",
        "data" => $data
    ];
    if ($meta !== null) {
        $response['meta'] = $meta;
    }

    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "message" => "Internal server error",
        "error" => $e->getMessage()
,
        "trace" => $e->getTraceAsString()
    ]);
} finally {
    // Tutup koneksi setelah semua selesai
    if (isset($db)) {
        // Sesuaikan dengan driver: $db->close() untuk MySQLi, $db = null untuk PDO
        $db->close();
    }
}
exit;

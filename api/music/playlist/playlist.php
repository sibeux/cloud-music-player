<?php
require_once __DIR__ . '/../../cors.php';

if (!isset($_GET['recents_music'])) {
    http_response_code(410);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'status' => 'error',
        'error' => 'gone',
        'message' => 'Legacy playlist endpoint modes have been disabled. Use /api/music/playlist/crud.php or /api/music/album/ instead.'
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!ob_get_level() && php_sapi_name() !== 'cli') {
    ob_start('ob_gzhandler');
}
ini_set('memory_limit', '256M');

require_once __DIR__ . '/../song/SongDTO.php';
require_once __DIR__ . '/../../init.php';

$auth = new BearerAuth($secretKey);
$authUser = $auth->validate(true);
$currentUserId = isset($authUser['sub']) ? (int) $authUser['sub'] : 0;
$requestedUserId = (int) $_GET['recents_music'];

if ($currentUserId <= 0) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'error' => 'unauthorized']);
    $db->close();
    exit;
}

$userId = $currentUserId;
if ($requestedUserId > 0 && $requestedUserId !== $currentUserId) {
    $stmt = $db->prepare('SELECT role FROM users WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $currentUserId);
    $stmt->execute();
    $currentRole = $stmt->get_result()->fetch_assoc()['role'] ?? null;
    $stmt->close();
    if ($currentRole !== 'admin') {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'error' => 'admin_required']);
        $db->close();
        exit;
    }
    $userId = $requestedUserId;
}

$sql = "SELECT 
    m.id_music, m.title, m.artist, m.cover, m.disc_number,
    p.name as album,
    mm.metadata_id_music, mm.codec_name, mm.music_quality, mm.sample_rate, mm.bit_rate, mm.bits_per_raw_sample,
    dc.bg_color, dc.text_color,
    cache_musics.cache_music_id,
    recent_musics.played_at,
    recent_musics.recentable_album_id AS source_album_id,
    recent_musics.recentable_album_type AS source_album_type,
    p.uid AS linked_album_id
FROM recent_musics
JOIN musics m ON m.id_music = recent_musics.uid_music 
LEFT JOIN album_musics am ON am.id_music = m.id_music
LEFT JOIN albums p ON am.id_playlist = p.uid 
LEFT JOIN metadata_musics mm ON m.id_music = mm.metadata_id_music
LEFT JOIN cache_musics ON m.id_music = cache_musics.cache_music_id
LEFT JOIN dominant_colors dc ON m.cover = dc.image_url
WHERE recent_musics.user_id = ?
ORDER BY recent_musics.played_at DESC";

$stmt = $db->prepare($sql);
if (!$stmt) {
    error_log('Recents music prepare failed: ' . $db->error);
    http_response_code(500);
    echo json_encode(['status' => 'error', 'error' => 'server_error', 'message' => 'Query failed.']);
    $db->close();
    exit;
}

$stmt->bind_param('i', $userId);
if (!$stmt->execute()) {
    error_log('Recents music execute failed: ' . $stmt->error);
    $stmt->close();
    http_response_code(500);
    echo json_encode(['status' => 'error', 'error' => 'server_error', 'message' => 'Query failed.']);
    $db->close();
    exit;
}

$result = $stmt->get_result();
$rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
$stmt->close();

$songs = hydrateSongsWithArtists($db, $rows);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

echo json_encode([
    'status' => 'success',
    'data' => $songs
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$db->close();
exit;

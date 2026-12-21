<?php

require_once __DIR__ . '/../helpers.php';

/**
 * Query handler v2 untuk mengambil daftar integer id_music ringan (untuk queue & full shuffle).
 *
 * @return int[]
 */
function getSongIdsV2(
    mysqli $db,
    string $type,
    string $uid,
    int $userId,
    string $role,
    bool $excludeAlac = false
): array {
    $metadataJoin = '';
    $alacFilter = '';
    if ($excludeAlac) {
        $metadataJoin = 'LEFT JOIN metadata_musics mm ON m.id_music = mm.metadata_id_music';
        $alacFilter = "AND (mm.codec_name IS NULL OR LOWER(mm.codec_name) != 'alac')";
    }

    $params = [];
    $types = '';

    if ($type === 'category') {
        $joinCategory = '';
        $whereCategory = '1=1';
        if ($uid !== '6') {
            $joinCategory = '
                JOIN category_albums ca ON ca.album_id = a.uid
                JOIN categories c ON c.category_id = ca.category_id
            ';
            $whereCategory = 'c.category_id = ?';
            $params[] = (int) $uid;
            $types .= 'i';
        }
        $privacyCondition = buildV2PrivacyCondition($role);

        $query = "SELECT m.id_music
            FROM musics m
            JOIN album_musics am ON am.id_music = m.id_music
            JOIN albums a ON am.id_playlist = a.uid
            $joinCategory
            $metadataJoin
            WHERE $whereCategory AND $privacyCondition $alacFilter
            ORDER BY m.id_music ASC";
    } elseif ($type === 'playlist') {
        $playlistId = (int) $uid;
        verifyV2PlaylistAccess($db, $playlistId, $userId);
        $privacyCondition = buildV2PrivacyCondition($role);

        $params = [$playlistId, $userId];
        $types = 'ii';

        $query = "SELECT m.id_music
            FROM musics m
            JOIN album_musics am ON am.id_music = m.id_music
            JOIN albums a ON am.id_playlist = a.uid
            JOIN playlist_musics pm ON pm.id_music = m.id_music
            JOIN playlists p ON p.playlist_id = pm.id_playlist
            $metadataJoin
            WHERE pm.id_playlist = ? AND p.user_id = ? AND $privacyCondition $alacFilter
            ORDER BY pm.created_at ASC, pm.id_playlist_music ASC";
    } elseif ($type === 'album') {
        $albumId = (int) $uid;
        verifyV2AlbumAccess($db, $albumId, $role);

        $params = [$albumId];
        $types = 'i';

        $query = "SELECT m.id_music
            FROM musics m
            JOIN album_musics am ON am.id_music = m.id_music
            $metadataJoin
            WHERE am.id_playlist = ? $alacFilter
            ORDER BY m.id_music ASC";
    } else {
        sendV2Error(400, 'invalid_type', "Tipe tidak valid. Tipe yang didukung: 'category', 'playlist', atau 'album'.");
    }

    $stmt = $db->prepare($query);
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();

    $ids = [];
    while ($row = $result->fetch_row()) {
        $ids[] = (int) $row[0];
    }
    $stmt->close();

    return $ids;
}

<?php

require_once __DIR__ . '/../helpers.php';

/**
 * Query handler v2 untuk mengambil lagu berdasarkan album dengan cursor pagination.
 */
function getSongsByAlbumV2(
    mysqli $db,
    int $albumId,
    string $role,
    int $limit,
    ?array $cursor,
    bool $includeTotal
): array {
    verifyV2AlbumAccess($db, $albumId, $role);

    $total = null;
    if ($includeTotal) {
        $countStmt = $db->prepare('SELECT COUNT(*) AS total FROM album_musics am WHERE am.id_playlist = ?');
        $countStmt->bind_param('i', $albumId);
        $countStmt->execute();
        $total = (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0);
        $countStmt->close();
    }

    $params = [$albumId];
    $types = 'i';
    $cursorClause = '';

    if ($cursor !== null) {
        if (($cursor['type'] ?? '') !== 'album') {
            sendV2Error(400, 'invalid_cursor', 'Cursor tidak sesuai untuk album.');
        }
        $cursorClause = 'AND m.id_music > ?';
        $params[] = (int) ($cursor['id'] ?? 0);
        $types .= 'i';
    }

    $fetchLimit = $limit + 1;
    $params[] = $fetchLimit;
    $types .= 'i';

    // Deferred join: filter, sort & LIMIT pada tabel inti saja, baru JOIN tabel berat untuk baris terpilih
    $query = "SELECT
        m.id_music, m.title, m.artist, m.cover, m.disc_number,
        a.name AS album,
        mm.metadata_id_music, mm.codec_name, mm.music_quality, mm.sample_rate, mm.bit_rate, mm.bits_per_raw_sample,
        dc.bg_color, dc.text_color,
        cache_musics.cache_music_id
        FROM (
            SELECT am.id_music, am.id_playlist
            FROM musics m
            JOIN album_musics am ON am.id_music = m.id_music
            JOIN albums a ON am.id_playlist = a.uid
            WHERE a.uid = ? $cursorClause
            ORDER BY m.id_music ASC
            LIMIT ?
        ) page
        JOIN musics m ON m.id_music = page.id_music
        JOIN albums a ON a.uid = page.id_playlist
        LEFT JOIN metadata_musics mm ON m.id_music = mm.metadata_id_music
        LEFT JOIN cache_musics ON m.id_music = cache_musics.cache_music_id
        LEFT JOIN dominant_colors dc ON m.cover = dc.image_url
        ORDER BY m.id_music ASC";

    $stmt = $db->prepare($query);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $hasMore = count($rows) > $limit;
    if ($hasMore) {
        array_pop($rows);
    }

    $nextCursor = null;
    if ($hasMore && !empty($rows)) {
        $last = $rows[count($rows) - 1];
        $nextCursor = encodeV2Cursor([
            'type' => 'album',
            'sort' => 'id',
            'order' => 'asc',
            'id' => (int) $last['id_music'],
        ]);
    }

    return [
        'data' => hydrateSongsWithArtists($db, $rows),
        'meta' => [
            'limit' => $limit,
            'has_more' => $hasMore,
            'next_cursor' => $nextCursor,
            'total' => $total,
        ],
    ];
}

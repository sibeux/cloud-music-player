<?php

require_once __DIR__ . '/../helpers.php';

/**
 * Query handler v2 untuk mengambil lagu berdasarkan playlist dengan cursor pagination.
 */
function getSongsByPlaylistV2(
    mysqli $db,
    int $playlistId,
    int $userId,
    string $search,
    string $canonicalSort,
    string $direction,
    int $limit,
    ?array $cursor,
    bool $includeTotal
): array {
    verifyV2PlaylistAccess($db, $playlistId, $userId);

    $baseParams = [$playlistId, $userId];
    $baseTypes = 'ii';
    $searchClause = buildV2SearchClause($search, $baseParams, $baseTypes);

    $total = null;
    if ($includeTotal) {
        if ($search === '') {
            $countSql = 'SELECT COUNT(*) AS total FROM playlist_musics pm WHERE pm.id_playlist = ?';
            $countStmt = $db->prepare($countSql);
            $countStmt->bind_param('i', $playlistId);
        } else {
            $countSql = "SELECT COUNT(*) AS total
                FROM musics m
                JOIN album_musics am ON am.id_music = m.id_music
                JOIN albums a ON am.id_playlist = a.uid
                JOIN playlist_musics pm ON pm.id_music = m.id_music
                JOIN playlists p ON p.playlist_id = pm.id_playlist
                WHERE pm.id_playlist = ? AND p.user_id = ? $searchClause";
            $countStmt = $db->prepare($countSql);
            $countStmt->bind_param($baseTypes, ...$baseParams);
        }
        $countStmt->execute();
        $total = (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0);
        $countStmt->close();
    }

    $dirSql = $direction === 'desc' ? 'DESC' : 'ASC';
    $op = $direction === 'desc' ? '<' : '>';

    $effectiveSort = in_array($canonicalSort, ['default', 'date_added', 'disc_number'], true) ? 'date_added' : $canonicalSort;

    $cursorClause = '';
    $params = $baseParams;
    $types = $baseTypes;

    if ($cursor !== null) {
        if (($cursor['type'] ?? '') !== 'playlist' || ($cursor['sort'] ?? '') !== $effectiveSort || ($cursor['order'] ?? '') !== $direction) {
            sendV2Error(400, 'invalid_cursor', 'Cursor tidak sesuai dengan parameter sort/order saat ini.');
        }

        switch ($effectiveSort) {
            case 'title':
                $cursorClause = "AND (m.title $op ? OR (m.title = ? AND pm.id_playlist_music > ?))";
                $k = (string) ($cursor['k'] ?? '');
                $cid = (int) ($cursor['id'] ?? 0);
                array_push($params, $k, $k, $cid);
                $types .= 'ssi';
                break;
            case 'artist':
                $cursorClause = "AND (m.artist $op ? OR (m.artist = ? AND m.title > ?) OR (m.artist = ? AND m.title = ? AND pm.id_playlist_music > ?))";
                $k = (string) ($cursor['k'] ?? '');
                $k2 = (string) ($cursor['k2'] ?? '');
                $cid = (int) ($cursor['id'] ?? 0);
                array_push($params, $k, $k, $k2, $k, $k2, $cid);
                $types .= 'sssssi';
                break;
            case 'album':
                $cursorClause = "AND (a.name $op ? OR (a.name = ? AND m.title > ?) OR (a.name = ? AND m.title = ? AND pm.id_playlist_music > ?))";
                $k = (string) ($cursor['k'] ?? '');
                $k2 = (string) ($cursor['k2'] ?? '');
                $cid = (int) ($cursor['id'] ?? 0);
                array_push($params, $k, $k, $k2, $k, $k2, $cid);
                $types .= 'sssssi';
                break;
            case 'id':
                $cursorClause = "AND (m.id_music $op ? OR (m.id_music = ? AND pm.id_playlist_music > ?))";
                $k = (int) ($cursor['k'] ?? 0);
                $cid = (int) ($cursor['id'] ?? 0);
                array_push($params, $k, $k, $cid);
                $types .= 'iii';
                break;
            case 'date_added':
            default:
                $cursorClause = "AND (pm.created_at $op ? OR (pm.created_at = ? AND pm.id_playlist_music $op ?))";
                $k = (string) ($cursor['k'] ?? '');
                $cid = (int) ($cursor['id'] ?? 0);
                array_push($params, $k, $k, $cid);
                $types .= 'ssi';
                break;
        }
    }

    switch ($effectiveSort) {
        case 'title':
            $orderBy = "m.title $dirSql, pm.id_playlist_music ASC";
            $outerOrderBy = "m.title $dirSql, page.id_playlist_music ASC";
            break;
        case 'artist':
            $orderBy = "m.artist $dirSql, m.title ASC, pm.id_playlist_music ASC";
            $outerOrderBy = "m.artist $dirSql, m.title ASC, page.id_playlist_music ASC";
            break;
        case 'album':
            $orderBy = "a.name $dirSql, m.title ASC, pm.id_playlist_music ASC";
            $outerOrderBy = "a.name $dirSql, m.title ASC, page.id_playlist_music ASC";
            break;
        case 'id':
            $orderBy = "m.id_music $dirSql, pm.id_playlist_music ASC";
            $outerOrderBy = "m.id_music $dirSql, page.id_playlist_music ASC";
            break;
        case 'date_added':
        default:
            $orderBy = "pm.created_at $dirSql, pm.id_playlist_music $dirSql";
            $outerOrderBy = "page.pm_created_at $dirSql, page.id_playlist_music $dirSql";
            break;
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
        cache_musics.cache_music_id,
        page.id_playlist_music,
        page.pm_created_at
        FROM (
            SELECT pm.id_playlist_music, pm.id_music, pm.created_at AS pm_created_at, am.id_playlist AS album_id
            FROM musics m
            JOIN album_musics am ON am.id_music = m.id_music
            JOIN albums a ON am.id_playlist = a.uid
            JOIN playlist_musics pm ON pm.id_music = m.id_music
            JOIN playlists p ON p.playlist_id = pm.id_playlist
            WHERE pm.id_playlist = ? AND p.user_id = ? $searchClause $cursorClause
            ORDER BY $orderBy
            LIMIT ?
        ) page
        JOIN musics m ON m.id_music = page.id_music
        JOIN albums a ON a.uid = page.album_id
        LEFT JOIN metadata_musics mm ON m.id_music = mm.metadata_id_music
        LEFT JOIN cache_musics ON m.id_music = cache_musics.cache_music_id
        LEFT JOIN dominant_colors dc ON m.cover = dc.image_url
        ORDER BY $outerOrderBy";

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
        $cursorPayload = [
            'type' => 'playlist',
            'sort' => $effectiveSort,
            'order' => $direction,
            'id' => (int) $last['id_playlist_music'],
        ];
        if ($effectiveSort === 'title') {
            $cursorPayload['k'] = (string) $last['title'];
        } elseif ($effectiveSort === 'artist') {
            $cursorPayload['k'] = (string) $last['artist'];
            $cursorPayload['k2'] = (string) $last['title'];
        } elseif ($effectiveSort === 'album') {
            $cursorPayload['k'] = (string) $last['album'];
            $cursorPayload['k2'] = (string) $last['title'];
        } elseif ($effectiveSort === 'id') {
            $cursorPayload['k'] = (int) $last['id_music'];
        } else {
            $cursorPayload['k'] = (string) $last['pm_created_at'];
        }
        $nextCursor = encodeV2Cursor($cursorPayload);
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

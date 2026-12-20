<?php

require_once __DIR__ . '/../helpers.php';

/**
 * Query handler v2 untuk mengambil lagu berdasarkan category dengan cursor pagination.
 */
function getSongsByCategoryV2(
    mysqli $db,
    string $categoryId,
    string $role,
    string $search,
    string $canonicalSort,
    string $direction,
    int $limit,
    ?array $cursor,
    bool $includeTotal
): array {
    $joinCategory = '';
    $whereCategory = '1=1';
    $baseParams = [];
    $baseTypes = '';

    // Kategori 6 adalah kategori "All" / tampilkan semua lagu
    if ($categoryId !== '6') {
        $joinCategory = 'JOIN category_albums ca ON ca.album_id = a.uid';
        $whereCategory = 'ca.category_id = ?';
        $baseParams[] = (int) $categoryId;
        $baseTypes .= 'i';
    }

    $privacyCondition = buildV2PrivacyCondition($role);
    $searchClause = buildV2SearchClause($search, $baseParams, $baseTypes);

    // Hitung total hanya pada halaman pertama atau jika diminta eksplisit
    $total = null;
    if ($includeTotal) {
        $countSql = "SELECT COUNT(*) AS total
            FROM musics m
            JOIN album_musics am ON am.id_music = m.id_music
            JOIN albums a ON am.id_playlist = a.uid
            $joinCategory
            WHERE $whereCategory AND $privacyCondition $searchClause";
        $countStmt = $db->prepare($countSql);
        if (!empty($baseParams)) {
            $countStmt->bind_param($baseTypes, ...$baseParams);
        }
        $countStmt->execute();
        $total = (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0);
        $countStmt->close();
    }

    $dirSql = $direction === 'desc' ? 'DESC' : 'ASC';
    $op = $direction === 'desc' ? '<' : '>';

    $effectiveSort = in_array($canonicalSort, ['default', 'date_added', 'id'], true) ? 'id' : $canonicalSort;

    $cursorClause = '';
    $params = $baseParams;
    $types = $baseTypes;

    if ($cursor !== null) {
        if (($cursor['type'] ?? '') !== 'category' || ($cursor['sort'] ?? '') !== $effectiveSort || ($cursor['order'] ?? '') !== $direction) {
            sendV2Error(400, 'invalid_cursor', 'Cursor tidak sesuai dengan parameter sort/order saat ini.');
        }

        switch ($effectiveSort) {
            case 'title':
                $cursorClause = "AND (m.title $op ? OR (m.title = ? AND m.id_music > ?))";
                $k = (string) ($cursor['k'] ?? '');
                $cid = (int) ($cursor['id'] ?? 0);
                array_push($params, $k, $k, $cid);
                $types .= 'ssi';
                break;
            case 'artist':
                $cursorClause = "AND (m.artist $op ? OR (m.artist = ? AND m.title > ?) OR (m.artist = ? AND m.title = ? AND m.id_music > ?))";
                $k = (string) ($cursor['k'] ?? '');
                $k2 = (string) ($cursor['k2'] ?? '');
                $cid = (int) ($cursor['id'] ?? 0);
                array_push($params, $k, $k, $k2, $k, $k2, $cid);
                $types .= 'sssssi';
                break;
            case 'album':
                $cursorClause = "AND (a.name $op ? OR (a.name = ? AND m.disc_number > ?) OR (a.name = ? AND m.disc_number = ? AND m.id_music > ?))";
                $k = (string) ($cursor['k'] ?? '');
                $k2 = (int) ($cursor['k2'] ?? 0);
                $cid = (int) ($cursor['id'] ?? 0);
                array_push($params, $k, $k, $k2, $k, $k2, $cid);
                $types .= 'ssissi';
                break;
            case 'disc_number':
                $cursorClause = "AND (m.disc_number $op ? OR (m.disc_number = ? AND m.id_music > ?))";
                $k = (int) ($cursor['k'] ?? 0);
                $cid = (int) ($cursor['id'] ?? 0);
                array_push($params, $k, $k, $cid);
                $types .= 'iii';
                break;
            case 'id':
            default:
                $cursorClause = "AND m.id_music $op ?";
                $params[] = (int) ($cursor['id'] ?? 0);
                $types .= 'i';
                break;
        }
    }

    switch ($effectiveSort) {
        case 'title':
            $orderBy = "m.title $dirSql, m.id_music ASC";
            break;
        case 'artist':
            $orderBy = "m.artist $dirSql, m.title ASC, m.id_music ASC";
            break;
        case 'album':
            $orderBy = "a.name $dirSql, m.disc_number ASC, m.id_music ASC";
            break;
        case 'disc_number':
            $orderBy = "m.disc_number $dirSql, m.id_music ASC";
            break;
        case 'id':
        default:
            $orderBy = "m.id_music $dirSql";
            break;
    }

    $fetchLimit = $limit + 1;
    $params[] = $fetchLimit;
    $types .= 'i';

    // Deferred join: sort & LIMIT 51 pada tabel inti saja, baru JOIN tabel berat untuk 51 baris terpilih
    $query = "SELECT
        m.id_music, m.title, m.artist, m.cover, m.disc_number,
        a.name AS album,
        mm.metadata_id_music, mm.codec_name, mm.music_quality, mm.sample_rate, mm.bit_rate, mm.bits_per_raw_sample,
        dc.bg_color, dc.text_color,
        cache_musics.cache_music_id
        FROM (
            SELECT m.id_music
            FROM musics m
            JOIN album_musics am ON am.id_music = m.id_music
            JOIN albums a ON am.id_playlist = a.uid
            $joinCategory
            WHERE $whereCategory AND $privacyCondition $searchClause $cursorClause
            ORDER BY $orderBy
            LIMIT ?
        ) page
        JOIN musics m ON m.id_music = page.id_music
        JOIN album_musics am ON am.id_music = m.id_music
        JOIN albums a ON am.id_playlist = a.uid
        LEFT JOIN metadata_musics mm ON m.id_music = mm.metadata_id_music
        LEFT JOIN cache_musics ON m.id_music = cache_musics.cache_music_id
        LEFT JOIN dominant_colors dc ON m.cover = dc.image_url
        ORDER BY $orderBy";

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
            'type' => 'category',
            'sort' => $effectiveSort,
            'order' => $direction,
            'id' => (int) $last['id_music'],
        ];
        if ($effectiveSort === 'title') {
            $cursorPayload['k'] = (string) $last['title'];
        } elseif ($effectiveSort === 'artist') {
            $cursorPayload['k'] = (string) $last['artist'];
            $cursorPayload['k2'] = (string) $last['title'];
        } elseif ($effectiveSort === 'album') {
            $cursorPayload['k'] = (string) $last['album'];
            $cursorPayload['k2'] = (int) $last['disc_number'];
        } elseif ($effectiveSort === 'disc_number') {
            $cursorPayload['k'] = (int) $last['disc_number'];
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

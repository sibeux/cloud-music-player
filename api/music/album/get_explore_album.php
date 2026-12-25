<?php

require_once __DIR__ . '/get_four_cover.php';

const ALLOWED_EXPLORE_CATEGORIES = [
    1 => 'IndoPride',
    2 => '日本の歌',
    3 => 'Jowo Mletre',
    4 => 'Worldwide',
    5 => 'Instrumental',
];

const EXPLORE_NULL_CREATED_SENTINEL = '1000-01-01 00:00:00';

/**
 * Encode composite keyset cursor as URL-safe base64 JSON (matching v2 songs API).
 */
function encodeExploreCursor(array $payload): string
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
}

/**
 * Decode URL-safe base64 JSON cursor. Returns null if invalid.
 */
function decodeExploreCursor(?string $cursor): ?array
{
    if ($cursor === null || $cursor === '') {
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

/**
 * Mengambil informasi detail kategori (id, nama, cover).
 *
 * @param mysqli $db
 * @param int $categoryId
 * @param string $role
 * @return array|null
 */
function getCategoryExploreInfo($db, int $categoryId, string $role = 'free'): ?array
{
    if (!array_key_exists($categoryId, ALLOWED_EXPLORE_CATEGORIES)) {
        return null;
    }

    $defaultName = ALLOWED_EXPLORE_CATEGORIES[$categoryId];

    $stmt = $db->prepare("SELECT category_id, name, cover FROM categories WHERE category_id = ? LIMIT 1");
    $stmt->bind_param("i", $categoryId);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();
    $stmt->close();

    $name = $row['name'] ?? $defaultName;
    $cover = $row['cover'] ?? null;

    if (empty($cover)) {
        $cover = getFourCoverCategory($db, $categoryId, $role);
    } else {
        $cover = coverUrlFormatter($cover);
    }

    return [
        'id' => $categoryId,
        'name' => $name,
        'cover' => $cover,
    ];
}

/**
 * Mengambil album berdasarkan kategori (atau semua album jika $categoryId === null)
 * dengan keyset / composite cursor pagination tanpa OFFSET.
 *
 * @param mysqli $db
 * @param int|null $categoryId Null berarti semua album (scope=all)
 * @param string $role
 * @param int|string|null $cursor Composite base64url cursor (atau integer uid untuk mode legacy tanpa sort_by)
 * @param int $limit
 * @param string $search
 * @param string|null $sortBy 'default' | 'alphabetical' | 'created' | null
 * @param string $sortDirection 'asc' | 'desc'
 * @return array
 * @throws InvalidArgumentException jika format cursor tidak valid
 */
function getExploreAlbumsByCategory(
    $db,
    ?int $categoryId,
    string $role = 'free',
    int|string|null $cursor = null,
    int $limit = 10,
    string $search = '',
    ?string $sortBy = null,
    string $sortDirection = 'desc'
): array {
    $privacyCondition = in_array($role, ['premium', 'admin'], true) ? '1=1' : 'a.is_private = 0';
    $search = trim($search);
    $pattern = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $fetchLimit = $limit + 1; // Ambil +1 untuk deteksi has_more tanpa COUNT(*)

    $categoryCondition = '';
    $baseTypes = '';
    $baseParams = [];

    if ($categoryId !== null) {
        $categoryCondition = "EXISTS (
            SELECT 1 FROM category_albums ca
            WHERE ca.album_id = a.uid AND ca.category_id = ?
        ) AND ";
        $baseTypes .= 'i';
        $baseParams[] = $categoryId;
    }

    $useCompositeCursor = ($sortBy !== null);
    $effectiveSort = $sortBy ?? 'default';
    $effectiveDir = ($sortDirection === 'asc') ? 'asc' : 'desc';
    $dirSql = $effectiveDir === 'asc' ? 'ASC' : 'DESC';
    $op = $effectiveDir === 'asc' ? '>' : '<';

    $decodedCursor = null;
    $legacyUidCursor = null;

    if ($cursor !== null && $cursor !== '') {
        $cursorStr = (string) $cursor;
        if ($useCompositeCursor) {
            if (ctype_digit($cursorStr)) {
                throw new InvalidArgumentException('Invalid cursor format for sorted explore request.');
            }
            $decodedCursor = decodeExploreCursor($cursorStr);
            if ($decodedCursor === null) {
                throw new InvalidArgumentException('Invalid cursor format.');
            }
            $cursorSort = $decodedCursor['s'] ?? null;
            $cursorDir = $decodedCursor['d'] ?? null;
            if ($cursorSort !== $effectiveSort || $cursorDir !== $effectiveDir) {
                throw new InvalidArgumentException('Cursor does not match current sort/direction parameters.');
            }
        } else {
            if (ctype_digit($cursorStr) && (int) $cursorStr > 0) {
                $legacyUidCursor = (int) $cursorStr;
            }
        }
    }

    $types = $baseTypes . 'sss';
    $params = array_merge($baseParams, [$search, $pattern, $pattern]);

    if ($effectiveSort === 'created') {
        $cursorClause = '';
        $types = 's' . $baseTypes . 'sss';
        $params = array_merge([EXPLORE_NULL_CREATED_SENTINEL], $baseParams, [$search, $pattern, $pattern]);
        if ($decodedCursor !== null) {
            $cursorKey = (string) ($decodedCursor['k'] ?? EXPLORE_NULL_CREATED_SENTINEL);
            $cursorId = (int) ($decodedCursor['id'] ?? 0);
            $cursorClause = "AND (COALESCE(am_agg.created_at, ?) $op ? OR (COALESCE(am_agg.created_at, ?) = ? AND a.uid $op ?))";
            $types .= 'ssssi';
            array_push(
                $params,
                EXPLORE_NULL_CREATED_SENTINEL,
                $cursorKey,
                EXPLORE_NULL_CREATED_SENTINEL,
                $cursorKey,
                $cursorId
            );
        }
        $types .= 'i';
        $params[] = $fetchLimit;

        $query = "SELECT
            page.uid,
            page.name,
            page.image,
            page.author,
            page.have_disc,
            (SELECT MIN(dc.bg_color) FROM dominant_colors dc WHERE dc.image_url = page.image) AS bg_color,
            page.created_at
        FROM (
            SELECT
                a.uid,
                a.name,
                a.image,
                a.author,
                a.have_disc,
                am_agg.created_at,
                COALESCE(am_agg.created_at, ?) AS sort_created_at
            FROM albums a
            LEFT JOIN (
                SELECT id_playlist, MIN(date_created) AS created_at
                FROM album_musics
                GROUP BY id_playlist
            ) am_agg ON am_agg.id_playlist = a.uid
            WHERE $categoryCondition$privacyCondition
                AND (? = '' OR a.name LIKE ? ESCAPE '!' OR a.author LIKE ? ESCAPE '!')
                $cursorClause
            ORDER BY sort_created_at $dirSql, a.uid $dirSql
            LIMIT ?
        ) page
        ORDER BY page.sort_created_at $dirSql, page.uid $dirSql";
    } else {
        // Deferred join for 'default' (a.uid) and 'alphabetical' (a.name, a.uid):
        // filter, sort, and LIMIT strictly on albums table before fetching bg_color & created_at.
        $cursorClause = '';
        if ($effectiveSort === 'alphabetical') {
            if ($decodedCursor !== null) {
                $cursorKey = (string) ($decodedCursor['k'] ?? '');
                $cursorId = (int) ($decodedCursor['id'] ?? 0);
                $cursorClause = "AND (a.name $op ? OR (a.name = ? AND a.uid $op ?))";
                $types .= 'ssi';
                array_push($params, $cursorKey, $cursorKey, $cursorId);
            }
            $orderBy = "a.name $dirSql, a.uid $dirSql";
            $outerOrderBy = "page.name $dirSql, page.uid $dirSql";
        } else {
            // default (a.uid)
            $uidCursor = $decodedCursor !== null ? (int) ($decodedCursor['id'] ?? 0) : $legacyUidCursor;
            if ($uidCursor !== null && $uidCursor > 0) {
                $cursorClause = "AND a.uid $op ?";
                $types .= 'i';
                $params[] = $uidCursor;
            }
            $orderBy = "a.uid $dirSql";
            $outerOrderBy = "page.uid $dirSql";
        }

        $types .= 'i';
        $params[] = $fetchLimit;

        $query = "SELECT
            page.uid,
            page.name,
            page.image,
            page.author,
            page.have_disc,
            (SELECT MIN(dc.bg_color) FROM dominant_colors dc WHERE dc.image_url = page.image) AS bg_color,
            (
                SELECT MIN(am.date_created)
                FROM album_musics am
                WHERE am.id_playlist = page.uid
            ) AS created_at
        FROM (
            SELECT
                a.uid,
                a.name,
                a.image,
                a.author,
                a.have_disc
            FROM albums a
            WHERE $categoryCondition$privacyCondition
                AND (? = '' OR a.name LIKE ? ESCAPE '!' OR a.author LIKE ? ESCAPE '!')
                $cursorClause
            ORDER BY $orderBy
            LIMIT ?
        ) page
        ORDER BY $outerOrderBy";
    }

    $stmt = $db->prepare($query);
    $stmt->bind_param($types, ...$params);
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
            'have_disc' => (int) $row['have_disc'],
            'created_at' => $row['created_at'],
        ];
    }
    $stmt->close();

    $hasMore = count($albums) > $limit;
    if ($hasMore) {
        $albums = array_slice($albums, 0, $limit);
    }

    $nextCursor = null;
    if (!empty($albums) && $hasMore) {
        $lastItem = end($albums);
        if ($useCompositeCursor) {
            $cursorPayload = [
                's' => $effectiveSort,
                'd' => $effectiveDir,
                'id' => $lastItem['id'],
            ];
            if ($effectiveSort === 'alphabetical') {
                $cursorPayload['k'] = (string) $lastItem['title'];
            } elseif ($effectiveSort === 'created') {
                $cursorPayload['k'] = $lastItem['created_at'] ?: EXPLORE_NULL_CREATED_SENTINEL;
            }
            $nextCursor = encodeExploreCursor($cursorPayload);
        } else {
            $nextCursor = $lastItem['id'];
        }
    }

    return [
        'albums' => $albums,
        'next_cursor' => $nextCursor,
        'has_more' => $hasMore,
    ];
}

/**
 * Mengambil section untuk seluruh 5 kategori yang diperbolehkan.
 *
 * @param mysqli $db
 * @param string $role
 * @param int $limitPerCategory
 * @return array
 */
function getAllExploreCategories($db, string $role = 'free', int $limitPerCategory = 10): array
{
    $sections = [];

    foreach (ALLOWED_EXPLORE_CATEGORIES as $categoryId => $categoryName) {
        $categoryInfo = getCategoryExploreInfo($db, $categoryId, $role);
        $exploreData = getExploreAlbumsByCategory($db, $categoryId, $role, null, $limitPerCategory);

        $sections[] = [
            'category' => $categoryInfo,
            'albums' => $exploreData['albums'],
            'next_cursor' => $exploreData['next_cursor'],
            'has_more' => $exploreData['has_more'],
        ];
    }

    return $sections;
}

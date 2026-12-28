<?php

function get_album($db, $userId, $role = 'free', $search = '', ?int $limit = null, int $offset = 0, string $sort = 'uid')
{
    // Premium dan admin melihat semua album; free hanya melihat album publik.
    $privacyCondition = in_array($role, ['premium', 'admin'], true) ? '1=1' : 'a.is_private = 0';

    $sortNormalized = strtolower(trim($sort));
    if ($sortNormalized === 'title' || $sortNormalized === 'alphabetical') {
        $innerOrderBy = "ap.created_at IS NULL ASC,
        ap.created_at ASC,
        LOWER(a.name) ASC,
        a.uid DESC";
        $outerOrderBy = "albums_page.pin_at IS NULL ASC,
        albums_page.pin_at ASC,
        LOWER(albums_page.name) ASC,
        albums_page.uid DESC";
    } else {
        $innerOrderBy = "ap.created_at IS NULL ASC,
        ap.created_at ASC,
        GREATEST(
            COALESCE(rm.played_at, '1000-01-01'),
            COALESCE(am.created_at, '1000-01-01')
        ) DESC,
        a.uid DESC";
        $outerOrderBy = "albums_page.pin_at IS NULL ASC,
        albums_page.pin_at ASC,
        GREATEST(
            COALESCE(albums_page.played_at, '1000-01-01'),
            COALESCE(albums_page.created_at, '1000-01-01')
        ) DESC,
        albums_page.uid DESC";
    }

    $paginationSql = '';
    $types = "iisss";
    $params = [$userId, $userId, $search, $search, $search];
    if ($limit !== null && $limit > 0) {
        $paginationSql = " LIMIT ? OFFSET ?";
        $types .= "ii";
        $params[] = $limit;
        $params[] = max(0, $offset);
    }

    // Use grouped derived-table joins instead of per-row correlated subqueries,
    // and join dominant_colors only after ORDER BY / LIMIT.
    $query = "SELECT
        albums_page.uid,
        albums_page.name,
        albums_page.image,
        albums_page.author,
        albums_page.have_disc,
        dc.bg_color,
        albums_page.played_at,
        albums_page.pin_at,
        albums_page.created_at
    FROM (
        SELECT
            a.uid,
            a.name,
            a.image,
            a.author,
            a.have_disc,
            rm.played_at,
            ap.created_at AS pin_at,
            am.created_at
        FROM albums a
        LEFT JOIN (
            SELECT recentable_album_id, MAX(played_at) AS played_at
            FROM recent_musics
            WHERE recentable_album_type = 'album'
                AND user_id = ?
            GROUP BY recentable_album_id
        ) rm
            ON rm.recentable_album_id = a.uid
        LEFT JOIN (
            SELECT id_playlist, MIN(date_created) AS created_at
            FROM album_musics
            GROUP BY id_playlist
        ) am
            ON am.id_playlist = a.uid
        LEFT JOIN album_pins ap
            ON ap.pinnable_album_id = a.uid
            AND ap.pinnable_album_type = 'album'
            AND ap.user_id = ?
        WHERE $privacyCondition
            AND (
                ? = ''
                OR a.name LIKE CONCAT('%', ?, '%')
                OR a.author LIKE CONCAT('%', ?, '%')
            )
        ORDER BY
            $innerOrderBy$paginationSql
    ) AS albums_page
    LEFT JOIN dominant_colors dc
        ON albums_page.image = dc.image_url
    ORDER BY
        $outerOrderBy;";

    $stmt = $db->prepare($query);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();
    // Pakai while agar semua data bisa masuk ke array
    $data = [];
    while ($row = $result->fetch_assoc()) {
        $data[] = [
            'id' => $row['uid'],
            'type' => 'album',
            'title' => $row['name'],
            'cover' => coverUrlFormatter($row['image']),
            'bg_color' => $row['bg_color'],
            'author' => $row['author'],
            'played_at' => $row['played_at'],
            'pin_at' => $row['pin_at'],
            'have_disc' => $row['have_disc'],
            'created_at' => $row['created_at'],
        ];
    }
    return $data;
}

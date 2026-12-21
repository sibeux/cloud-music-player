<?php

function get_album($db, $userId, $role = 'free', $search = '', ?int $limit = null, int $offset = 0, string $sort = 'uid')
{
    // Premium dan admin melihat semua album; free hanya melihat album publik.
    $privacyCondition = in_array($role, ['premium', 'admin'], true) ? '1=1' : 'a.is_private = 0';

    $sortNormalized = strtolower(trim($sort));
    if ($sortNormalized === 'title' || $sortNormalized === 'alphabetical') {
        $orderBy = "pin_at IS NULL ASC,
        pin_at ASC,
        LOWER(name) ASC,
        uid DESC";
    } else {
        $orderBy = "pin_at IS NULL ASC,
        pin_at ASC,
        GREATEST(
            COALESCE(played_at, '1000-01-01'),
            COALESCE(created_at, '1000-01-01')
        ) DESC,
        uid DESC";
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

    $query = "SELECT *
    FROM (
        SELECT
            a.uid,
            a.name,
            a.image,
            a.author,
            a.have_disc,
            dc.bg_color,
            (
                SELECT MAX(rm.played_at)
                FROM recent_musics rm
                WHERE rm.recentable_album_id = a.uid
                    AND rm.recentable_album_type = 'album'
                    AND rm.user_id = ?
            ) AS played_at,
            ap.created_at AS pin_at,
            (
                SELECT MIN(am3.date_created)
                FROM album_musics am3
                WHERE am3.id_playlist = a.uid
            ) AS created_at
        FROM albums a
        LEFT JOIN dominant_colors dc
            ON a.image = dc.image_url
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
    ) AS albums_sorted
    ORDER BY
        $orderBy$paginationSql;";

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

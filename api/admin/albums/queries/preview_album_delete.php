<?php

class AlbumDeleteException extends RuntimeException
{
    public $httpStatus;
    public $errorCode;

    public function __construct(int $httpStatus, string $errorCode, string $message)
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
        $this->errorCode = $errorCode;
    }
}

const ALBUM_DELETE_CORE_TABLES = [
    'albums',
    'album_musics',
    'musics',
];

const ALBUM_DELETE_OPTIONAL_TABLES = [
    'metadata_musics',
    'playlist_musics',
    'cache_musics',
    'cybeat_music_artists',
    'cybeat_music_lyrics',
    'recent_musics',
    'category_albums',
    'cybeat_album_library',
    'album_pins',
];

function getAlbumDeleteTableEngines(mysqli $db): array
{
    $allTables = array_merge(ALBUM_DELETE_CORE_TABLES, ALBUM_DELETE_OPTIONAL_TABLES);
    $placeholders = implode(',', array_fill(0, count($allTables), '?'));
    $types = str_repeat('s', count($allTables));

    $stmt = $db->prepare(
        "SELECT TABLE_NAME, ENGINE
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME IN ($placeholders)"
    );
    $stmt->bind_param($types, ...$allTables);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $engines = [];
    foreach ($rows as $row) {
        $engines[$row['TABLE_NAME']] = strtoupper((string) $row['ENGINE']);
    }

    return $engines;
}

function buildIntInClause(array $ids): array
{
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('i', count($ids));
    return [$placeholders, $types];
}

function countRowsByMusicIds(mysqli $db, string $table, string $column, array $musicIds): int
{
    if (empty($musicIds)) {
        return 0;
    }

    [$placeholders, $types] = buildIntInClause($musicIds);
    $stmt = $db->prepare("SELECT COUNT(*) AS total FROM `$table` WHERE `$column` IN ($placeholders)");
    $stmt->bind_param($types, ...$musicIds);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return (int) ($row['total'] ?? 0);
}

function countRowsByAlbumId(mysqli $db, string $table, string $column, int $albumId, ?string $typeColumn = null): int
{
    if ($typeColumn !== null) {
        $stmt = $db->prepare("SELECT COUNT(*) AS total FROM `$table` WHERE `$column` = ? AND `$typeColumn` = 'album'");
    } else {
        $stmt = $db->prepare("SELECT COUNT(*) AS total FROM `$table` WHERE `$column` = ?");
    }
    $stmt->bind_param('i', $albumId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return (int) ($row['total'] ?? 0);
}

function previewAlbumDelete(mysqli $db, int $albumId): array
{
    if ($albumId < 1) {
        throw new AlbumDeleteException(422, 'invalid_album_id', 'Provide a valid album_id.');
    }

    $stmt = $db->prepare(
        'SELECT uid AS id, name, author, image AS cover, have_disc, is_private
         FROM albums
         WHERE uid = ?
         LIMIT 1'
    );
    $stmt->bind_param('i', $albumId);
    $stmt->execute();
    $album = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$album) {
        throw new AlbumDeleteException(404, 'album_not_found', 'Album not found.');
    }

    $engines = getAlbumDeleteTableEngines($db);

    $musicStmt = $db->prepare(
        'SELECT DISTINCT id_music
         FROM album_musics
         WHERE id_playlist = ?
         ORDER BY id_music ASC'
    );
    $musicStmt->bind_param('i', $albumId);
    $musicStmt->execute();
    $musicRows = $musicStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $musicStmt->close();

    $musicIds = array_values(array_filter(array_map('intval', array_column($musicRows, 'id_music')), fn ($id) => $id > 0));

    $sharedSongCount = 0;
    if (!empty($musicIds)) {
        [$placeholders, $types] = buildIntInClause($musicIds);
        $params = array_merge([$albumId], $musicIds);
        $sharedStmt = $db->prepare(
            "SELECT COUNT(DISTINCT id_music) AS total
             FROM album_musics
             WHERE id_playlist <> ? AND id_music IN ($placeholders)"
        );
        $sharedStmt->bind_param('i' . $types, ...$params);
        $sharedStmt->execute();
        $sharedSongCount = (int) ($sharedStmt->get_result()->fetch_assoc()['total'] ?? 0);
        $sharedStmt->close();
    }

    $albumMusicsCount = countRowsByAlbumId($db, 'album_musics', 'id_playlist', $albumId);
    if (!empty($musicIds)) {
        [$placeholders, $types] = buildIntInClause($musicIds);
        $params = array_merge([$albumId], $musicIds);
        $extraStmt = $db->prepare(
            "SELECT COUNT(*) AS total
             FROM album_musics
             WHERE id_playlist <> ? AND id_music IN ($placeholders)"
        );
        $extraStmt->bind_param('i' . $types, ...$params);
        $extraStmt->execute();
        $albumMusicsCount += (int) ($extraStmt->get_result()->fetch_assoc()['total'] ?? 0);
        $extraStmt->close();
    }

    $recentCount = 0;
    if (isset($engines['recent_musics'])) {
        if (!empty($musicIds)) {
            [$placeholders, $types] = buildIntInClause($musicIds);
            $params = array_merge([$albumId], $musicIds);
            $recentStmt = $db->prepare(
                "SELECT COUNT(*) AS total
                 FROM recent_musics
                 WHERE (recentable_album_id = ? AND recentable_album_type = 'album')
                    OR uid_music IN ($placeholders)"
            );
            $recentStmt->bind_param('i' . $types, ...$params);
        } else {
            $recentStmt = $db->prepare(
                "SELECT COUNT(*) AS total
                 FROM recent_musics
                 WHERE recentable_album_id = ? AND recentable_album_type = 'album'"
            );
            $recentStmt->bind_param('i', $albumId);
        }
        $recentStmt->execute();
        $recentCount = (int) ($recentStmt->get_result()->fetch_assoc()['total'] ?? 0);
        $recentStmt->close();
    }

    return [
        'album' => [
            'id' => (int) $album['id'],
            'name' => (string) $album['name'],
            'author' => (string) ($album['author'] ?? ''),
            'cover' => $album['cover'] ?? null,
            'have_disc' => (int) $album['have_disc'],
            'is_private' => (int) $album['is_private'],
        ],
        'impact' => [
            'musics' => countRowsByMusicIds($db, 'musics', 'id_music', $musicIds),
            'shared_song_count' => $sharedSongCount,
            'album_musics' => $albumMusicsCount,
            'metadata_musics' => isset($engines['metadata_musics']) ? countRowsByMusicIds($db, 'metadata_musics', 'metadata_id_music', $musicIds) : 0,
            'playlist_musics' => isset($engines['playlist_musics']) ? countRowsByMusicIds($db, 'playlist_musics', 'id_music', $musicIds) : 0,
            'cache_musics' => isset($engines['cache_musics']) ? countRowsByMusicIds($db, 'cache_musics', 'cache_music_id', $musicIds) : 0,
            'cybeat_music_artists' => isset($engines['cybeat_music_artists']) ? countRowsByMusicIds($db, 'cybeat_music_artists', 'id_music', $musicIds) : 0,
            'cybeat_music_lyrics' => isset($engines['cybeat_music_lyrics']) ? countRowsByMusicIds($db, 'cybeat_music_lyrics', 'music_id', $musicIds) : 0,
            'recent_musics' => $recentCount,
            'category_albums' => isset($engines['category_albums']) ? countRowsByAlbumId($db, 'category_albums', 'album_id', $albumId) : 0,
            'cybeat_album_library' => isset($engines['cybeat_album_library']) ? countRowsByAlbumId($db, 'cybeat_album_library', 'album_id', $albumId) : 0,
            'album_pins' => isset($engines['album_pins']) ? countRowsByAlbumId($db, 'album_pins', 'pinnable_album_id', $albumId, 'pinnable_album_type') : 0,
        ],
    ];
}

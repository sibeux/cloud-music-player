<?php

require_once __DIR__ . '/../queries/preview_album_delete.php';

function ensureAlbumDeleteTablesTransactional(array $engines): void
{
    foreach (ALBUM_DELETE_CORE_TABLES as $table) {
        if (($engines[$table] ?? null) !== 'INNODB') {
            throw new AlbumDeleteException(
                409,
                'album_delete_requires_innodb',
                'Required album and music tables must use InnoDB for safe permanent deletion.'
            );
        }
    }
}

function deleteByMusicIds(mysqli $db, string $table, string $column, array $musicIds): int
{
    if (empty($musicIds)) {
        return 0;
    }

    [$placeholders, $types] = buildIntInClause($musicIds);
    $stmt = $db->prepare("DELETE FROM `$table` WHERE `$column` IN ($placeholders)");
    $stmt->bind_param($types, ...$musicIds);
    $stmt->execute();
    $affected = max(0, (int) $stmt->affected_rows);
    $stmt->close();

    return $affected;
}

function deleteByAlbumId(mysqli $db, string $table, string $column, int $albumId, ?string $typeColumn = null): int
{
    if ($typeColumn !== null) {
        $stmt = $db->prepare("DELETE FROM `$table` WHERE `$column` = ? AND `$typeColumn` = 'album'");
    } else {
        $stmt = $db->prepare("DELETE FROM `$table` WHERE `$column` = ?");
    }
    $stmt->bind_param('i', $albumId);
    $stmt->execute();
    $affected = max(0, (int) $stmt->affected_rows);
    $stmt->close();

    return $affected;
}

function deleteAlbumPermanently(mysqli $db, int $albumId, $confirmAlbumName): array
{
    if ($albumId < 1) {
        throw new AlbumDeleteException(422, 'invalid_album_id', 'Provide a valid album_id.');
    }

    if (!is_string($confirmAlbumName) || trim($confirmAlbumName) === '') {
        throw new AlbumDeleteException(422, 'album_name_confirmation_required', 'Type the album name to confirm permanent deletion.');
    }

    $engines = getAlbumDeleteTableEngines($db);
    ensureAlbumDeleteTablesTransactional($engines);

    $db->begin_transaction();

    try {
        $albumStmt = $db->prepare(
            'SELECT uid AS id, name, author, image AS cover
             FROM albums
             WHERE uid = ?
             LIMIT 1
             FOR UPDATE'
        );
        $albumStmt->bind_param('i', $albumId);
        $albumStmt->execute();
        $album = $albumStmt->get_result()->fetch_assoc();
        $albumStmt->close();

        if (!$album) {
            throw new AlbumDeleteException(404, 'album_not_found', 'Album not found.');
        }

        if (trim($confirmAlbumName) !== trim((string) $album['name'])) {
            throw new AlbumDeleteException(409, 'album_name_mismatch', 'Confirmation name does not match the current album name.');
        }

        $musicStmt = $db->prepare(
            'SELECT DISTINCT id_music
             FROM album_musics
             WHERE id_playlist = ?
             ORDER BY id_music ASC
             FOR UPDATE'
        );
        $musicStmt->bind_param('i', $albumId);
        $musicStmt->execute();
        $musicRows = $musicStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $musicStmt->close();

        $musicIds = array_values(array_filter(array_map('intval', array_column($musicRows, 'id_music')), fn ($id) => $id > 0));

        $deleted = [
            'metadata_musics' => 0,
            'playlist_musics' => 0,
            'cache_musics' => 0,
            'cybeat_music_artists' => 0,
            'cybeat_music_lyrics' => 0,
            'recent_musics' => 0,
            'category_albums' => 0,
            'cybeat_album_library' => 0,
            'album_pins' => 0,
            'album_musics' => 0,
            'musics' => 0,
            'albums' => 0,
        ];

        // Delete music child records first.
        if (isset($engines['metadata_musics'])) {
            $deleted['metadata_musics'] = deleteByMusicIds($db, 'metadata_musics', 'metadata_id_music', $musicIds);
        }
        if (isset($engines['playlist_musics'])) {
            $deleted['playlist_musics'] = deleteByMusicIds($db, 'playlist_musics', 'id_music', $musicIds);
        }
        if (isset($engines['cache_musics'])) {
            $deleted['cache_musics'] = deleteByMusicIds($db, 'cache_musics', 'cache_music_id', $musicIds);
        }
        if (isset($engines['cybeat_music_artists'])) {
            $deleted['cybeat_music_artists'] = deleteByMusicIds($db, 'cybeat_music_artists', 'id_music', $musicIds);
        }
        if (isset($engines['cybeat_music_lyrics'])) {
            $deleted['cybeat_music_lyrics'] = deleteByMusicIds($db, 'cybeat_music_lyrics', 'music_id', $musicIds);
        }

        // Delete recent history linked either to this album or to any of its songs.
        if (isset($engines['recent_musics'])) {
            if (!empty($musicIds)) {
                [$placeholders, $types] = buildIntInClause($musicIds);
                $params = array_merge([$albumId], $musicIds);
                $recentStmt = $db->prepare(
                    "DELETE FROM recent_musics
                     WHERE (recentable_album_id = ? AND recentable_album_type = 'album')
                        OR uid_music IN ($placeholders)"
                );
                $recentStmt->bind_param('i' . $types, ...$params);
            } else {
                $recentStmt = $db->prepare(
                    "DELETE FROM recent_musics
                     WHERE recentable_album_id = ? AND recentable_album_type = 'album'"
                );
                $recentStmt->bind_param('i', $albumId);
            }
            $recentStmt->execute();
            $deleted['recent_musics'] = max(0, (int) $recentStmt->affected_rows);
            $recentStmt->close();
        }

        // Delete album-level relations.
        if (isset($engines['category_albums'])) {
            $deleted['category_albums'] = deleteByAlbumId($db, 'category_albums', 'album_id', $albumId);
        }
        if (isset($engines['cybeat_album_library'])) {
            $deleted['cybeat_album_library'] = deleteByAlbumId($db, 'cybeat_album_library', 'album_id', $albumId);
        }
        if (isset($engines['album_pins'])) {
            $deleted['album_pins'] = deleteByAlbumId($db, 'album_pins', 'pinnable_album_id', $albumId, 'pinnable_album_type');
        }

        // Delete album_musics links (for this album and any remaining links to the deleted songs).
        $deleted['album_musics'] = deleteByAlbumId($db, 'album_musics', 'id_playlist', $albumId);
        if (!empty($musicIds)) {
            $deleted['album_musics'] += deleteByMusicIds($db, 'album_musics', 'id_music', $musicIds);
        }

        // Delete songs and then the album itself.
        $deleted['musics'] = deleteByMusicIds($db, 'musics', 'id_music', $musicIds);

        $deleteAlbumStmt = $db->prepare('DELETE FROM albums WHERE uid = ?');
        $deleteAlbumStmt->bind_param('i', $albumId);
        $deleteAlbumStmt->execute();
        $deleted['albums'] = max(0, (int) $deleteAlbumStmt->affected_rows);
        $deleteAlbumStmt->close();

        if ($deleted['albums'] !== 1) {
            throw new RuntimeException('Album was not deleted.');
        }

        $db->commit();

        return [
            'deleted_album' => [
                'id' => (int) $album['id'],
                'name' => (string) $album['name'],
                'author' => (string) ($album['author'] ?? ''),
                'cover' => $album['cover'] ?? null,
            ],
            'deleted_counts' => $deleted,
        ];
    } catch (Throwable $error) {
        $db->rollback();
        throw $error;
    }
}

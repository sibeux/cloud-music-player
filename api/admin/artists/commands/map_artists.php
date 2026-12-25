<?php

class ArtistMapException extends RuntimeException
{
    public $httpStatus;
    public $errorCode;

    public function __construct($httpStatus, $errorCode, $message)
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
        $this->errorCode = $errorCode;
    }
}

function normalizePositiveIdList($rawIds, $fieldName)
{
    if (!is_array($rawIds) || count($rawIds) === 0) {
        throw new ArtistMapException(422, 'invalid_' . $fieldName, $fieldName . ' must be a non-empty array of positive integers.');
    }

    $ids = [];
    foreach ($rawIds as $rawId) {
        if (is_bool($rawId)) {
            throw new ArtistMapException(422, 'invalid_' . $fieldName, 'Each ID in ' . $fieldName . ' must be a positive integer.');
        }
        $id = filter_var($rawId, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) {
            throw new ArtistMapException(422, 'invalid_' . $fieldName, 'Each ID in ' . $fieldName . ' must be a positive integer.');
        }
        $ids[] = (int) $id;
    }

    return array_values(array_unique($ids));
}

function ensureArtistMapTablesTransactional($db)
{
    $result = $db->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('cybeat_artists', 'cybeat_music_artists', 'musics')");
    $engines = [];
    while ($row = $result->fetch_assoc()) {
        $engines[$row['TABLE_NAME']] = strtoupper((string) $row['ENGINE']);
    }
    $result->free();

    foreach (['cybeat_artists', 'cybeat_music_artists', 'musics'] as $table) {
        if (($engines[$table] ?? null) !== 'INNODB') {
            throw new ArtistMapException(409, 'artist_map_requires_innodb', 'Artist, song link, and music tables must use InnoDB for safe mapping.');
        }
    }
}

function mapArtistsToSongs($db, $rawMusicIds, $rawArtistIds)
{
    $musicIds = normalizePositiveIdList($rawMusicIds, 'music_ids');
    $artistIds = normalizePositiveIdList($rawArtistIds, 'artist_ids');

    ensureArtistMapTablesTransactional($db);
    $db->begin_transaction();

    try {
        // Validate music IDs exist
        $musicPlaceholders = implode(',', array_fill(0, count($musicIds), '?'));
        $musicTypes = str_repeat('i', count($musicIds));
        $stmt = $db->prepare("SELECT id_music FROM musics WHERE id_music IN ($musicPlaceholders) FOR UPDATE");
        $stmt->bind_param($musicTypes, ...$musicIds);
        $stmt->execute();
        $foundMusicRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $foundMusicIds = array_map('intval', array_column($foundMusicRows, 'id_music'));
        $missingMusicIds = array_values(array_diff($musicIds, $foundMusicIds));
        if ($missingMusicIds) {
            throw new ArtistMapException(404, 'music_not_found', 'Some music IDs were not found: ' . implode(', ', $missingMusicIds) . '.');
        }

        // Validate artist IDs exist
        $artistPlaceholders = implode(',', array_fill(0, count($artistIds), '?'));
        $artistTypes = str_repeat('i', count($artistIds));
        $stmt = $db->prepare("SELECT id_artist, name FROM cybeat_artists WHERE id_artist IN ($artistPlaceholders) ORDER BY id_artist ASC FOR UPDATE");
        $stmt->bind_param($artistTypes, ...$artistIds);
        $stmt->execute();
        $foundArtistRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $foundArtistIds = array_map('intval', array_column($foundArtistRows, 'id_artist'));
        $missingArtistIds = array_values(array_diff($artistIds, $foundArtistIds));
        if ($missingArtistIds) {
            throw new ArtistMapException(404, 'artist_not_found', 'Some artist IDs were not found: ' . implode(', ', $missingArtistIds) . '.');
        }

        $artists = array_map(function ($row) {
            return [
                'id_artist' => (int) $row['id_artist'],
                'name' => $row['name'],
            ];
        }, $foundArtistRows);

        $linkedCount = 0;
        $stmt = $db->prepare('INSERT IGNORE INTO cybeat_music_artists (id_music, id_artist) VALUES (?, ?)');
        foreach ($musicIds as $musicId) {
            foreach ($artistIds as $artistId) {
                $stmt->bind_param('ii', $musicId, $artistId);
                $stmt->execute();
                if ($stmt->affected_rows > 0) {
                    $linkedCount++;
                }
            }
        }
        $stmt->close();

        $db->commit();

        $musicCount = count($musicIds);
        $artistCount = count($artistIds);
        $totalPairs = $musicCount * $artistCount;

        return [
            'music_count' => $musicCount,
            'artist_count' => $artistCount,
            'total_pairs' => $totalPairs,
            'linked_count' => $linkedCount,
            'already_linked_count' => $totalPairs - $linkedCount,
            'music_ids' => $musicIds,
            'artists' => $artists,
        ];
    } catch (Throwable $error) {
        $db->rollback();
        throw $error;
    }
}

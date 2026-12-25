<?php

class MusicMetadataException extends RuntimeException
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

function normalizeOptionalString($input, string $key, int $maxLength, bool $allowNull = true): array
{
    if (!array_key_exists($key, $input)) {
        return [false, null];
    }

    $value = $input[$key];
    if ($value === null) {
        if ($allowNull) {
            return [true, null];
        }
        throw new MusicMetadataException(422, 'invalid_' . $key, $key . ' cannot be null.');
    }

    if (!is_string($value)) {
        throw new MusicMetadataException(422, 'invalid_' . $key, $key . ' must be a string.');
    }

    $trimmed = trim($value);
    if (mb_strlen($trimmed) > $maxLength) {
        throw new MusicMetadataException(422, 'invalid_' . $key, $key . ' must be at most ' . $maxLength . ' characters.');
    }

    return [true, $trimmed];
}

function normalizeArtistIdList($rawIds): array
{
    if (!is_array($rawIds)) {
        throw new MusicMetadataException(422, 'invalid_artist_ids', 'artist_ids must be an array of positive integers.');
    }

    $ids = [];
    foreach ($rawIds as $rawId) {
        if (is_bool($rawId)) {
            throw new MusicMetadataException(422, 'invalid_artist_ids', 'Each ID in artist_ids must be a positive integer.');
        }
        $id = filter_var($rawId, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) {
            throw new MusicMetadataException(422, 'invalid_artist_ids', 'Each ID in artist_ids must be a positive integer.');
        }
        $ids[] = (int) $id;
    }

    return array_values(array_unique($ids));
}

function ensureMusicMetadataTablesTransactional(mysqli $db): void
{
    $result = $db->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('musics', 'metadata_musics', 'cybeat_artists', 'cybeat_music_artists')");
    $engines = [];
    while ($row = $result->fetch_assoc()) {
        $engines[$row['TABLE_NAME']] = strtoupper((string) $row['ENGINE']);
    }
    $result->free();

    foreach (['musics', 'cybeat_artists', 'cybeat_music_artists'] as $table) {
        if (($engines[$table] ?? null) !== 'INNODB') {
            throw new MusicMetadataException(409, 'music_edit_requires_innodb', 'Required music and artist tables must use InnoDB for safe updates.');
        }
    }
}

function fetchMusicMetadata(mysqli $db, int $musicId, bool $lock = false): array
{
    $sql = "SELECT
            m.id_music, m.title, m.artist, m.cover, m.disc_number,
            mm.metadata_id_music, mm.codec_name, mm.music_quality, mm.sample_rate, mm.bit_rate, mm.bits_per_raw_sample
        FROM musics m
        LEFT JOIN metadata_musics mm ON mm.metadata_id_music = m.id_music
        WHERE m.id_music = ?
        LIMIT 1" . ($lock ? ' FOR UPDATE' : '');

    $stmt = $db->prepare($sql);
    $stmt->bind_param('i', $musicId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        throw new MusicMetadataException(404, 'music_not_found', 'Music not found.');
    }

    $artistStmt = $db->prepare("SELECT a.id_artist, a.name
        FROM cybeat_music_artists ma
        JOIN cybeat_artists a ON a.id_artist = ma.id_artist
        WHERE ma.id_music = ?
        ORDER BY ma.id_artist ASC");
    $artistStmt->bind_param('i', $musicId);
    $artistStmt->execute();
    $artistRows = $artistStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $artistStmt->close();

    $artists = array_map(function ($artist) {
        return [
            'id_artist' => (int) $artist['id_artist'],
            'name' => $artist['name'],
        ];
    }, $artistRows);

    return [
        'id_music' => (int) $row['id_music'],
        'title' => (string) ($row['title'] ?? ''),
        'artist' => (string) ($row['artist'] ?? ''),
        'artists' => $artists,
        'cover' => (string) ($row['cover'] ?? ''),
        'disc_number' => isset($row['disc_number']) ? (int) $row['disc_number'] : 1,
        'metadata_id_music' => isset($row['metadata_id_music']) ? (int) $row['metadata_id_music'] : null,
        'codec_name' => $row['codec_name'] ?? null,
        'music_quality' => $row['music_quality'] ?? null,
        'sample_rate' => $row['sample_rate'] ?? null,
        'bit_rate' => $row['bit_rate'] ?? null,
        'bits_per_raw_sample' => $row['bits_per_raw_sample'] ?? null,
    ];
}

function updateMusicMetadata(mysqli $db, array $input): array
{
    $musicId = filter_var($input['music_id'] ?? $input['id_music'] ?? null, FILTER_VALIDATE_INT);
    if (!$musicId || $musicId < 1) {
        throw new MusicMetadataException(422, 'invalid_music_id', 'Provide a valid music_id.');
    }

    [$hasTitle, $title] = normalizeOptionalString($input, 'title', 255, false);
    if ($hasTitle && $title === '') {
        throw new MusicMetadataException(422, 'title_required', 'Song title cannot be empty.');
    }

    [$hasArtist, $artist] = normalizeOptionalString($input, 'artist', 255, false);
    if ($hasArtist && $artist === '') {
        throw new MusicMetadataException(422, 'artist_required', 'Artist credit cannot be empty.');
    }

    [$hasCover, $cover] = normalizeOptionalString($input, 'cover', 2048, true);

    $hasDiscNumber = array_key_exists('disc_number', $input);
    $discNumber = null;
    if ($hasDiscNumber) {
        if (is_bool($input['disc_number'])) {
            throw new MusicMetadataException(422, 'invalid_disc_number', 'disc_number must be a positive integer.');
        }
        $discNumber = filter_var($input['disc_number'], FILTER_VALIDATE_INT);
        if (!$discNumber || $discNumber < 1 || $discNumber > 999) {
            throw new MusicMetadataException(422, 'invalid_disc_number', 'disc_number must be an integer between 1 and 999.');
        }
        $discNumber = (int) $discNumber;
    }

    $hasArtistIds = array_key_exists('artist_ids', $input);
    $artistIds = $hasArtistIds ? normalizeArtistIdList($input['artist_ids']) : [];

    [$hasCodecName, $codecName] = normalizeOptionalString($input, 'codec_name', 64, true);
    [$hasMusicQuality, $musicQuality] = normalizeOptionalString($input, 'music_quality', 64, true);
    [$hasSampleRate, $sampleRate] = normalizeOptionalString($input, 'sample_rate', 64, true);
    [$hasBitRate, $bitRate] = normalizeOptionalString($input, 'bit_rate', 64, true);
    [$hasBitsPerRawSample, $bitsPerRawSample] = normalizeOptionalString($input, 'bits_per_raw_sample', 64, true);

    $hasAudioMetadataUpdate = $hasCodecName || $hasMusicQuality || $hasSampleRate || $hasBitRate || $hasBitsPerRawSample;

    if (!$hasTitle && !$hasArtist && !$hasCover && !$hasDiscNumber && !$hasArtistIds && !$hasAudioMetadataUpdate) {
        throw new MusicMetadataException(422, 'no_changes_provided', 'Provide at least one field to update.');
    }

    ensureMusicMetadataTablesTransactional($db);
    $db->begin_transaction();

    try {
        $existing = fetchMusicMetadata($db, (int) $musicId, true);

        $nextTitle = $hasTitle ? $title : $existing['title'];
        $nextArtist = $hasArtist ? $artist : $existing['artist'];
        $nextCover = $hasCover ? (string) ($cover ?? '') : $existing['cover'];
        $nextDiscNumber = $hasDiscNumber ? $discNumber : $existing['disc_number'];

        if ($hasTitle || $hasArtist || $hasCover || $hasDiscNumber) {
            $stmt = $db->prepare('UPDATE musics SET title = ?, artist = ?, cover = ?, disc_number = ? WHERE id_music = ?');
            $stmt->bind_param('sssii', $nextTitle, $nextArtist, $nextCover, $nextDiscNumber, $musicId);
            $stmt->execute();
            $stmt->close();
        }

        if ($hasArtistIds) {
            if (!empty($artistIds)) {
                $placeholders = implode(',', array_fill(0, count($artistIds), '?'));
                $types = str_repeat('i', count($artistIds));
                $stmt = $db->prepare("SELECT id_artist FROM cybeat_artists WHERE id_artist IN ($placeholders) FOR UPDATE");
                $stmt->bind_param($types, ...$artistIds);
                $stmt->execute();
                $foundIds = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id_artist'));
                $stmt->close();

                $missingIds = array_values(array_diff($artistIds, $foundIds));
                if (!empty($missingIds)) {
                    throw new MusicMetadataException(404, 'artist_not_found', 'Some artist IDs were not found: ' . implode(', ', $missingIds) . '.');
                }
            }

            $delStmt = $db->prepare('DELETE FROM cybeat_music_artists WHERE id_music = ?');
            $delStmt->bind_param('i', $musicId);
            $delStmt->execute();
            $delStmt->close();

            if (!empty($artistIds)) {
                $insStmt = $db->prepare('INSERT INTO cybeat_music_artists (id_music, id_artist) VALUES (?, ?)');
                foreach ($artistIds as $artistId) {
                    $insStmt->bind_param('ii', $musicId, $artistId);
                    $insStmt->execute();
                }
                $insStmt->close();
            }
        }

        if ($hasAudioMetadataUpdate) {
            $nextCodecName = $hasCodecName ? $codecName : $existing['codec_name'];
            $nextMusicQuality = $hasMusicQuality ? $musicQuality : $existing['music_quality'];
            $nextSampleRate = $hasSampleRate ? $sampleRate : $existing['sample_rate'];
            $nextBitRate = $hasBitRate ? $bitRate : $existing['bit_rate'];
            $nextBitsPerRawSample = $hasBitsPerRawSample ? $bitsPerRawSample : $existing['bits_per_raw_sample'];

            $stmt = $db->prepare(
                "INSERT INTO metadata_musics (metadata_id_music, codec_name, music_quality, sample_rate, bit_rate, bits_per_raw_sample)
                VALUES (?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    codec_name = VALUES(codec_name),
                    music_quality = VALUES(music_quality),
                    sample_rate = VALUES(sample_rate),
                    bit_rate = VALUES(bit_rate),
                    bits_per_raw_sample = VALUES(bits_per_raw_sample)"
            );
            $stmt->bind_param('isssss', $musicId, $nextCodecName, $nextMusicQuality, $nextSampleRate, $nextBitRate, $nextBitsPerRawSample);
            $stmt->execute();
            $stmt->close();
        }

        $updated = fetchMusicMetadata($db, (int) $musicId, false);
        $db->commit();

        return $updated;
    } catch (Throwable $error) {
        $db->rollback();
        throw $error;
    }
}

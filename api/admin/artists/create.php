<?php

require_once __DIR__ . '/../users/bootstrap.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

class ArtistCreateException extends RuntimeException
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

function normalizeCreateMusicIds($rawIds)
{
    if ($rawIds === null) {
        return [];
    }
    if (!is_array($rawIds)) {
        throw new ArtistCreateException(422, 'invalid_music_ids', 'music_ids must be an array of positive integers.');
    }

    $ids = [];
    foreach ($rawIds as $rawId) {
        if (is_bool($rawId)) {
            throw new ArtistCreateException(422, 'invalid_music_ids', 'Each music ID must be a positive integer.');
        }
        $id = filter_var($rawId, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) {
            throw new ArtistCreateException(422, 'invalid_music_ids', 'Each music ID must be a positive integer.');
        }
        $ids[] = (int) $id;
    }

    return array_values(array_unique($ids));
}

function ensureArtistCreateTablesTransactional($db)
{
    $result = $db->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('cybeat_artists', 'cybeat_music_artists', 'musics')");
    $engines = [];
    while ($row = $result->fetch_assoc()) {
        $engines[$row['TABLE_NAME']] = strtoupper((string) $row['ENGINE']);
    }
    $result->free();

    foreach (['cybeat_artists', 'cybeat_music_artists', 'musics'] as $table) {
        if (($engines[$table] ?? null) !== 'INNODB') {
            throw new ArtistCreateException(409, 'artist_create_requires_innodb', 'Artist, song link, and music tables must use InnoDB for a safe insert.');
        }
    }
}

function validateExistingMusicIds($db, array $musicIds)
{
    if (!$musicIds) {
        return;
    }

    $placeholders = implode(',', array_fill(0, count($musicIds), '?'));
    $types = str_repeat('i', count($musicIds));
    $stmt = $db->prepare("SELECT id_music FROM musics WHERE id_music IN ($placeholders) FOR UPDATE");
    $stmt->bind_param($types, ...$musicIds);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $existing = array_map('intval', array_column($rows, 'id_music'));
    $missing = array_values(array_diff($musicIds, $existing));
    if ($missing) {
        throw new ArtistCreateException(
            404,
            'music_not_found',
            'Some music IDs were not found: ' . implode(', ', $missing) . '.'
        );
    }
}

try {
    requireAdminUser($db, $secretKey);

    $method = $_SERVER['REQUEST_METHOD'] ?? 'POST';
    if ($method !== 'POST') {
        header('Allow: POST');
        throw new ArtistCreateException(405, 'method_not_allowed', 'Use POST.');
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        throw new ArtistCreateException(400, 'invalid_json', 'Send a valid JSON body.');
    }

    $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
    if ($name === '' || mb_strlen($name) > 255 || strpos($name, ',') !== false) {
        throw new ArtistCreateException(422, 'invalid_name', 'Enter a name up to 255 characters without commas.');
    }

    $musicIds = normalizeCreateMusicIds($input['music_ids'] ?? []);
    $useExisting = filter_var($input['use_existing'] ?? false, FILTER_VALIDATE_BOOLEAN);

    ensureArtistCreateTablesTransactional($db);
    $db->begin_transaction();

    try {
        validateExistingMusicIds($db, $musicIds);

        $stmt = $db->prepare('SELECT id_artist, name FROM cybeat_artists WHERE LOWER(TRIM(name)) = LOWER(?) ORDER BY id_artist ASC FOR UPDATE');
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $matches = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        if (count($matches) > 1) {
            throw new ArtistCreateException(409, 'ambiguous_artist', 'Multiple artists match this name. Merge the duplicates first.');
        }

        $created = false;
        if ($matches) {
            if (!$useExisting) {
                throw new ArtistCreateException(409, 'artist_exists', 'An artist with this name already exists. Set use_existing to true to link songs to it.');
            }
            $artist = [
                'id_artist' => (int) $matches[0]['id_artist'],
                'name' => $matches[0]['name'],
            ];
        } else {
            $stmt = $db->prepare('INSERT INTO cybeat_artists (name) VALUES (?)');
            $stmt->bind_param('s', $name);
            $stmt->execute();
            $artistId = (int) $stmt->insert_id;
            $stmt->close();

            $artist = [
                'id_artist' => $artistId,
                'name' => $name,
            ];
            $created = true;
        }

        $linkedCount = 0;
        if ($musicIds) {
            $stmt = $db->prepare('INSERT IGNORE INTO cybeat_music_artists (id_music, id_artist) VALUES (?, ?)');
            foreach ($musicIds as $musicId) {
                $stmt->bind_param('ii', $musicId, $artist['id_artist']);
                $stmt->execute();
                if ($stmt->affected_rows > 0) {
                    $linkedCount++;
                }
            }
            $stmt->close();
        }

        $stmt = $db->prepare('SELECT COUNT(*) AS total_song_count FROM cybeat_music_artists WHERE id_artist = ?');
        $stmt->bind_param('i', $artist['id_artist']);
        $stmt->execute();
        $totalSongCount = (int) $stmt->get_result()->fetch_assoc()['total_song_count'];
        $stmt->close();

        $db->commit();

        $requestedCount = count($musicIds);
        $alreadyLinkedCount = $requestedCount - $linkedCount;

        http_response_code($created ? 201 : 200);
        echo json_encode([
            'status' => 'success',
            'message' => $created
                ? 'Artist created and songs linked successfully.'
                : 'Songs linked to existing artist successfully.',
            'data' => [
                'artist' => $artist,
                'created' => $created,
                'requested_music_count' => $requestedCount,
                'linked_count' => $linkedCount,
                'already_linked_count' => $alreadyLinkedCount,
                'total_song_count' => $totalSongCount,
                'music_ids' => $musicIds,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $error) {
        $db->rollback();
        throw $error;
    }
} catch (ArtistCreateException $error) {
    sendAdminJsonError($error->httpStatus, $error->errorCode, $error->getMessage());
} catch (Throwable $error) {
    error_log('Admin artist create error: ' . $error->getMessage());
    sendAdminJsonError(500, 'server_error', 'A server error occurred. The artist insert was canceled.');
} finally {
    if (isset($db)) {
        $db->close();
    }
}

exit;

<?php
require_once __DIR__ . '/../song/bootstrap.php';

/** @var mysqli $db */
/** @var string $secretKey */

header('Content-Type: application/json; charset=utf-8');

try {
    [$userId, $role] = authenticateSongUser($secretKey);
    if ($userId <= 0) {
        sendSongJsonError(401, 'unauthorized', 'Sign in to manage playlist songs.');
    }

    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!in_array($method, ['POST', 'DELETE'], true)) {
        header('Allow: POST, DELETE');
        sendSongJsonError(405, 'method_not_allowed', 'Use POST to add and DELETE to remove a song.');
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        sendSongJsonError(400, 'invalid_json', 'A JSON request body is required.');
    }

    $playlistId = filter_var($input['playlist_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$playlistId || $playlistId <= 0) {
        sendSongJsonError(422, 'invalid_ids', 'A valid playlist_id is required.');
    }

    $requestedIds = $input['song_ids'] ?? (isset($input['song_id']) ? [$input['song_id']] : []);
    if (!is_array($requestedIds) || count($requestedIds) === 0 || count($requestedIds) > 500) {
        sendSongJsonError(422, 'invalid_ids', 'Provide between 1 and 500 song ids.');
    }

    $songIds = [];
    foreach ($requestedIds as $requestedId) {
        $validId = filter_var($requestedId, FILTER_VALIDATE_INT);
        if (!$validId || $validId <= 0) {
            sendSongJsonError(422, 'invalid_ids', 'All song ids must be valid positive integers.');
        }
        $songIds[] = (int) $validId;
    }
    $songIds = array_values(array_unique($songIds));
    $isBulkRequest = isset($input['song_ids']) && is_array($input['song_ids']) && count($songIds) > 1;

    $db->begin_transaction();
    try {
        $playlist = $db->prepare('SELECT playlist_id FROM playlists WHERE playlist_id = ? AND user_id = ? FOR UPDATE');
        $playlist->bind_param('ii', $playlistId, $userId);
        $playlist->execute();
        $owned = (bool) $playlist->get_result()->fetch_row();
        $playlist->close();
        if (!$owned) {
            $db->rollback();
            sendSongJsonError(404, 'playlist_not_found', 'Playlist not found.');
        }

        if ($method === 'POST') {
            $access = $db->prepare("SELECT 1
                FROM musics m
                JOIN album_musics am ON am.id_music = m.id_music
                JOIN albums a ON a.uid = am.id_playlist
                WHERE m.id_music = ? AND (a.is_private = 0 OR ? IN ('premium', 'admin'))
                LIMIT 1");
            $existing = $db->prepare('SELECT id_playlist_music FROM playlist_musics WHERE id_playlist = ? AND id_music = ? LIMIT 1');
            $add = $db->prepare('INSERT INTO playlist_musics (id_music, id_playlist, created_at) VALUES (?, ?, NOW())');

            $accessibleCount = 0;
            $addedCount = 0;
            $skippedDuplicateCount = 0;

            foreach ($songIds as $songId) {
                $access->bind_param('is', $songId, $role);
                $access->execute();
                $canAdd = (bool) $access->get_result()->fetch_row();
                if (!$canAdd) {
                    continue;
                }
                $accessibleCount++;

                $existing->bind_param('ii', $playlistId, $songId);
                $existing->execute();
                $alreadyAdded = (bool) $existing->get_result()->fetch_row();
                if ($alreadyAdded) {
                    $skippedDuplicateCount++;
                    continue;
                }

                $add->bind_param('ii', $songId, $playlistId);
                if (!$add->execute()) {
                    if ((int) $add->errno === 1062) {
                        $skippedDuplicateCount++;
                        continue;
                    }
                    $access->close();
                    $existing->close();
                    $add->close();
                    $db->rollback();
                    throw new RuntimeException('Could not add song to playlist.');
                }
                $addedCount++;
            }

            $access->close();
            $existing->close();
            $add->close();

            if ($accessibleCount === 0) {
                $db->rollback();
                sendSongJsonError(
                    404,
                    'song_not_found',
                    $isBulkRequest
                        ? 'None of the selected songs are available to this account.'
                        : 'Song not found or not available to this account.'
                );
            }

            if ($addedCount === 0 && $skippedDuplicateCount > 0) {
                $db->rollback();
                sendSongJsonError(
                    409,
                    'duplicate_song',
                    $isBulkRequest
                        ? 'All selected songs are already in this playlist.'
                        : 'Song is already in this playlist.'
                );
            }

            $db->commit();

            if ($addedCount === 1 && $skippedDuplicateCount === 0) {
                $message = 'Song added to playlist.';
            } elseif ($skippedDuplicateCount > 0) {
                $addedLabel = $addedCount === 1 ? '1 song' : "$addedCount songs";
                $message = "$addedLabel added to playlist ($skippedDuplicateCount already in playlist).";
            } else {
                $message = "$addedCount songs added to playlist.";
            }

            echo json_encode([
                'status' => 'success',
                'message' => $message,
                'added_count' => $addedCount,
                'skipped_count' => $skippedDuplicateCount,
            ]);
            exit;
        }

        $remove = $db->prepare('DELETE FROM playlist_musics WHERE id_playlist = ? AND id_music = ?');
        $removed = 0;
        foreach ($songIds as $songId) {
            $remove->bind_param('ii', $playlistId, $songId);
            $remove->execute();
            $removed += $remove->affected_rows;
        }
        $remove->close();
        $db->commit();

        if ($removed === 0) {
            sendSongJsonError(404, 'songs_not_in_playlist', 'None of the selected songs are in this playlist.');
        }
        echo json_encode([
            'status' => 'success',
            'message' => $removed === 1 ? 'Song removed from playlist.' : "$removed songs removed from playlist.",
            'removed_count' => $removed,
        ]);
    } catch (Throwable $error) {
        $db->rollback();
        throw $error;
    }
} catch (Throwable $error) {
    error_log('Playlist track mutation error: ' . $error->getMessage());
    sendSongJsonError(500, 'server_error', 'Could not update playlist songs.');
} finally {
    if (isset($db)) {
        $db->close();
    }
}

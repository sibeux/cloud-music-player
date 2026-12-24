<?php

require_once __DIR__ . '/../../admin/users/bootstrap.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

const ALLOWED_LYRICS_STATUSES = ['word_synced', 'synced', 'plain', 'instrumental', 'not_found'];
const MAX_OFFSET_MS = 60000;
const MAX_LYRICS_BYTES = 512000; // 500 KB

function sendLyricsJson($payload, $statusCode = 200)
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function sendLyricsError($statusCode, $errorCode, $message)
{
    sendLyricsJson([
        'status' => 'error',
        'error' => $errorCode,
        'message' => $message,
    ], $statusCode);
}

function detectLyricsStatus($syncedLyrics, $plainLyrics)
{
    if ($syncedLyrics !== null && $syncedLyrics !== '') {
        if (preg_match('/<\d{1,2}:\d{2}(?:\.\d{1,3})?>/', $syncedLyrics)) {
            return 'word_synced';
        }
        if (preg_match('/\[\d{1,2}:\d{2}(?:\.\d{1,3})?\]/', $syncedLyrics)) {
            return 'synced';
        }
    }

    if ($plainLyrics !== null && $plainLyrics !== '') {
        return 'plain';
    }

    return 'not_found';
}

function ensureMusicExists($db, $musicId)
{
    $stmt = $db->prepare('SELECT id_music FROM musics WHERE id_music = ? LIMIT 1');
    $stmt->bind_param('i', $musicId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        sendLyricsError(404, 'music_not_found', 'Track not found.');
    }
}

function formatLyricsRecord($musicId, $row)
{
    if (!$row) {
        return [
            'music_id' => (int) $musicId,
            'status' => 'not_found',
            'synced_lyrics' => null,
            'plain_lyrics' => null,
            'offset_ms' => 0,
            'source' => null,
            'is_locked' => false,
            'updated_at' => null,
        ];
    }

    return [
        'music_id' => (int) $row['music_id'],
        'status' => (string) $row['status'],
        'synced_lyrics' => $row['synced_lyrics'],
        'plain_lyrics' => $row['plain_lyrics'],
        'offset_ms' => (int) $row['offset_ms'],
        'source' => $row['source'],
        'is_locked' => (bool) ((int) $row['is_locked']),
        'updated_at' => $row['updated_at'],
    ];
}

function fetchLyricsRecord($db, $musicId)
{
    $stmt = $db->prepare(
        'SELECT music_id, status, synced_lyrics, plain_lyrics, offset_ms, source, is_locked, updated_at
         FROM cybeat_music_lyrics
         WHERE music_id = ?
         LIMIT 1'
    );
    $stmt->bind_param('i', $musicId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return formatLyricsRecord($musicId, $row);
}

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $rawMusicId = $_GET['music_id'] ?? null;
        $musicId = filter_var($rawMusicId, FILTER_VALIDATE_INT);
        if (!$musicId || $musicId < 1) {
            sendLyricsError(400, 'invalid_music_id', "Parameter 'music_id' must be a positive integer.");
        }

        ensureMusicExists($db, $musicId);
        $data = fetchLyricsRecord($db, $musicId);

        sendLyricsJson([
            'status' => 'success',
            'data' => $data,
        ]);
    } elseif ($method === 'PUT') {
        requireAdminUser($db, $secretKey);

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            sendLyricsError(400, 'invalid_json', 'Send a valid JSON body.');
        }

        $musicId = filter_var($input['music_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$musicId || $musicId < 1) {
            sendLyricsError(422, 'invalid_music_id', "Field 'music_id' must be a positive integer.");
        }

        ensureMusicExists($db, $musicId);

        $syncedLyrics = array_key_exists('synced_lyrics', $input) && is_string($input['synced_lyrics'])
            ? trim($input['synced_lyrics'])
            : null;
        if ($syncedLyrics === '') {
            $syncedLyrics = null;
        }

        $plainLyrics = array_key_exists('plain_lyrics', $input) && is_string($input['plain_lyrics'])
            ? trim($input['plain_lyrics'])
            : null;
        if ($plainLyrics === '') {
            $plainLyrics = null;
        }

        if ($syncedLyrics !== null && strlen($syncedLyrics) > MAX_LYRICS_BYTES) {
            sendLyricsError(422, 'lyrics_too_large', 'Synced lyrics exceeds maximum allowed size.');
        }
        if ($plainLyrics !== null && strlen($plainLyrics) > MAX_LYRICS_BYTES) {
            sendLyricsError(422, 'lyrics_too_large', 'Plain lyrics exceeds maximum allowed size.');
        }

        $status = isset($input['status']) && is_string($input['status'])
            ? strtolower(trim($input['status']))
            : detectLyricsStatus($syncedLyrics, $plainLyrics);

        if (!in_array($status, ALLOWED_LYRICS_STATUSES, true)) {
            sendLyricsError(422, 'invalid_status', 'Invalid lyrics status.');
        }

        if ($status === 'instrumental' || $status === 'not_found') {
            $syncedLyrics = null;
            $plainLyrics = null;
        }

        $offsetMs = 0;
        if (array_key_exists('offset_ms', $input) && $input['offset_ms'] !== null) {
            $parsedOffset = filter_var($input['offset_ms'], FILTER_VALIDATE_INT);
            if ($parsedOffset === false || $parsedOffset < -MAX_OFFSET_MS || $parsedOffset > MAX_OFFSET_MS) {
                sendLyricsError(422, 'invalid_offset_ms', 'offset_ms must be an integer between -60000 and 60000.');
            }
            $offsetMs = (int) $parsedOffset;
        }

        $source = isset($input['source']) && is_string($input['source'])
            ? substr(trim($input['source']), 0, 50)
            : 'manual';
        if ($source === '') {
            $source = 'manual';
        }

        $isLocked = array_key_exists('is_locked', $input)
            ? ((bool) $input['is_locked'] ? 1 : 0)
            : 1;

        $stmt = $db->prepare(
            'INSERT INTO cybeat_music_lyrics (music_id, status, synced_lyrics, plain_lyrics, offset_ms, source, is_locked)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               status = VALUES(status),
               synced_lyrics = VALUES(synced_lyrics),
               plain_lyrics = VALUES(plain_lyrics),
               offset_ms = VALUES(offset_ms),
               source = VALUES(source),
               is_locked = VALUES(is_locked)'
        );
        $stmt->bind_param('isssisi', $musicId, $status, $syncedLyrics, $plainLyrics, $offsetMs, $source, $isLocked);
        $stmt->execute();
        $stmt->close();

        $saved = fetchLyricsRecord($db, $musicId);
        sendLyricsJson([
            'status' => 'success',
            'data' => $saved,
        ]);
    } elseif ($method === 'DELETE') {
        requireAdminUser($db, $secretKey);

        $rawMusicId = $_GET['music_id'] ?? null;
        $musicId = filter_var($rawMusicId, FILTER_VALIDATE_INT);
        if (!$musicId || $musicId < 1) {
            sendLyricsError(400, 'invalid_music_id', "Parameter 'music_id' must be a positive integer.");
        }

        $stmt = $db->prepare('DELETE FROM cybeat_music_lyrics WHERE music_id = ?');
        $stmt->bind_param('i', $musicId);
        $stmt->execute();
        $deleted = $stmt->affected_rows > 0;
        $stmt->close();

        sendLyricsJson([
            'status' => 'success',
            'data' => [
                'music_id' => (int) $musicId,
                'deleted' => $deleted,
            ],
        ]);
    } else {
        header('Allow: GET, PUT, DELETE');
        sendLyricsError(405, 'method_not_allowed', 'Use GET, PUT, or DELETE.');
    }
} catch (Throwable $e) {
    error_log('Lyrics API error: ' . $e->getMessage());
    sendLyricsError(500, 'server_error', 'An internal server error occurred.');
} finally {
    if (isset($db) && $db instanceof mysqli) {
        $db->close();
    }
}

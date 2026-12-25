<?php

require_once __DIR__ . '/../users/bootstrap.php';
require_once __DIR__ . '/commands/update_music_metadata.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

/** @var mysqli $db */
/** @var string $secretKey */

try {
    requireAdminUser($db, $secretKey);

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method !== 'GET' && $method !== 'PATCH') {
        header('Allow: GET, PATCH');
        throw new MusicMetadataException(405, 'method_not_allowed', 'Use GET or PATCH.');
    }

    if ($method === 'GET') {
        $musicId = filter_var($_GET['music_id'] ?? $_GET['id_music'] ?? null, FILTER_VALIDATE_INT);
        if (!$musicId || $musicId < 1) {
            throw new MusicMetadataException(422, 'invalid_music_id', 'Provide a valid music_id.');
        }

        $music = fetchMusicMetadata($db, (int) $musicId, false);
        echo json_encode([
            'status' => 'success',
            'data' => [
                'music' => $music,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } else {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            throw new MusicMetadataException(400, 'invalid_json', 'Send a valid JSON body.');
        }

        $music = updateMusicMetadata($db, $input);
        echo json_encode([
            'status' => 'success',
            'message' => 'Music metadata updated successfully.',
            'data' => [
                'music' => $music,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
} catch (MusicMetadataException $error) {
    sendAdminJsonError($error->httpStatus, $error->errorCode, $error->getMessage());
} catch (Throwable $error) {
    error_log('Admin music metadata edit error: ' . $error->getMessage());
    sendAdminJsonError(500, 'server_error', 'A server error occurred. The music metadata update was canceled.');
} finally {
    if (isset($db)) {
        $db->close();
    }
}

exit;

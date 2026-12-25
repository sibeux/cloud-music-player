<?php

require_once __DIR__ . '/../users/bootstrap.php';
require_once __DIR__ . '/commands/map_artists.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

/** @var mysqli $db */
/** @var string $secretKey */

try {
    requireAdminUser($db, $secretKey);

    $method = $_SERVER['REQUEST_METHOD'] ?? 'POST';
    if ($method !== 'POST') {
        header('Allow: POST');
        throw new ArtistMapException(405, 'method_not_allowed', 'Use POST.');
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        throw new ArtistMapException(400, 'invalid_json', 'Send a valid JSON body.');
    }

    $result = mapArtistsToSongs($db, $input['music_ids'] ?? null, $input['artist_ids'] ?? null);

    echo json_encode([
        'status' => 'success',
        'message' => 'Artists mapped to selected songs successfully.',
        'data' => $result,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (ArtistMapException $error) {
    sendAdminJsonError($error->httpStatus, $error->errorCode, $error->getMessage());
} catch (Throwable $error) {
    error_log('Admin artist map error: ' . $error->getMessage());
    sendAdminJsonError(500, 'server_error', 'A server error occurred. The artist mapping was canceled.');
} finally {
    if (isset($db)) {
        $db->close();
    }
}

exit;

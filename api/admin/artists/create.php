<?php

require_once __DIR__ . '/../users/bootstrap.php';
require_once __DIR__ . '/commands/create_artist.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

/** @var mysqli $db */
/** @var string $secretKey */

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

    $result = createArtist($db, $input['name'] ?? null);

    http_response_code(201);
    echo json_encode([
        'status' => 'success',
        'message' => 'Artist created successfully.',
        'data' => $result,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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

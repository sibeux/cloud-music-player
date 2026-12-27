<?php

require_once __DIR__ . '/../users/bootstrap.php';
require_once __DIR__ . '/queries/preview_album_delete.php';
require_once __DIR__ . '/commands/delete_album.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

/** @var mysqli $db */
/** @var string $secretKey */

try {
    requireAdminUser($db, $secretKey);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $albumId = filter_var($_GET['album_id'] ?? null, FILTER_VALIDATE_INT);
        $preview = previewAlbumDelete($db, (int) $albumId);

        echo json_encode([
            'status' => 'success',
            'data' => $preview,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } elseif ($method === 'DELETE') {
        $body = json_decode(file_get_contents('php://input'), true);
        if (!is_array($body)) {
            throw new AlbumDeleteException(400, 'invalid_json', 'Send a valid JSON body.');
        }

        $albumId = filter_var($body['album_id'] ?? null, FILTER_VALIDATE_INT);
        $result = deleteAlbumPermanently(
            $db,
            (int) $albumId,
            $body['confirm_album_name'] ?? null
        );

        echo json_encode([
            'status' => 'success',
            'message' => 'Album and all related songs and records were permanently deleted.',
            'data' => $result,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } else {
        header('Allow: GET, DELETE');
        throw new AlbumDeleteException(405, 'method_not_allowed', 'Use GET or DELETE.');
    }
} catch (AlbumDeleteException $error) {
    sendAdminJsonError($error->httpStatus, $error->errorCode, $error->getMessage());
} catch (Throwable $error) {
    error_log('Admin album delete error: ' . $error->getMessage());
    sendAdminJsonError(500, 'server_error', 'A server error occurred. The album deletion was canceled.');
} finally {
    if (isset($db)) {
        $db->close();
    }
}

exit;

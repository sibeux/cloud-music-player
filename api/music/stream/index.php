<?php

// session_start();
require_once __DIR__ . '/../../cors.php';
require_once __DIR__ . '/../../../vendor/autoload.php';
require_once __DIR__ . '/../../../utils/utils.php';

/** @var array $allApiData */

try {
    $musicId = isset($_GET['music_id']) ? $_GET['music_id'] : null;
    $fileType = isset($_GET['file_type']) ? $_GET['file_type'] : "audio";

    // Tangani file_type=image SEBELUM membuka koneksi database (init.php/db.php)
    // agar pemuatan banyak cover album secara paralel tidak menghabiskan koneksi MySQL.
    if ($fileType === "image") {
        $rawCoverUrl = trim((string) ($_GET['cover_url'] ?? ''));
        if ($rawCoverUrl === '') {
            http_response_code(400);
            echo json_encode([
                "status" => "error",
                "message" => "Parameter 'cover_url' wajib diisi untuk file_type=image."
            ]);
            exit;
        }
        $coverUrl = urlFormatter($rawCoverUrl);
        // Legacy Google Drive proxy disabled
        if ($coverUrl['type'] == 'gdrive') {
            http_response_code(410);
            echo json_encode([
                "status" => "error",
                "error" => "gone",
                "message" => "Legacy Google Drive image streaming has been disabled."
            ]);
            exit;
        } else if ($coverUrl['type'] == 'cdncloudflare') {
            $cleanPath = str_replace(' ', '%20', $coverUrl['url']);
            header("Location: https://cdn.sibeux.my.id" . $cleanPath, true, 302);
        } else {
            if (empty(trim((string) ($coverUrl['url'] ?? '')))) {
                http_response_code(400);
                echo json_encode([
                    "status" => "error",
                    "message" => "Parameter 'cover_url' tidak valid."
                ]);
                exit;
            }
            header("Location: " . $coverUrl['url'], true, 302);
        }
        die();
    }

    require_once __DIR__ . '/../../init.php';
    require_once __DIR__ . '/../../get_hmac_token.php';

    /** @var mysqli $db */
    /** @var string $secretKey */

    // get_hmac_token.php overwrites global $secretKey with CF_WORKER_SECRET,
    // so keep JWT_AUTH_SECRET and CF_WORKER_SECRET explicitly separate.
    $jwtSecretKey = (string) ($_ENV['JWT_AUTH_SECRET'] ?? '');
    $cfWorkerSecret = (string) ($_ENV['CF_WORKER_SECRET'] ?? $secretKey);

    // Optional JWT for audio stream:
    // - No Authorization header -> guest (role 'free'): allowed for public tracks (is_private = 0).
    // - Authorization header present -> validate strictly so expired JWT returns 401 and triggers client refresh.
    $auth = new BearerAuth($jwtSecretKey);
    $hasAuthHeader = !empty($_SERVER['HTTP_AUTHORIZATION']) || !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
    if (!$hasAuthHeader && function_exists('getallheaders')) {
        foreach (getallheaders() as $headerKey => $headerValue) {
            if (strtolower($headerKey) === 'authorization' && trim((string) $headerValue) !== '') {
                $hasAuthHeader = true;
                break;
            }
        }
    }
    $user = $auth->validate($hasAuthHeader);
    $role = isset($user['data']['role']) ? strtolower(trim((string) $user['data']['role'])) : 'free';

    if ($musicId === null || !ctype_digit((string) $musicId) || (int) $musicId <= 0) {
        http_response_code(400);
        echo json_encode([
            "status" => "error",
            "message" => "Parameter 'music_id' wajib berupa integer positif."
        ]);
        exit;
    }
    $musicId = (int) $musicId;

    $sql = "SELECT m.link_gdrive, MIN(a.is_private) AS is_private
            FROM musics m
            LEFT JOIN album_musics am ON m.id_music = am.id_music
            LEFT JOIN albums a ON am.id_playlist = a.uid
            WHERE m.id_music = ?
            GROUP BY m.id_music, m.link_gdrive
            LIMIT 1;";

    $stmt = $db->prepare($sql);
    $stmt->bind_param("i", $musicId);
    $stmt->execute();
    $result = $stmt->get_result();
    $music = $result->fetch_assoc();
    $stmt->close();

    if (!$music) {
        http_response_code(404);
        echo json_encode([
            "status" => "error",
            "message" => "Lagu tidak ditemukan."
        ]);
        exit;
    }

    if ((int) ($music['is_private'] ?? 1) === 1 && !in_array($role, ['premium', 'admin'], true)) {
        http_response_code(403);
        echo json_encode([
            "status" => "error",
            "message" => "Anda tidak memiliki akses untuk memutar lagu ini."
        ]);
        exit;
    }

    if (empty(trim((string) ($music['link_gdrive'] ?? '')))) {
        http_response_code(404);
        echo json_encode([
            "status" => "error",
            "message" => "Sumber audio lagu tidak ditemukan."
        ]);
        exit;
    }

    $musicUrl = urlFormatter($music['link_gdrive']);
    if ($musicUrl['type'] == 'gdrive') {
        closeDbConnection($db);
        http_response_code(410);
        echo json_encode([
            "status" => "error",
            "error" => "gone",
            "message" => "Legacy Google Drive audio streaming has been disabled."
        ]);
        exit;
    } else if ($musicUrl['type'] == 'cdncloudflare') {
        closeDbConnection($db);
        $path = str_replace("cdncloudflare", '', $musicUrl['url']);
        streamMusicFromCF($cfWorkerSecret, $path, $musicId);
    } else {
        closeDbConnection($db);
        outputJson([
            "success" => true,
            "music_id" => $musicId,
            "stream_url" => $musicUrl['url']
        ]);
    }

} catch (Exception $e) {
    error_log('Music stream error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "message" => "Internal server error"
    ]);
}
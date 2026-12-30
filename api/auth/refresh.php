<?php
require_once __DIR__ . '/../cors.php';
require __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../database/db.php';
require_once __DIR__ . '/auth_jwt.php';

use \Firebase\JWT\JWT;
use \Firebase\JWT\Key;
use Dotenv\Dotenv;

$dotenv = Dotenv::createImmutable(__DIR__ . '/../../');
$dotenv->safeLoad();

$secretKey = $_ENV['JWT_AUTH_SECRET'] ?? null;

if (!$secretKey) {
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "Internal Server Error: Secret key missing"]);
    exit;
}

// --- AMBIL TOKEN DARI HEADER BEARER ---
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
if (!$authHeader && function_exists('getallheaders')) {
    $headers = getallheaders();
    foreach ($headers as $key => $value) {
        if (strtolower($key) === 'authorization') {
            $authHeader = $value;
            break;
        }
    }
}

$oldRefreshToken = null;
if ($authHeader && preg_match('/Bearer\s+(\S+)/i', $authHeader, $matches)) {
    $oldRefreshToken = $matches[1];
}

if (!$oldRefreshToken) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "Refresh token required"]);
    exit;
}

try {
    $decoded = JWT::decode($oldRefreshToken, new Key($secretKey, 'HS256'));
    $jti = $decoded->jti ?? null;
    $userId = $decoded->sub ?? null;

    if (!isset($decoded->exp) || !is_numeric($decoded->exp)) {
        throw new UnexpectedValueException("Refresh token tidak memiliki exp.");
    }

    if (($decoded->type ?? null) !== 'refresh') {
        throw new UnexpectedValueException("Tipe token tidak valid untuk refresh.");
    }

    if (!$jti || !$userId) {
        throw new UnexpectedValueException("Payload refresh token tidak lengkap.");
    }
} catch (Throwable $e) {
    error_log("Refresh JWT Decode Error: " . $e->getMessage());
    http_response_code(401);
    echo json_encode([
        'status' => 'error',
        'message' => 'Sesi berakhir, silakan login kembali.'
    ]);
    $db->close();
    exit;
}

$inTransaction = false;

try {
    $db->begin_transaction();
    $inTransaction = true;

    $hashedOldToken = hash('sha256', $oldRefreshToken);
    $stmt = $db->prepare("SELECT user_id FROM refresh_tokens WHERE jti = ? AND token_hash = ? AND is_revoked = 0 AND expires_at > NOW() LIMIT 1 FOR UPDATE");
    if (!$stmt) {
        throw new RuntimeException("DB prepare failed: " . $db->error);
    }
    $stmt->bind_param("ss", $jti, $hashedOldToken);
    $stmt->execute();
    $res = $stmt->get_result();
    $tokenRow = $res->fetch_assoc();
    $stmt->close();

    if (!$tokenRow) {
        $db->rollback();
        $inTransaction = false;
        error_log("Refresh Error: Token tidak ditemukan atau sudah digunakan (user_id={$userId})");
        http_response_code(401);
        echo json_encode([
            'status' => 'error',
            'message' => 'Sesi berakhir, silakan login kembali.'
        ]);
        $db->close();
        exit;
    }

    $userStmt = $db->prepare("SELECT user_id, name, email, role FROM users WHERE user_id = ? LIMIT 1");
    if (!$userStmt) {
        throw new RuntimeException("DB prepare user failed: " . $db->error);
    }
    $userStmt->bind_param("i", $userId);
    $userStmt->execute();
    $user = $userStmt->get_result()->fetch_assoc();
    $userStmt->close();

    if (!$user) {
        $db->rollback();
        $inTransaction = false;
        http_response_code(401);
        echo json_encode([
            'status' => 'error',
            'message' => 'User tidak ditemukan.'
        ]);
        $db->close();
        exit;
    }

    // ROTATION: Hapus token lama dalam transaksi yang sama
    $delStmt = $db->prepare("DELETE FROM refresh_tokens WHERE jti = ?");
    if (!$delStmt) {
        throw new RuntimeException("DB prepare delete failed: " . $db->error);
    }
    $delStmt->bind_param("s", $jti);
    if (!$delStmt->execute()) {
        $delStmt->close();
        throw new RuntimeException("Gagal menghapus refresh token lama.");
    }
    $delStmt->close();

    // Generate & Save New Tokens
    $token = helperRefreshMethod($user, $secretKey, $db);
    if (($token['status'] ?? 'error') !== 'success' || empty($token['access_token']) || empty($token['refresh_token'])) {
        throw new RuntimeException($token['message'] ?? 'Gagal menyimpan token baru ke database.');
    }

    $db->commit();
    $inTransaction = false;

    echo json_encode([
        'status' => 'success',
        'message' => 'Token berhasil diperbarui',
        'access_token' => $token['access_token'],
        'refresh_token' => $token['refresh_token']
    ]);

} catch (Exception $e) {
    if ($inTransaction) {
        $db->rollback();
    }

    error_log("Refresh Server Error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Terjadi gangguan server saat memperbarui sesi.'
    ]);
}

$db->close();
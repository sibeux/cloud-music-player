<?php

use \Firebase\JWT\JWT;
use \Firebase\JWT\Key;

function helperRefreshMethod($user, $secretKey, $db)
{
    // Generate token secara otomatis
    $token = generateToken($user, $secretKey, $db);
    
    // Hash refresh token
    $hashed_token = hash('sha256', $token['refresh_token']);

    // Ambil JTI dan EXP dari payload untuk sinkronisasi DB
    $refreshPayload = JWT::decode($token['refresh_token'], new Key($secretKey, 'HS256'));
    $jti = $refreshPayload->jti;
    $exp = $refreshPayload->exp;

    // Simpan Hash ke Database (Jangan simpan plain text!)
    $success = saveToDatabase($db, $user['user_id'], $hashed_token, $jti, $exp);

    if (!$success) {
        return [
            'status' => 'error',
            'message' => 'Gagal menyimpan token ke database.'
        ];
    }

    return [
        'status' => 'success',
        'access_token' => $token['access_token'],
        'refresh_token' => $token['refresh_token']
    ];
}

function generateToken($user, $secretKey, $db)
{
    $issuedAt = time();
    $expirationTime = $issuedAt + (60 * 15); // 15 minutes
    $issuer = isset($_ENV['APP_URL']) ? rtrim($_ENV['APP_URL'], '/') : "https://sibeux.my.id";

    // Generate Access Token
    $accessPayload = [
        'type' => 'access',
        'iat' => $issuedAt,
        'exp' => $expirationTime,
        'iss' => $issuer,
        'sub' => $user['user_id'], // 'sub' adalah standar klaim untuk User ID
        'data' => [
            'role' => $user['role'],
            'email' => $user['email'],
            'name' => $user['name'],
        ],
    ];
    
    $accessToken = JWT::encode($accessPayload, $secretKey, 'HS256');

    // Generate Refresh Token
    // Gunakan random string unik (JTI) agar tidak bisa ditebak
    $jti = bin2hex(random_bytes(32));
    $refreshPayload = [
        'type' => 'refresh',
        'iat' => $issuedAt,
        'exp' => $issuedAt + (60 * 60 * 24), // (1 Hari)
        'iss' => $issuer,
        'jti' => $jti, // ID unik token ini
        'sub' => $user['user_id'],
    ];
    $refreshToken = JWT::encode($refreshPayload, $secretKey, 'HS256');

    return [
        'access_token' => $accessToken,
        'refresh_token' => $refreshToken
    ];
}

function saveToDatabase($db, $userId, $tokenHash, $jti, $exp) {
    try {
        // Bersihkan token lama milik user ini yang sudah expired
        // Agar DB tidak penuh sampah tanpa mengganggu session aktif di device lain
        $cleanupSql = "DELETE FROM refresh_tokens WHERE user_id = ? AND expires_at < NOW()";
        $cleanStmt = $db->prepare($cleanupSql);
        if (!$cleanStmt) {
            throw new Exception("Prepare cleanup failed: " . $db->error);
        }
        $cleanStmt->bind_param("i", $userId);
        $cleanStmt->execute();
        $cleanStmt->close();

        // Gunakan FROM_UNIXTIME(?) agar timezone expires_at selalu sinkron dengan NOW() di MySQL
        $sql = "INSERT INTO refresh_tokens
                (user_id, token_hash, jti, expires_at, is_revoked)
                VALUES
                (?, ?, ?, FROM_UNIXTIME(?), 0)";
        
        $stmt = $db->prepare($sql);

        if (!$stmt) {
            throw new Exception("Prepare failed: " . $db->error);
        }

        /**
         * bind_param menjelaskan tipe data:
         * i = integer (untuk userId dan exp)
         * s = string (untuk tokenHash dan jti)
         */
        $stmt->bind_param("issi", $userId, $tokenHash, $jti, $exp);

        $result = $stmt->execute();
        $stmt->close();

        return $result;

    } catch (Exception $e) {
        error_log("DB Error: " . $e->getMessage());
        return false;
    }
}
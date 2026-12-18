<?php

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Dotenv\Dotenv;

$dotenv = Dotenv::createImmutable(__DIR__ . '/../../');
$dotenv->load();

$secretKey = $_ENV['JWT_AUTH_SECRET'] ?? null;

if (!$secretKey) {
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "Internal Server Error: Secret key missing"]);
    exit;
}

class BearerAuth
{
    private $secretKey;

    public function __construct($key)
    {
        $this->secretKey = $key;
    }

    public function validate($strict = true)
    {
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

        // Cek Header
        if (!$authHeader) {
            if ($strict) {
                $this->responseError("Unauthorized: Token missing");
            }
            return null; // Guest user
        }

        $token = preg_replace('/^Bearer\s+/i', '', trim($authHeader));

        // Cek Token
        try {
            $decoded = JWT::decode($token, new Key($this->secretKey, 'HS256'));
            return json_decode(json_encode($decoded), true);
        } catch (Exception $e) {
            if ($strict) {
                $this->responseError("Unauthorized: " . $e->getMessage());
            }
            return null; // Token expired/salah tapi tetap lanjut (untuk free user)
        }
    }

    private function responseError($msg)
    {
        http_response_code(401);
        echo json_encode([
            "status" => "error",
            "message" => $msg
        ]);
        exit();
    }
}
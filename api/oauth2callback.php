<?php
http_response_code(410);
header('Content-Type: application/json');
echo json_encode(['status' => 'error', 'error' => 'gone', 'message' => 'Legacy Google OAuth callback has been disabled.']);
exit;
// ** Script ini untuk mendapatkan access token dan refresh token dari Google OAuth2

// config.php harus ada Client ID & Client Secret + redirect_uri
include __DIR__ . '/google-oauth-config.php';
require_once __DIR__ . '/../utils/utils.php';

// Ambil code dari query parameter
$code = $_GET['code'] ?? null;
// GANTI EMAIL INI SETIAP MAU BUAT OAUTH KEY BARU
$email = "wahabinasrul@gmail.com";

if (!$code) {
    die("No authorization code received.");
}

// Tukar code menjadi access token & refresh token
$tokenUrl = "https://oauth2.googleapis.com/token";
// ambil credentials sesuai akun email
$config = getGoogleDriveCredentials($email, $allApiData);

$data = http_build_query([
    'code' => $code,
    'client_id' => $config['client_id'],
    'client_secret' => $config['client_secret'],
    'redirect_uri' => getApiUrl('oauth2callback.php'), // harus sama dengan yang didaftarkan
    'grant_type' => 'authorization_code',
]);

$ch = curl_init($tokenUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $data);

$response = curl_exec($ch);
if (curl_errno($ch)) {
    die("Curl error: " . curl_error($ch));
}

// Parse hasil JSON
$tokenData = json_decode($response, true);

if (isset($tokenData['refresh_token'])) {
    echo "Access Token: " . $tokenData['access_token'] . "<br>";
    echo "Refresh Token: " . $tokenData['refresh_token'] . "<br>";

    // Opsional: simpan ke file
    file_put_contents(__DIR__ . '/../storage/token.json', json_encode($tokenData, JSON_PRETTY_PRINT));
} else {
    echo "Failed to get tokens. Response: <pre>" . print_r($tokenData, true) . "</pre>";
}
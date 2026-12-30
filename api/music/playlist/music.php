<?php
require_once __DIR__ . '/../../cors.php';

http_response_code(410);
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'status' => 'error',
    'error' => 'gone',
    'message' => 'Legacy music_playlist endpoint has been disabled. Use /api/music/playlist/tracks.php instead.'
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
exit;

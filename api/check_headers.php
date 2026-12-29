<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}
$url = "https://cybeat.sibeux.my.id/api/music/song/?type=album&uid=2189";
$headers = get_headers($url, 1);
print_r($headers);

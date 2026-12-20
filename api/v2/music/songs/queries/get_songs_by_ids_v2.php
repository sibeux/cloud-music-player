<?php

require_once __DIR__ . '/../helpers.php';

/**
 * Query handler v2 untuk mengambil metadata lengkap lagu berdasarkan daftar id_music.
 * Urutan hasil dipertahankan sesuai array $ids yang diminta.
 *
 * @param int[] $ids
 * @return SongDTO[]
 */
function getSongsByIdsV2(mysqli $db, array $ids, string $role): array
{
    if (empty($ids)) {
        return [];
    }

    $privacyCondition = buildV2PrivacyCondition($role);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('i', count($ids));

    $query = "SELECT
        m.id_music, m.title, m.artist, m.cover, m.disc_number,
        a.name AS album,
        mm.metadata_id_music, mm.codec_name, mm.music_quality, mm.sample_rate, mm.bit_rate, mm.bits_per_raw_sample,
        dc.bg_color, dc.text_color,
        cache_musics.cache_music_id
        FROM musics m
        JOIN album_musics am ON am.id_music = m.id_music
        JOIN albums a ON am.id_playlist = a.uid
        LEFT JOIN metadata_musics mm ON m.id_music = mm.metadata_id_music
        LEFT JOIN cache_musics ON m.id_music = cache_musics.cache_music_id
        LEFT JOIN dominant_colors dc ON m.cover = dc.image_url
        WHERE m.id_music IN ($placeholders) AND $privacyCondition";

    $stmt = $db->prepare($query);
    $stmt->bind_param($types, ...$ids);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // Pertahankan urutan sesuai array ids yang diminta (satu entri per id_music)
    $rowsById = [];
    foreach ($rows as $row) {
        $musicId = (int) $row['id_music'];
        if (!isset($rowsById[$musicId])) {
            $rowsById[$musicId] = $row;
        }
    }

    $orderedRows = [];
    foreach ($ids as $id) {
        if (isset($rowsById[$id])) {
            $orderedRows[] = $rowsById[$id];
        }
    }

    return hydrateSongsWithArtists($db, $orderedRows);
}

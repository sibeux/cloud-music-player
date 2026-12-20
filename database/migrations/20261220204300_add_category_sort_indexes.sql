-- Migration: 20261220204300_add_category_sort_indexes
-- Purpose  : Menambahkan index untuk mempercepat filter dan sort kategori pada API v2.
-- Note     : Cek index yang sudah ada dengan `SHOW INDEX FROM <tabel>;` sebelum menjalankan
--            agar tidak terjadi error duplicate key name.

CREATE INDEX idx_category_albums_cat_album
    ON category_albums (category_id, album_id);

CREATE INDEX idx_album_musics_music_playlist
    ON album_musics (id_music, id_playlist);

CREATE INDEX idx_musics_title_id
    ON musics (title(191), id_music);

CREATE INDEX idx_musics_artist_title_id
    ON musics (artist(191), title(100), id_music);

CREATE INDEX idx_albums_private_uid
    ON albums (is_private, uid);

INSERT IGNORE INTO cybeat_migrations (migration, batch)
VALUES ('20261220204300_add_category_sort_indexes', 1);

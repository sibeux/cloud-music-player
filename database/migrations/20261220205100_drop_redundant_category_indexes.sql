-- Migration: 20261220205100_drop_redundant_category_indexes
-- Purpose  : Remove duplicate/redundant indexes identified by SHOW INDEX.
--            - category_albums.idx_category_albums_cat_album duplicates idx_unique_categoryalbum_id (category_id, album_id)
--            - album_musics.idx_album_musics_music_playlist duplicates `Unique Index` (id_music, id_playlist)
--            - albums.idx_albums_private_uid is redundant with idx_albums_private (InnoDB appends PK `uid` automatically)

DROP INDEX idx_category_albums_cat_album ON category_albums;
DROP INDEX idx_album_musics_music_playlist ON album_musics;
DROP INDEX idx_albums_private_uid ON albums;

INSERT IGNORE INTO cybeat_migrations (migration, batch)
VALUES ('20261220205100_drop_redundant_category_indexes', 1);

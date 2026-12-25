-- Migration: 20261225170838_add_albums_alphabetical_keyset_indexes
-- Purpose  : Add composite indexes on albums for keyset alphabetical sorting.
--            Existing indexes already cover:
--              - albums.uid (PRIMARY) & (is_private, uid) via InnoDB secondary key idx_albums_private
--              - album_musics (id_playlist, date_created) via idx_album_musics_playlist
--              - category_albums (category_id, album_id) & (album_id)
--
-- Note: If albums.name exceeds the InnoDB index key length limit for your charset/row format,
-- use an appropriate prefix length (e.g. name(191)).

ALTER TABLE albums
    ADD INDEX idx_albums_private_name_uid (is_private, name, uid),
    ADD INDEX idx_albums_name_uid (name, uid);

INSERT IGNORE INTO cybeat_migrations (migration, batch)
VALUES ('20261225170838_add_albums_alphabetical_keyset_indexes', 1);

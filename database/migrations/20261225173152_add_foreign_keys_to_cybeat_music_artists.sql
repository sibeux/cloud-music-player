-- Migration: 20261225173152_add_foreign_keys_to_cybeat_music_artists
-- Purpose  : Add foreign key constraints on cybeat_music_artists referencing
--            musics (id_music) and cybeat_artists (id_artist) so orphan links
--            are prevented and deletions cascade automatically.
-- Note     : Existing indexes PRIMARY (id_music, id_artist) and
--            idx_music_artists_artist_music (id_artist, id_music) already cover
--            both foreign key columns. Ensure all three tables use InnoDB.

-- 1. Clean up orphan rows if any exist before applying foreign keys
DELETE ma FROM cybeat_music_artists AS ma
LEFT JOIN musics AS m ON m.id_music = ma.id_music
WHERE m.id_music IS NULL;

DELETE ma FROM cybeat_music_artists AS ma
LEFT JOIN cybeat_artists AS a ON a.id_artist = ma.id_artist
WHERE a.id_artist IS NULL;

-- 2. Add foreign key constraints
ALTER TABLE cybeat_music_artists
    ADD CONSTRAINT fk_cybeat_music_artists_music
        FOREIGN KEY (id_music) REFERENCES musics (id_music)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    ADD CONSTRAINT fk_cybeat_music_artists_artist
        FOREIGN KEY (id_artist) REFERENCES cybeat_artists (id_artist)
        ON DELETE CASCADE
        ON UPDATE CASCADE;

INSERT IGNORE INTO cybeat_migrations (migration, batch)
VALUES ('20261225173152_add_foreign_keys_to_cybeat_music_artists', 1);

-- Migration: 20261220205300_optimize_musics_title_and_sort_indexes
-- Purpose  : Change musics.title from TEXT to VARCHAR(255) (current MAX(CHAR_LENGTH(title)) = 255)
--            and replace prefix indexes with full composite indexes so MySQL can satisfy
--            ORDER BY title/artist without filesort on category API v2.
-- Note     : Preserves existing table/column charset and collation.
--            Verify collation match if joining title/artist with other tables.

DROP INDEX idx_title ON musics;
DROP INDEX idx_musics_title_id ON musics;
DROP INDEX idx_musics_artist_title_id ON musics;

ALTER TABLE musics
    MODIFY COLUMN title VARCHAR(255) NULL DEFAULT NULL;

CREATE INDEX idx_musics_title_id
    ON musics (title, id_music);

CREATE INDEX idx_musics_artist_title_id
    ON musics (artist, title, id_music);

INSERT IGNORE INTO cybeat_migrations (migration, batch)
VALUES ('20261220205300_optimize_musics_title_and_sort_indexes', 1);

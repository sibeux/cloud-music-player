-- Migration: 20261224231000_create_cybeat_music_lyrics_table
-- Purpose  : Create cybeat_music_lyrics table for storing line-synced (LRC),
--            word-synced (Enhanced LRC), plain lyrics, and instrumental status
--            per track without bloating the musics table.

CREATE TABLE IF NOT EXISTS cybeat_music_lyrics (
    music_id INT NOT NULL,
    status ENUM('word_synced', 'synced', 'plain', 'instrumental', 'not_found') NOT NULL DEFAULT 'not_found',
    synced_lyrics MEDIUMTEXT NULL,
    plain_lyrics MEDIUMTEXT NULL,
    offset_ms INT NOT NULL DEFAULT 0,
    source VARCHAR(50) NULL DEFAULT NULL,
    is_locked TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (music_id),
    CONSTRAINT fk_cybeat_music_lyrics_music
        FOREIGN KEY (music_id) REFERENCES musics (id_music)
        ON DELETE CASCADE
        ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO cybeat_migrations (migration, batch)
VALUES ('20261224231000_create_cybeat_music_lyrics_table', 1);

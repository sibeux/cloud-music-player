-- Migration: 20261220204200_create_cybeat_migrations_table
-- Purpose  : Membuat tabel tracking migrasi database (cybeat_migrations).

CREATE TABLE IF NOT EXISTS cybeat_migrations (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    migration VARCHAR(255) NOT NULL,
    batch INT UNSIGNED NOT NULL DEFAULT 1,
    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cybeat_migrations_migration (migration)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO cybeat_migrations (migration, batch)
VALUES ('20261220204200_create_cybeat_migrations_table', 1);

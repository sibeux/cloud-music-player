# Database Migrations (`cybeat_migrations`)

This folder stores SQL migration queries for the `cloud-music-player` database.

## Naming Convention
```text
YYYYMMDDHHMMSS_short_description.sql
```
Example: `20261220204300_add_category_sort_indexes.sql`.

## Required Rule for Every Migration
Every migration file **must** end with an insert into `cybeat_migrations`:

```sql
INSERT IGNORE INTO cybeat_migrations (migration, batch)
VALUES ('YYYYMMDDHHMMSS_short_description', 1);
```

## Initial Execution Order
1. Run `20261220204200_create_cybeat_migrations_table.sql` first.
2. Run subsequent migration files in ascending timestamp order.

## Check Applied Migrations
```sql
SELECT id, migration, batch, applied_at
FROM cybeat_migrations
ORDER BY id ASC;
```

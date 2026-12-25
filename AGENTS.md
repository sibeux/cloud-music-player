# AGENTS.md

Mandatory guidelines for all AI agents and contributors modifying the `cloud-music-player` repository.

## 1. API Documentation (Swagger / OpenAPI)

- **Always update `api/docs/openapi.yaml`** whenever you add, modify, deprecate, or remove any API endpoint.
- Keep all documented details in sync with the actual implementation:
  - Endpoint path and HTTP method(s)
  - Query parameters, path parameters, and request body schema
  - Authentication requirements (e.g., Bearer JWT, role/privacy restrictions)
  - Response schemas, status codes, and error formats (including pagination `meta` fields where applicable)
- Do not consider an API task complete until `api/docs/openapi.yaml` reflects the changes.

## 2. Database Migrations (`cybeat_migrations`)

- **Always place new SQL migrations in `database/migrations/`** (not `sql/`).
- Follow the naming convention in `database/migrations/README.md`: `YYYYMMDDHHMMSS_short_description.sql`.
- **Every migration file must end with** recording itself in `cybeat_migrations`:
  ```sql
  INSERT IGNORE INTO cybeat_migrations (migration, batch)
  VALUES ('YYYYMMDDHHMMSS_short_description', 1);
  ```

## 3. Verification Before Finishing

- Run `php -l` on every modified PHP file to ensure there are no syntax errors.
- Validate that `api/docs/openapi.yaml` remains valid YAML and matches the changed endpoint behavior.

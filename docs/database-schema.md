# Database Schema

This document describes the current application schema derived from the migration history in `database/migrations`.

Scope:
- It reflects the latest migrated structure, not historical intermediate states.
- It is based on the migrations in this repository as of 2026-06-19.
- JSON shape migrations and read-time JSON contracts are mentioned only where they clarify persisted columns.

## Migration Conventions

All migrations MUST be atomic and idempotent (mandatory from 2026-12 onwards):

- **One schema change per migration file** (e.g. one index per file). MySQL DDL is non-transactional: `Migrator::runMigration()` only wraps migrations in a transaction when the schema grammar supports it (false for MySQL), and MySQL commits DDL implicitly regardless. A mid-migration failure therefore leaves earlier changes applied but the migration unrecorded, so the next `php artisan migrate` re-runs the whole file and fails on the already-applied change ("Duplicate key name") — permanently stuck until manual intervention.
- **Guard every change in `up()` so it is skipped when already applied:**

  ```php
  $table = config('epicollect.tables.entries');
  if (Schema::hasIndex($table, 'idx_name')) {
      return;
  }
  Schema::table($table, function (Blueprint $table) {
      $table->index([...], 'idx_name');
  });
  ```

- **Guard `down()` symmetrically** (`if (!Schema::hasIndex($table, 'idx_name')) { return; }` before `dropIndex`).
- Guards make migrations safe to retry, safe on partially-migrated environments (e.g. local test DBs), and safe when re-applied across environments.

## Current Tables

### `users`

Purpose: application users and server-level roles.

Columns:
- `id`: `INT`, primary key, auto increment
- `name`: `VARCHAR(100)`, not null
- `last_name`: `VARCHAR(100)`, not null
- `email`: `VARCHAR(255)`, not null
- `password`: `VARCHAR(255)`, not null
- `avatar`: `VARCHAR(200)`, not null
- `remember_token`: `VARCHAR(200)`, not null
- `server_role`: `ENUM('basic','admin','superadmin')`, default `basic`
- `created_at`: `TIMESTAMP(3)`, default `CURRENT_TIMESTAMP(3)`
- `updated_at`: `TIMESTAMP(3)`, default `CURRENT_TIMESTAMP(3)`
- `state`: `ENUM('active','disabled','unverified','archived')`, default `unverified`
- `api_token`: `VARCHAR(255)`, default empty string

Indexes:
- Primary key on `id`
- Unique index `email` on `email`
- Index `idx_users_api_token` on `api_token`

Notes:
- The old `provider` column was dropped when `users_providers` was introduced.

### `users_providers`

Purpose: external or local authentication providers linked to users.

Columns:
- `id`: `INT`, primary key, auto increment
- `user_id`: `INT`, not null
- `email`: `VARCHAR(255)`, not null
- `provider`: `VARCHAR(200)`, not null
- `created_at`: `TIMESTAMP`, default current timestamp
- `updated_at`: `TIMESTAMP`, default current timestamp, auto-updated by DB

Indexes:
- Primary key on `id`
- Unique composite index on `email`, `provider`

Foreign keys:
- `user_id -> users.id` with `ON DELETE CASCADE`

### `users_passwordless_web`

Purpose: passwordless web login tokens.

Columns:
- `id`: `INT`, primary key, auto increment
- `email`: `VARCHAR(255)`, not null
- `token`: `VARCHAR(500)`, not null
- `created_at`: `TIMESTAMP`, default current timestamp
- `expires_at`: `TIMESTAMP`, default current timestamp
- `attempts`: `TINYINT`, default `3`

Indexes:
- Primary key on `id`
- Unique index `email` on `email`

### `users_passwordless_api`

Purpose: passwordless API login codes.

Columns:
- `id`: `INT`, primary key, auto increment
- `email`: `VARCHAR(255)`, not null
- `code`: `VARCHAR(500)`, not null
- `created_at`: `TIMESTAMP`, default current timestamp
- `expires_at`: `TIMESTAMP`, default current timestamp
- `attempts`: `TINYINT`, default `3`

Indexes:
- Primary key on `id`
- Unique index `email` on `email`

### `projects`

Purpose: project metadata, ownership reference, visibility, and access controls.

Columns:
- `id`: `INT`, primary key, auto increment
- `name`: `VARCHAR(50)`, not null
- `slug`: `VARCHAR(50)`, not null
- `ref`: `VARCHAR(100)`, not null
- `description`: `TEXT`, not null
- `small_description`: `TEXT`, not null
- `access`: `ENUM('public','private')`, default `public`
- `visibility`: `ENUM('listed','hidden')`, default `listed`
- `category`: `VARCHAR(100)`, default `general`
- `created_by`: `INT`, indexed, no current foreign key
- `created_at`: `TIMESTAMP(3)`, default `CURRENT_TIMESTAMP(3)`
- `updated_at`: `TIMESTAMP(3)`, default `CURRENT_TIMESTAMP(3)`
- `status`: `ENUM('active','trashed','locked','archived')`, default `active`
- `can_bulk_upload`: `ENUM('nobody','members','everybody')`, default `nobody`
- `app_link_visibility`: `ENUM('shown','hidden')`, default `hidden`

Indexes:
- Primary key on `id`
- Unique index `slug_UNIQUE` on `slug`
- Non-unique index `fk_projects_user_id` on `created_by`

Notes:
- `logo_url` was dropped in 2026.
- The original foreign key from `created_by` to `users.id` was removed in 2023 and not restored.

### `project_roles`

Purpose: per-project membership and role assignment.

Columns:
- `id`: `INT`, primary key, auto increment
- `project_id`: `INT`, indexed
- `user_id`: `INT`, indexed
- `role`: `ENUM('creator','manager','curator','collector','viewer')`, default `collector`

Indexes:
- Primary key on `id`
- Index `fk_project_roles_project_id` on `project_id`
- Index `fk_project_roles_user_id` on `user_id`

Foreign keys:
- `project_id -> projects.id` with `ON DELETE CASCADE`
- `user_id -> users.id` with `ON DELETE CASCADE`

### `project_structures`

Purpose: stored project definition JSON, derived project extra JSON, and mapping JSON.

Columns:
- `id`: `INT`, primary key, auto increment
- `project_id`: `INT`, indexed
- `project_definition`: `JSON`, nullable
- `project_extra`: `JSON`, nullable
- `project_mapping`: `JSON`, nullable
- `updated_at`: `TIMESTAMP(3)`, default `CURRENT_TIMESTAMP(3)`

Indexes:
- Primary key on `id`
- Index `fk_project_structures_project_id` on `project_id`

Foreign keys:
- `project_id -> projects.id` with `ON DELETE CASCADE`

Notes:
- `project_forms_extra` existed temporarily and was dropped in 2017.
- The original migration sets compressed row format for this table.
- `project_mapping` stores mapping definitions. Current application code normalizes the effective default mapping on
  read through `ProjectMappingDTO`; legacy rows may contain more than one `is_default: true` value even though consumers
  should see only one effective default.

### `project_stats`

Purpose: per-project counters for entries and storage usage.

Columns:
- `id`: `INT`, primary key, auto increment
- `project_id`: `INT`, indexed
- `total_entries`: `INT`, not null
- `total_files`: `BIGINT`, signed, default `0`
- `total_bytes`: `BIGINT`, signed, default `0`
- `total_bytes_updated_at`: `TIMESTAMP`, nullable
- `video_files`: `BIGINT`, signed, default `0`
- `photo_files`: `BIGINT`, signed, default `0`
- `photo_bytes`: `BIGINT`, signed, default `0`
- `audio_files`: `BIGINT`, signed, default `0`
- `audio_bytes`: `BIGINT`, signed, default `0`
- `video_bytes`: `BIGINT`, signed, default `0`
- `form_counts`: `JSON`, nullable
- `branch_counts`: `JSON`, nullable

Indexes:
- Primary key on `id`
- Index `fk_project_stats_project_id` on `project_id`
- Index `idx_project_stats_total_entries` on `total_entries`
- Composite index `idx_project_stats_project_total_bytes` on `project_id`, `total_bytes`

Foreign keys:
- `project_id -> projects.id` with `ON DELETE CASCADE`

Notes:
- `total_users` was dropped in 2025.
- Storage counters were added in 2025 and later changed from unsigned to signed `BIGINT`.
- `form_counts` and `branch_counts` are cached JSON counters keyed by form refs and branch owner input refs.
- System aggregate totals and admin project views read these cached counters instead of counting `entries` and
  `branch_entries` directly on every request.

### `projects_featured`

Purpose: featured-project list.

Columns:
- `id`: `INT`, primary key, auto increment
- `project_id`: `INT`, indexed
- `created_at`: `TIMESTAMP(3)`, default `CURRENT_TIMESTAMP(3)`
- `updated_at`: `TIMESTAMP(3)`, default `CURRENT_TIMESTAMP(3)`

Indexes:
- Primary key on `id`
- Index `fk_projects_featured_project_id` on `project_id`

Foreign keys:
- `project_id -> projects.id` with `ON DELETE CASCADE`

### `entries`

Purpose: root form submissions.

Columns:
- `id`: `INT`, primary key, auto increment
- `project_id`: `INT`, indexed, no current foreign key
- `uuid`: `VARCHAR(255)`, not null
- `parent_uuid`: `VARCHAR(200)`, not null
- `form_ref`: `VARCHAR(200)`, default empty string
- `parent_form_ref`: `VARCHAR(200)`, default empty string
- `user_id`: `INT`, nullable
- `platform`: `VARCHAR(255)`, default empty string
- `device_id`: `VARCHAR(255)`, default empty string
- `created_at`: `TIMESTAMP(3)`, default `CURRENT_TIMESTAMP(3)`
- `uploaded_at`: `TIMESTAMP(3)`, default `CURRENT_TIMESTAMP(3)`
- `title`: `LONGTEXT`, not null
- `entry_data`: `JSON`, nullable
- `geo_json_data`: `JSON`, nullable
- `child_counts`: `INT`, default `0`
- `branch_counts`: `JSON`, nullable

Indexes:
- Primary key on `id`
- Unique index `uuid` on `uuid`
- Index `fk_entries_project_id` on `project_id`
- Composite index `entries_search` on `project_id`, `form_ref`, `created_at`
- Composite index `idx_entries_project_form_ref_id` on `project_id`, `form_ref`, `id`
- Composite index `idx_entries_project_form_ref_parent_uuid` on `project_id`, `form_ref`, `parent_uuid`

Notes:
- The foreign key from `project_id` to `projects.id` was dropped in 2023.
- The original migration sets compressed row format for this table.
- A non-unique index `index_uuid` on `uuid` was added by hand in production only and is dropped by migration `2026_12_06_000001_drop_index_uuid_on_entries`; the unique index `uuid` serves those lookups.

Persisted JSON contracts:
- `entry_data` stores the normalised entry envelope described by `public/schemas/entry-data.schema.json`
- `geo_json_data` stores a location index described by `public/schemas/geo-json-data.schema.json`

Example `entry_data` value:

```json
{
  "id": "3ac0f40b-5ca2-4c29-8db4-c9758784128a",
  "type": "entry",
  "entry": {
    "title": "Corporis voluptatem soluta quisquam sit odio voluptas est.",
    "answers": {
      "1e7640c890164034a4cff02ba2d99a52_5784e0609397d_5784e066e710d": {
        "answer": "Corporis voluptatem soluta quisquam sit odio voluptas est.",
        "was_jumped": false
      },
      "1e7640c890164034a4cff02ba2d99a52_5784e0609397d_5810ba45ae824": {
        "answer": {
          "accuracy": 7,
          "latitude": 61.886241,
          "longitude": -65.348699
        },
        "was_jumped": false
      }
    },
    "created_at": "2026-04-09T16:39:09.000Z",
    "entry_uuid": "3ac0f40b-5ca2-4c29-8db4-c9758784128a",
    "project_version": "2026-04-09 18:31:16"
  },
  "attributes": {
    "form": {
      "ref": "1e7640c890164034a4cff02ba2d99a52_5784e0609397d",
      "type": "hierarchy"
    }
  },
  "relationships": {
    "branch": {
      "data": {
        "owner_input_ref": "",
        "owner_entry_uuid": ""
      }
    },
    "parent": {
      "data": {
        "parent_form_ref": "",
        "parent_entry_uuid": ""
      }
    }
  }
}
```

Example `geo_json_data` value:

```json
{
  "1e7640c890164034a4cff02ba2d99a52_5784e0609397d_5810ba45ae824": {
    "id": "3ac0f40b-5ca2-4c29-8db4-c9758784128a",
    "type": "Feature",
    "geometry": {
      "type": "Point",
      "coordinates": [
        -65.348699,
        61.886241
      ]
    },
    "properties": {
      "uuid": "3ac0f40b-5ca2-4c29-8db4-c9758784128a",
      "title": "Corporis voluptatem soluta quisquam sit odio voluptas est.",
      "accuracy": 7,
      "created_at": "2026-04-09",
      "possible_answers": {
        "5784e0e6e711f": 1,
        "5784e108e7124": 1
      }
    }
  }
}
```

### `branch_entries`

Purpose: branch form submissions owned by an entry.

Columns:
- `id`: `INT`, primary key, auto increment
- `project_id`: `INT`, indexed, no current foreign key
- `uuid`: `VARCHAR(255)`, not null
- `owner_entry_id`: `INT`, indexed
- `owner_uuid`: `VARCHAR(200)`, default empty string
- `owner_input_ref`: `VARCHAR(200)`, not null
- `form_ref`: `VARCHAR(200)`, default empty string
- `user_id`: `INT`, nullable
- `platform`: `VARCHAR(255)`, default empty string
- `device_id`: `VARCHAR(255)`, default empty string
- `created_at`: `TIMESTAMP(3)`, default `CURRENT_TIMESTAMP(3)`
- `uploaded_at`: `TIMESTAMP(3)`, default `CURRENT_TIMESTAMP(3)`
- `title`: `LONGTEXT`, not null
- `entry_data`: `JSON`, nullable
- `geo_json_data`: `JSON`, nullable

Indexes:
- Primary key on `id`
- Unique index `uuid` on `uuid`
- Index `fk_branch_entries_project_id` on `project_id`
- Index `fk_branch_entries_entries_id` on `owner_entry_id`
- Composite index `branch_entries_search` on `project_id`, `owner_input_ref`, `created_at`
- Composite index `branch_entries_optimized_search` on `project_id`, `form_ref`, `owner_input_ref`
- Composite index `idx_branch_entries_project_form_ref_id` on `project_id`, `form_ref`, `id`

Foreign keys:
- `owner_entry_id -> entries.id` with `ON DELETE CASCADE`

Notes:
- The foreign key from `project_id` to `projects.id` was dropped in 2023.
- The original migration sets compressed row format for this table.
- A non-unique index `index_uuid` on `uuid` was added by hand in production only and is dropped by migration `2026_12_06_000002_drop_index_uuid_on_branch_entries`; the unique index `uuid` serves those lookups.

`branch_entries.entry_data` and `branch_entries.geo_json_data` use the same published schemas as `entries`, with `type` set to `branch_entry` and the branch ownership fields populated under `relationships.branch.data`.

### `system_stats`

Purpose: point-in-time aggregate system snapshots.

Columns:
- `id`: `INT`, primary key, auto increment
- `user_stats`: `JSON`, nullable
- `project_stats`: `JSON`, nullable
- `entries_stats`: `JSON`, nullable
- `branch_entries_stats`: `JSON`, nullable
- `created_at`: `TIMESTAMP`, default current timestamp

Indexes:
- Primary key on `id`

### `oauth_clients`

Purpose: Laravel Passport OAuth clients.

Columns:
- `id`: `BIGINT UNSIGNED`, primary key, auto increment
- `user_id`: `BIGINT UNSIGNED`, nullable, indexed
- `name`: `VARCHAR(255)`, not null
- `secret`: `VARCHAR(100)`, nullable
- `provider`: `VARCHAR(255)`, nullable
- `redirect`: `TEXT`, not null
- `personal_access_client`: `BOOLEAN`, not null
- `password_client`: `BOOLEAN`, not null
- `grant_types`: `TEXT`, not null (JSON array of OAuth grant types, e.g. `["client_credentials"]`)
- `redirect_uris`: `TEXT`, not null (JSON array of redirect URIs)
- `revoked`: `BOOLEAN`, not null
- `created_at`: `TIMESTAMP`, nullable Laravel timestamp
- `updated_at`: `TIMESTAMP`, nullable Laravel timestamp

Indexes:
- Primary key on `id`
- Index on `user_id`

Notes:
- `grant_types` and `redirect_uris` were added by migration `2026_06_19_000001` to satisfy Passport 13's read path (`Bridge\ClientRepository::fromClientModel` reads both unconditionally). The old `personal_access_client` / `password_client` booleans are retained for backward compatibility but are no longer consulted by Passport 13. `redirect_uris` is stored as a JSON array; the old `redirect` column stores a single URI as a string and remains in place.

### `oauth_access_tokens`

Purpose: Passport access tokens.

Columns:
- `id`: `VARCHAR(100)`, primary key
- `user_id`: `BIGINT UNSIGNED`, nullable, indexed
- `client_id`: `BIGINT UNSIGNED`, not null
- `name`: `VARCHAR(255)`, nullable
- `scopes`: `TEXT`, nullable
- `revoked`: `BOOLEAN`, not null
- `created_at`: `TIMESTAMP`, nullable Laravel timestamp
- `updated_at`: `TIMESTAMP`, nullable Laravel timestamp
- `expires_at`: `DATETIME`, nullable

Indexes:
- Primary key on `id`
- Index on `user_id`

### `oauth_client_projects`

Purpose: links OAuth clients to projects.

Columns:
- `id`: `INT`, primary key, auto increment
- `project_id`: `INT`, indexed
- `client_id`: `INT`, not null
- `client_secret_recoverable`: `TEXT`, nullable, encrypted at rest via Laravel's `encrypted` cast (APP_KEY)
- `created_at`: `TIMESTAMP`, default current timestamp
- `updated_at`: `TIMESTAMP`, default current timestamp

Indexes:
- Primary key on `id`
- Index `fk_oauth_client_projects_project_id` on `project_id`

Foreign keys:
- `project_id -> projects.id` with `ON DELETE CASCADE`

Notes:
- There is no migration-defined foreign key from `client_id` to `oauth_clients.id`.
- `client_secret_recoverable` was added by migration `2026_06_09_000001` to preserve the pre-hash secret before Passport 13's `passport:hash` command permanently hashes `oauth_clients.secret`. The value is encrypted at rest with `Crypt::encryptString()` and read via the `encrypted` Eloquent cast on `OAuthClientProject`. Migration `2026_06_16_000001` renamed the column from `client_secret_plain` to `client_secret_recoverable` to remove the misleading "plain" name (the value is encrypted, not stored in clear text). The `down()` migration of the original migration decrypts the value back into `oauth_clients.secret` if rolled back.

## Removed Tables

These tables existed historically but are not part of the current schema after later migrations:

- `entries_history`
- `branch_entries_history`
- `entries_archive`
- `branch_entries_archive`
- `storage_stats`
- `users_verify`
- `users_reset_password`
- `oauth_personal_access_clients` — dropped by migration `2026_06_19_000002` (Passport 13 no longer uses this table; see `vendor/laravel/passport/UPGRADE.md:116-124`). Contained 1 row referencing `oauth_clients.id=1` from 2017-06-21, intentionally dropped — the row was functionally dead in Passport 13.
- `oauth_auth_codes` — dropped by migration `2026_06_19_000002` (this app never enabled the `authorization_code` grant)
- `oauth_refresh_tokens` — dropped by migration `2026_06_19_000002` (this app never enabled the `refresh_token` grant; `OAuthController::issueToken` only handles access tokens)

## Current Relationship Summary

Active foreign keys still defined by migrations:

- `project_roles.project_id -> projects.id`
- `project_roles.user_id -> users.id`
- `project_structures.project_id -> projects.id`
- `project_stats.project_id -> projects.id`
- `projects_featured.project_id -> projects.id`
- `branch_entries.owner_entry_id -> entries.id`
- `users_providers.user_id -> users.id`
- `oauth_client_projects.project_id -> projects.id`

Important non-FK references:

- `projects.created_by` is indexed but no longer constrained to `users.id`
- `entries.project_id` is indexed but no longer constrained to `projects.id`
- `branch_entries.project_id` is indexed but no longer constrained to `projects.id`
- `entries.user_id` and `branch_entries.user_id` have no migration-defined foreign keys
- `oauth_*` Passport tables do not define foreign keys in these migrations

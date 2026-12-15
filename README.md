# WebMoves Migrations

Forward-only, run-once database/content migrations for WordPress sites, run via WP-CLI.
Thin wrapper around [`deliciousbrains/wp-migrations`](https://github.com/deliciousbrains/wp-migrations).

## Why this exists

Some changes can't live in code alone — creating a taxonomy term, tagging posts, adding
a menu item, seeding an option. Historically these were one-off `wp eval-file scripts/*.php`
runs with no record of whether they'd been applied to a given environment (so they had to be
copied around and run by hand, per environment). This plugin gives them a ledger:

- Each migration runs **exactly once per environment**. Applied migrations are recorded in
  the `{prefix}dbrns_migrations` table — which lives in each environment's own database, so
  staging and production track independently.
- Migrations are **files in version control**, ordered by a date prefix.

> This is for **forward-only, run-once** changes. Re-runnable utilities (content rebuilds,
> seeders you intentionally run again) do **not** belong here — keep those as plain scripts.

## Usage (WP-CLI only)

```bash
wp webmoves migrate                          # run all pending migrations
wp webmoves migrate AddFooThing              # run one specific migration (by class name)
wp webmoves migrate AddFooThing --rollback   # roll back ONE named migration
wp scaffold migration AddFooThing          # generate a new migration class
```

> Rollback is **per-migration and must name the class** (`get_class_name`, i.e. the filename
> minus the date prefix). Bare `wp webmoves migrate --rollback` is a no-op. The migration file
> must still exist and implement `rollback()`.

The plugin must be **active** in the environment for the command to register
(`wp plugin activate webmoves-migrations`). It does nothing on normal web requests.

## Writing a migration

Create `scripts/migrations/YYYY_MM_DD_DescriptiveName.php` (in the repo root's `scripts/`
tree, **not** inside this plugin). The class name must match the part after the date prefix:

```php
<?php

use DeliciousBrains\WPMigrations\Database\AbstractMigration;

class AddFooThing extends AbstractMigration {

	public function run() {
		$term = wp_insert_term( 'Foo', 'category', [ 'slug' => 'foo' ] );

		// ALWAYS throw on failure (see "Always throw on failure" below). The runner
		// records run() as applied the moment it returns, so an unchecked error is a
		// silent false success. WP APIs return WP_Error rather than throwing — check it.
		if ( is_wp_error( $term ) ) {
			throw new \RuntimeException( 'AddFooThing failed: ' . $term->get_error_message() );
		}
	}

	// Optional. Implement to support `wp webmoves migrate AddFooThing --rollback`.
	public function rollback() {
	}
}
```

## Always throw on failure

The runner has **no `try/catch` and checks no return values** — it calls `run()`, increments
the count, then records the migration as applied. The consequence:

- If `run()` **returns** — even after a logical failure — the migration is recorded as **done**
  and never retried. A silent false success.
- If `run()` **throws** — the command exits **non-zero**, the migration is **not** recorded,
  and it retries on the next `wp webmoves migrate`.

WordPress APIs return `WP_Error` objects rather than throwing, so you must check results and
throw yourself. **Treat any unexpected condition as fatal — throw.** Never let a migration
finish "happily" when its work didn't actually land. A loud, retryable failure is always
better than a migration that thinks it succeeded.

```php
$result = wp_set_object_terms( $post_id, $term_id, 'service-state' );
if ( is_wp_error( $result ) ) {
	throw new \RuntimeException( 'Could not tag post ' . $post_id . ': ' . $result->get_error_message() );
}
```

> No transaction: a migration that throws partway leaves any writes made *before* the throw in
> place (there's no rollback of DB state). Keep `run()` **idempotent** so the retry safely
> re-applies from the start.

## Where migrations live

Migration files are in the repo's top-level **`scripts/migrations/`**, not inside this
plugin. The plugin points the runner there via the `dbi_wp_migrations_paths` filter
(`ABSPATH . 'scripts/migrations'`). This way migration files:

- deploy via `deploy.sh`'s `extraPaths` (which already copies `scripts/`), and
- inherit `scripts/.htaccess`'s HTTP deny, so they're never web-reachable —
  no per-plugin `.htaccess` required.

## Installing

The plugin is installed **out-of-band** in each webroot (local + production); it is not
tracked in the site repos. `vendor/` is committed here so an install is just a copy:

```bash
# from a checkout of this repo
rsync -a --delete --exclude .git ./ <webroot>/wp-content/plugins/webmoves-migrations/
wp plugin activate webmoves-migrations
```

After changing dependencies: `composer install --no-dev --optimize-autoloader` and commit `vendor/`.

## Deploy pipeline

With `environments.<env>.runMigrations: true` in the site's `deploy-config.json`, `deploy.sh`
snapshots the DB, activates this plugin and runs `wp webmoves migrate`. A throwing migration
fails the deploy (code is rolled back; DB writes are not). Ship `scripts/` (with its deny-all
`.htaccess`) via `wordpress.extraPaths`.

## Migrating a site from utopia-migrations

Same library, same ledger table (`{prefix}dbrns_migrations`), so applied migrations carry over:

1. Install this plugin, `wp plugin deactivate utopia-migrations`, `wp plugin activate webmoves-migrations`.
2. In the site's `deploy.sh`, change `utopia-migrations` → `webmoves-migrations` and
   `wp utopia migrate` → `wp webmoves migrate`.
3. Delete the old `utopia-migrations` folder.

Site-specific helpers (e.g. utopia-new's Permalink Manager wrappers) do not belong here; keep
them in that site's own code.

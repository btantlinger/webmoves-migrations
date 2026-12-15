<?php
/**
 * Plugin Name:  WebMoves Migrations
 * Description:  Forward-only, run-once database/content migrations, executed via WP-CLI (wp webmoves migrate). Built on deliciousbrains/wp-migrations. Each environment tracks applied migrations independently in its own DB table ({prefix}dbrns_migrations).
 * Version:      1.0.0
 * Author:       WebMoves
 * Requires PHP: 8.1
 * License:      GPL-2.0-or-later
 *
 * Usage (WP-CLI only):
 *   wp webmoves migrate                          # run all pending migrations
 *   wp webmoves migrate <ClassName>              # run one specific migration
 *   wp webmoves migrate <ClassName> --rollback   # roll back ONE named migration (file must still
 *                                                #   exist and implement rollback()). Bare
 *                                                #   `--rollback` with no class name is a no-op.
 *   wp scaffold migration <Name>                 # generate a new migration class
 *
 * Migrations live in the site repo's top-level scripts/migrations/ dir (ABSPATH-relative)
 * as classes extending \DeliciousBrains\WPMigrations\Database\AbstractMigration, with a
 * run() method (and optional rollback()). Filename / ordering format:
 *   YYYY_MM_DD_DescriptiveClassName.php
 * Override the directory with the WEBMOVES_MIGRATIONS_PATH constant or the
 * `webmoves_migrations_path` filter.
 *
 * Migrations must be idempotent: WordPress writes are not transactional, so a
 * migration that fails partway is not recorded and will be retried on the next run.
 *
 * Successor to the per-site copies of utopia-migrations. It keeps the same ledger
 * table, so a site switching over keeps its record of applied migrations; only the
 * command name changes (wp utopia migrate -> wp webmoves migrate).
 */

defined( 'ABSPATH' ) || exit;

// Migrations only ever run under WP-CLI. Stay completely inert on web requests —
// nothing here should ever execute during a normal page load.
if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
	return;
}

$webmoves_migrations_autoload = __DIR__ . '/vendor/autoload.php';
if ( ! is_readable( $webmoves_migrations_autoload ) ) {
	\WP_CLI::warning( 'webmoves-migrations: vendor/autoload.php not found — run `composer install` in ' . __DIR__ );
	return;
}
require_once $webmoves_migrations_autoload;

// The library's Migrator is a singleton: whichever plugin instantiates it first owns
// the command name. Running this alongside a legacy utopia-migrations copy would leave
// one of the two commands silently unregistered, so say so instead.
// (is_plugin_active() isn't loaded yet at plugin load time, so read the option directly.)
if ( in_array( 'utopia-migrations/utopia-migrations.php', (array) get_option( 'active_plugins', array() ), true ) ) {
	\WP_CLI::warning( 'webmoves-migrations: utopia-migrations is also active; deactivate it (both share the same ledger table).' );
}

// Migrations live in the site repo's top-level scripts/migrations dir (webroot-relative).
// Keeping them there means they ride the deploy's `extraPaths` copy and inherit
// scripts/.htaccess's HTTP deny — so the migration files are never web-reachable.
add_filter(
	'dbi_wp_migrations_paths',
	static function (): array {
		$path = defined( 'WEBMOVES_MIGRATIONS_PATH' ) ? WEBMOVES_MIGRATIONS_PATH : ABSPATH . 'scripts/migrations';
		return array( apply_filters( 'webmoves_migrations_path', $path ) );
	}
);

// Registers `wp webmoves migrate` (+ `wp scaffold migration`).
$webmoves_migrator = \DeliciousBrains\WPMigrations\Database\Migrator::instance( 'webmoves' );

// The library defines setup() — which creates its ledger table
// ({prefix}dbrns_migrations) — but never calls it itself; it SELECTs from the
// table unconditionally and would error if it's missing. Ensure it exists before
// any migrate run. setup() is an idempotent no-op (a SHOW TABLES check) once present.
if ( method_exists( $webmoves_migrator, 'setup' ) ) {
	$webmoves_migrator->setup();
}

#!/usr/bin/env node
/**
 * Run the integration layer without Docker: WordPress's own test library and a WordPress core on
 * this machine, against a local MariaDB/MySQL (for example a local WordPress site's server), in a database of its own
 * that the test library wipes on every run.
 *
 *   npm run test:int:local                   Every integration test.
 *   npm run test:int:local -- --filter Kill  Any PHPUnit option.
 *
 * Needs (once):
 *   - the test library: git clone --depth 1 --filter=blob:none --sparse -b 7.1.5 https://github.com/WordPress/wordpress-develop.git
 *     then git sparse-checkout set tests/phpunit/includes tests/phpunit/data
 *   - a core: wp core download --version=7.1.5 --path=<dir>
 *   - an empty database (default flareo_tests) the DB user can write.
 * Where they are: FLAREO_TESTS_HOME (default ~/.cache/flareo-tests, holding wordpress-develop/
 * and wordpress/). DB credentials come from the environment (FLAREO_TESTS_DB_USER, _PASSWORD, _HOST,
 * _NAME) or, with FLAREO_TESTS_COVE_SITE=<site>, from that local site's wp-config.php at run time.
 * Nothing is written to the repository.
 *
 * `npm run test:int` (wp-env, Docker) stays the house way and what CI runs.
 * --modules-off (npm run test:int:off:local) runs tests/php/modules-off with the AI Chatbot off (D11).
 */
import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, writeFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { join } from 'node:path';
import { ROOT } from './root.mjs';

const home = process.env.FLAREO_TESTS_HOME || join( homedir(), '.cache/flareo-tests' );
const testsDir = join( home, 'wordpress-develop/tests/phpunit' );
const core = join( home, 'wordpress' );
for ( const [ path, what ] of [ [ join( testsDir, 'includes/functions.php' ), 'the WordPress test library' ], [ join( core, 'wp-settings.php' ), 'a WordPress core' ] ] ) {
	if ( ! existsSync( path ) ) {
		console.log( `Missing ${ what } at ${ path }. See the header of tests/bin/int-local.mjs.` );
		process.exit( 2 );
	}
}

const db = {
	user: process.env.FLAREO_TESTS_DB_USER,
	password: process.env.FLAREO_TESTS_DB_PASSWORD,
	host: process.env.FLAREO_TESTS_DB_HOST,
	name: process.env.FLAREO_TESTS_DB_NAME || 'flareo_tests',
};
if ( ! db.user && process.env.FLAREO_TESTS_COVE_SITE ) {
	const r = spawnSync( 'cove', [ 'wp', process.env.FLAREO_TESTS_COVE_SITE, 'eval', 'echo json_encode( array( DB_USER, DB_PASSWORD, DB_HOST ) );' ], { encoding: 'utf8' } );
	const line = ( r.stdout || '' ).split( '\n' ).find( ( l ) => l.startsWith( '[' ) );
	if ( ! line ) {
		console.log( `Could not read the DB credentials of local site ${ process.env.FLAREO_TESTS_COVE_SITE }.` );
		process.exit( 2 );
	}
	[ db.user, db.password, db.host ] = JSON.parse( line );
}
if ( ! db.user ) {
	console.log( 'Set FLAREO_TESTS_DB_USER / _PASSWORD / _HOST, or FLAREO_TESTS_COVE_SITE=<local site>.' );
	process.exit( 2 );
}

// The config reads the credentials from the environment: no password on disk.
mkdirSync( home, { recursive: true } );
writeFileSync(
	join( home, 'wp-tests-config.php' ),
	`<?php
define( 'ABSPATH', ${ JSON.stringify( core + '/' ) } );
define( 'WP_DEFAULT_THEME', 'default' );
define( 'WP_DEBUG', true );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'DB_NAME', getenv( 'FLAREO_TESTS_DB_NAME' ) );
define( 'DB_USER', getenv( 'FLAREO_TESTS_DB_USER' ) );
define( 'DB_PASSWORD', getenv( 'FLAREO_TESTS_DB_PASSWORD' ) );
define( 'DB_HOST', getenv( 'FLAREO_TESTS_DB_HOST' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
$table_prefix = 'wptests_';
define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Flareo AI tests' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );
`
);

const modulesOff = process.argv.includes( '--modules-off' );
const config = modulesOff ? 'tests/phpunit.modules-off.xml' : 'tests/phpunit.integration.xml';
const r = spawnSync( join( ROOT, 'tests/vendor/bin/phpunit' ), [ '-c', join( ROOT, config ), ...process.argv.slice( 2 ).filter( ( a ) => a !== '--modules-off' ) ], {
	cwd: ROOT,
	stdio: 'inherit',
	env: {
		...process.env,
		WP_TESTS_DIR: testsDir,
		FLAREO_TESTS_CONFIG: join( home, 'wp-tests-config.php' ),
		FLAREO_TESTS_DB_USER: db.user,
		FLAREO_TESTS_DB_PASSWORD: db.password ?? '',
		FLAREO_TESTS_DB_HOST: db.host || 'localhost',
		FLAREO_TESTS_DB_NAME: db.name,
		...( modulesOff ? { FLAREO_TESTS_MODULES_OFF: 'chatbot' } : {} ),
	},
} );
process.exit( r.status ?? 1 );

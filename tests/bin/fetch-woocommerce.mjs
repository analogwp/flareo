#!/usr/bin/env node
/**
 * Put WooCommerce in tests/.cache/woocommerce for tests/php/woo (the product abilities, PR 4b-2).
 *
 *   node tests/bin/fetch-woocommerce.mjs           The version Flareo is tested with (TESTED below).
 *   node tests/bin/fetch-woocommerce.mjs 10.4.0    Any released version.
 *
 * Skips the download when that version is already there. Test-only: the release zip has no tests/.
 */
import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { ROOT } from './root.mjs';

const TESTED = '11.3.1';
const wanted = process.argv[ 2 ] || TESTED;
if ( ! /^\d+\.\d+\.\d+$/.test( wanted ) ) {
	console.error( `Not a version: ${ wanted }` );
	process.exit( 2 );
}
const cache = join( ROOT, 'tests/.cache' );
const dir = join( cache, 'woocommerce' );
const installed = () => readFileSync( join( dir, 'woocommerce.php' ), 'utf8' ).match( /^\s*\*\s*Version:\s*(\S+)/m )?.[ 1 ];
if ( existsSync( join( dir, 'woocommerce.php' ) ) && existsSync( join( dir, 'vendor/autoload.php' ) ) && installed() === wanted ) {
	console.log( `WooCommerce ${ wanted } is in tests/.cache/woocommerce.` );
	process.exit( 0 );
}
const url = `https://downloads.wordpress.org/plugin/woocommerce.${ wanted }.zip`;
const res = await fetch( url );
if ( ! res.ok ) {
	console.error( `${ url }: HTTP ${ res.status }` );
	process.exit( 1 );
}
mkdirSync( cache, { recursive: true } );
const zip = join( cache, 'woocommerce.zip' );
writeFileSync( zip, Buffer.from( await res.arrayBuffer() ) );
rmSync( dir, { recursive: true, force: true } );
const unzip = spawnSync( 'unzip', [ '-q', zip, '-d', cache ], { stdio: 'inherit' } );
rmSync( zip, { force: true } );
if ( 0 !== unzip.status || ! existsSync( join( dir, 'woocommerce.php' ) ) ) {
	console.error( 'Could not unpack WooCommerce.' );
	process.exit( 1 );
}
console.log( `WooCommerce ${ installed() } is in tests/.cache/woocommerce.` );

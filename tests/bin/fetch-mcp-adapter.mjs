#!/usr/bin/env node
/**
 * Put the WordPress.org MCP Adapter in tests/.cache/mcp-adapter for tests/php/adapter.
 *
 *   node tests/bin/fetch-mcp-adapter.mjs           The version Flareo is tested with (Adapter::TESTED).
 *   node tests/bin/fetch-mcp-adapter.mjs latest    The current release (the weekly workflow).
 *   node tests/bin/fetch-mcp-adapter.mjs 0.8.0     Any released version.
 *
 * Skips the download when that version is already there. Test-only: the release zip has no tests/.
 */
import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { ROOT } from './root.mjs';

const tested = readFileSync( join( ROOT, 'includes/class-mcp-adapter.php' ), 'utf8' ).match( /const TESTED\s*=\s*'([^']+)'/ )?.[ 1 ];
const wanted = process.argv[ 2 ] || tested;
if ( ! wanted || ! /^(latest|\d+\.\d+\.\d+)$/.test( wanted ) ) {
	console.error( `Not a version: ${ wanted }` );
	process.exit( 2 );
}
const cache = join( ROOT, 'tests/.cache' );
const dir = join( cache, 'mcp-adapter' );
const installed = () => readFileSync( join( dir, 'mcp-adapter.php' ), 'utf8' ).match( /^\s*\*\s*Version:\s*(\S+)/m )?.[ 1 ];
// Its own vendor/ too: a copy without it doesn't load (the adapter says its autoloader is missing).
if ( 'latest' !== wanted && existsSync( join( dir, 'mcp-adapter.php' ) ) && existsSync( join( dir, 'vendor/autoload_packages.php' ) ) && installed() === wanted ) {
	console.log( `MCP Adapter ${ wanted } is in tests/.cache/mcp-adapter.` );
	process.exit( 0 );
}
const url = 'latest' === wanted
	? 'https://downloads.wordpress.org/plugin/mcp-adapter.zip'
	: `https://downloads.wordpress.org/plugin/mcp-adapter.${ wanted }.zip`;
const res = await fetch( url );
if ( ! res.ok ) {
	console.error( `${ url }: HTTP ${ res.status }` );
	process.exit( 1 );
}
mkdirSync( cache, { recursive: true } );
const zip = join( cache, 'mcp-adapter.zip' );
writeFileSync( zip, Buffer.from( await res.arrayBuffer() ) );
rmSync( dir, { recursive: true, force: true } );
const unzip = spawnSync( 'unzip', [ '-q', zip, '-d', cache ], { stdio: 'inherit' } );
rmSync( zip, { force: true } );
if ( 0 !== unzip.status || ! existsSync( join( dir, 'mcp-adapter.php' ) ) || ! existsSync( join( dir, 'vendor/autoload_packages.php' ) ) ) {
	console.error( 'Could not unpack the MCP Adapter.' );
	process.exit( 1 );
}
console.log( `MCP Adapter ${ installed() } is in tests/.cache/mcp-adapter (tested with ${ tested }).` );

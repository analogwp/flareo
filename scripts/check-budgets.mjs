#!/usr/bin/env node
/**
 * Byte budgets for the front end (PLAN §10, STAGE-1 A8), checked on the built files:
 *   build/widget/widget.js      loader, on every page with a chat     ≤ 8 KB gzip
 *   build/widget/panel-*.js     panel, lazy, on first open            ≤ 30 KB gzip
 *   build/block/index.js        block editor script (editor only)     ≤ 15 KB gzip, once apps/block exists
 *   build/admin/admin.js        admin app                             ≤ 73,728 B gzip (72 KB: + toast v2, D30; ARCH 2026-12-06, PLAN-MCP D16 "One more raise")
 *   build/admin/admin.css       admin styles (base.css + styles.css)  ≤ 15,104 B gzip (14.75 KB: + D26 logos/picker, budget aside, D27, toast v2, D30; ARCH 2026-12-06, PLAN-MCP D16 "One more raise")
 *   build/admin-skills/skills.js  D36 Skills/Rules lazy chunk         ≤ 8 KB gzip (ARCH 2026-12-07, D36 amendments)
 *   build/admin-skills/skills.css D36 chunk styles                  ≤ 1,536 B gzip (1.5 KB, same)
 * gzip level 9, the same as apps/widget/build.mjs. Exit 1 when a file is over or missing. Writes a Markdown table
 * to $GITHUB_STEP_SUMMARY when CI sets it. Run after `npm run build`.
 */
import { appendFileSync, existsSync, readFileSync, readdirSync } from 'node:fs';
import { gzipSync } from 'node:zlib';
import { join } from 'node:path';
import { ROOT } from '../tests/bin/root.mjs';

const KB = 1024;
const budgets = [
	{ name: 'widget.js (loader)', dir: 'build/widget', match: /^widget\.js$/, gzip: 8 * KB, required: true },
	{ name: 'panel-*.js (panel)', dir: 'build/widget', match: /^panel-[0-9a-f]+\.js$/, gzip: 30 * KB, required: true },
	{ name: 'block index.js (editor)', dir: 'build/block', match: /^index\.js$/, gzip: 15 * KB, required: existsSync( join( ROOT, 'apps/block' ) ) },
	// 1.1 PR 4c: loads on every wp-admin screen while a request waits, and on profiles: keep it tiny.
	{ name: 'core-ui.js (wp-admin)', dir: 'build/admin-core', match: /^core-ui\.js$/, gzip: 2 * KB, required: existsSync( join( ROOT, 'apps/admin/src/core-ui.ts' ) ) },
	// 1.1 D16 (ARCH 2026-12-06): 66,283 B with D24 + D16. Raised for D26 (6 inline logos, ~2.4 KB), the budget aside and
	// Toast v2 + D30 (ARCH 2026-12-06, PLAN-MCP D16 "One more raise"): the last for 1.1; past this, trim. 1.2 splits both per screen.
	{ name: 'admin.js (admin)', dir: 'build/admin', match: /^admin\.js$/, gzip: 72 * KB, required: existsSync( join( ROOT, 'apps/admin' ) ) },
	{ name: 'admin.css (admin)', dir: 'build/admin', match: /^admin\.css$/, gzip: 15104, required: existsSync( join( ROOT, 'apps/admin' ) ) },
	// D36 (ARCH, PLAN-MCP D36 amendments): the lazy Skills/Rules chunk, loaded when Context → Skills or Rules opens.
	{ name: 'skills.js (admin chunk)', dir: 'build/admin-skills', match: /^skills\.js$/, gzip: 8 * KB, required: existsSync( join( ROOT, 'apps/admin/src/skills' ) ) },
	{ name: 'skills.css (admin chunk)', dir: 'build/admin-skills', match: /^skills\.css$/, gzip: 1536, required: existsSync( join( ROOT, 'apps/admin/src/skills' ) ) },
];

const rows = [];
let failed = false;
for ( const b of budgets ) {
	const dir = join( ROOT, b.dir );
	const files = existsSync( dir ) ? readdirSync( dir ).filter( ( f ) => b.match.test( f ) ) : [];
	if ( files.length !== 1 ) {
		if ( b.required ) {
			failed = true;
			rows.push( `| ${ b.name } | ${ files.length ? files.length + ' files' : 'missing' } | | ${ ( b.gzip / KB ).toFixed( 0 ) } KB | FAIL |` );
			console.error( `budget: ${ b.name }: expected 1 file in ${ b.dir }, found ${ files.length }. Run npm run build first.` );
		}
		continue;
	}
	const buf = readFileSync( join( dir, files[ 0 ] ) );
	const gz = gzipSync( buf, { level: 9 } ).length;
	const ok = gz <= b.gzip;
	failed ||= ! ok;
	const line = `${ ok ? 'ok  ' : 'OVER' } ${ b.name.padEnd( 26 ) } ${ ( buf.length / KB ).toFixed( 1 ).padStart( 6 ) } KB raw ${ ( gz / KB ).toFixed( 2 ).padStart( 6 ) } KB gzip (budget ${ ( b.gzip / KB ).toFixed( b.gzip % KB ? 2 : 0 ) } KB)`;
	( ok ? console.log : console.error )( line );
	rows.push( `| ${ b.name } | ${ ( buf.length / KB ).toFixed( 1 ) } KB | ${ ( gz / KB ).toFixed( 2 ) } KB | ${ ( b.gzip / KB ).toFixed( 0 ) } KB | ${ ok ? 'ok' : 'OVER' } |` );
}

if ( process.env.GITHUB_STEP_SUMMARY ) {
	appendFileSync( process.env.GITHUB_STEP_SUMMARY, [ '### Byte budgets', '', '| File | Raw | Gzip | Budget | |', '|---|---|---|---|---|', ...rows, '' ].join( '\n' ) + '\n' );
}
if ( failed ) {
	console.error( 'Byte budget exceeded (PLAN §10). Make the change smaller or move code out of the loader.' );
	process.exit( 1 );
}

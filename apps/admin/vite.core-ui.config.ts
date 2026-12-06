import { defineConfig } from 'vite';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

/**
 * 1.1 PR 4c: core-ui.js, the small script for MCP pieces on wp-admin's own screens (the waiting-requests notice,
 * connected apps on the profile). Plain DOM; wp.apiFetch and wp.i18n come from WordPress. Its own folder, so the
 * admin build's emptyOutDir never removes it.
 */
const root = path.dirname( fileURLToPath( import.meta.url ) );
const pluginRoot = path.resolve( root, '../..' );

export default defineConfig( {
	root,
	publicDir: false,
	build: {
		outDir: path.resolve( pluginRoot, 'build/admin-core' ),
		emptyOutDir: true,
		sourcemap: false,
		lib: {
			entry: path.resolve( root, 'src/core-ui.ts' ),
			name: 'flareoCoreUi',
			formats: [ 'iife' ],
			fileName: () => 'core-ui.js',
		},
	},
} );

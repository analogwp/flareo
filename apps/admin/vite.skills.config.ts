import { defineConfig } from 'vite';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

/**
 * D36: Context → Skills and Rules, a lazy chunk (ARCH: JS ≤ 8 KB gz, CSS ≤ 1.5 KB gz; admin.js stays ≤ 72 KB). An IIFE
 * that admin.js injects when either tab opens (ContextScreen loadChunk). It shares admin.js's UI kit and API helpers
 * through window.FlareoAdminKit (src/kit.ts), so there is one toast stack and nothing is bundled twice. Its own folder,
 * so the admin build's emptyOutDir never removes it.
 */
const root = path.dirname( fileURLToPath( import.meta.url ) );
const pluginRoot = path.resolve( root, '../..' );
// ../ui and ../api come from admin.js at run time.
const KIT = /[\\/]src[\\/](ui|api)(\.tsx?)?$|^\.\.\/(ui|api)$/;

export default defineConfig( {
	root,
	publicDir: false,
	esbuild: { jsx: 'automatic' },
	build: {
		outDir: path.resolve( pluginRoot, 'build/admin-skills' ),
		emptyOutDir: true,
		sourcemap: false,
		cssCodeSplit: false,
		lib: {
			entry: path.resolve( root, 'src/skills/entry.tsx' ),
			name: 'flareoSkills',
			formats: [ 'iife' ],
			fileName: () => 'skills.js',
			cssFileName: 'skills',
		},
		rollupOptions: {
			external: ( id ) => KIT.test( id ) || [ 'react', 'react/jsx-runtime', '@wordpress/api-fetch', '@wordpress/i18n' ].includes( id ),
			output: {
				globals: ( id ) => ( KIT.test( id ) ? 'FlareoAdminKit' : ( { react: 'wp.element', 'react/jsx-runtime': 'ReactJSXRuntime', '@wordpress/api-fetch': 'wp.apiFetch', '@wordpress/i18n': 'wp.i18n' } as Record< string, string > )[ id ] ),
			},
		},
	},
} );

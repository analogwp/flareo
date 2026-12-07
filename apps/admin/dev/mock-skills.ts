// D36 (WPD #129 REST shape): Context → Skills and Rules. Scenarios: ?skills=empty|full (no skills | 100), ?rules=empty|near
// (no rules | 5,496 of 6,000 used), ?srfail=<path> (that write answers 500 once).
const q = new URLSearchParams( location.search );
const fail = ( status: number, code: string, message: string, extra: Record< string, unknown > = {} ) => ( { code, message, data: { status, ...extra } } );
const failed = new Set< string >();

type Skill = { slug: string; name: string; when: string; enabled: boolean; source: 'builtin' | 'custom'; body: string; updated: string };
const bytes = ( s: string ) => new TextEncoder().encode( s ).length;
const B = ( slug: string, name: string, when: string, steps: string ): Skill => ( { slug, name, when, enabled: slug !== 'manage-users-safely', source: 'builtin', body: `# ${ name }\n\n${ steps }`, updated: '2026-12-07' } );
let skills: Skill[] = [
	B( 'write-and-publish-a-post', 'Write and publish a post', 'When asked to write, draft, schedule or publish a blog post or page on this site.', '1. **Check for an existing post first.** Run `flareo/posts-list` with `search`.\n2. **Create it as a draft.** Run `flareo/post-create`.' ),
	B( 'edit-woocommerce-products-in-bulk', 'Edit WooCommerce products in bulk', 'When asked to change prices, stock, sale prices or other fields on many WooCommerce products at once.', '1. **Find the products.** Run `flareo/woo-products-list`.\n2. **Preview first.** Run `flareo/woo-products-bulk-preview`.' ),
	B( 'tidy-up-the-media-library', 'Tidy up the media library', 'When asked to fix alt text, titles or captions on images, or to clean up the media library.', '1. **List what\'s there.** Run `flareo/media-list`.' ),
	B( 'work-with-seo-plugin-fields', 'Work with SEO plugin fields', 'When asked to read or change a post\'s SEO title, meta description or focus keyword.', 'Flareo AI has no SEO abilities of its own. Use the SEO plugin\'s.' ),
	B( 'manage-users-safely', 'Manage users safely', 'When asked to add, change, remove or change the role of a user on this site.', '1. **Find the user.** Run `flareo/users-list`.' ),
	{ slug: 'update-the-opening-hours', name: 'Update the opening hours', when: 'When asked to change our opening hours on the Contact page and in the footer.', enabled: true, source: 'custom', body: '# Update the opening hours\n\n1. **Find both places.** Run `flareo/posts-list`.\n2. Keep the format <b>Mon–Fri</b> 9:00–17:00.\n\n<script>alert(1)</script>', updated: '2026-12-06' },
];
if ( q.get( 'skills' ) === 'empty' ) skills = [];
if ( q.get( 'skills' ) === 'full' ) for ( let i = skills.length; i < 100; i++ ) skills.push( { slug: `custom-${ i }`, name: `Custom skill ${ String( i ).padStart( 3, '0' ) }`, when: 'When asked.', enabled: true, source: 'custom', body: 'Do it.', updated: '2026-12-01' } );

type Rule = { id: number; text: string; enabled: boolean };
let rules: Rule[] = [
	{ id: 11, text: 'Write in plain, friendly English. Short sentences, no jargon.', enabled: true },
	{ id: 12, text: 'Never publish anything without asking me first. Save new content as a draft.', enabled: true },
	{ id: 13, text: 'Use British spelling, and call our customers “members”, not “users”.', enabled: true },
	{ id: 14, text: 'Every post gets one featured image from the media library and alt text on every image.', enabled: true },
	{ id: 15, text: 'During the December sale, mention the code WINTER20 at the end of product posts.', enabled: false },
];
if ( q.get( 'rules' ) === 'empty' ) rules = [];
// ?rules=near: 5,496 of 6,000 used (DSGN's mockup), and rule 5 (off) is too long to turn on.
if ( q.get( 'rules' ) === 'near' ) {
	rules[ 3 ].text = 'a'.repeat( 1000 );
	rules[ 4 ].text = rules[ 4 ].text.padEnd( 600, '.' );
	rules.push( { id: 16, text: 'x'.repeat( 1000 ), enabled: true }, { id: 17, text: 'y'.repeat( 1000 ), enabled: true }, { id: 18, text: 'z'.repeat( 1000 ), enabled: true }, { id: 19, text: 'w'.repeat( 1000 ), enabled: true }, { id: 20, text: 'v'.repeat( 291 ), enabled: true } );
}
let nextRule = 100;

const MAX_TOTAL = 6000;
const total = ( list = rules ) => list.filter( ( r ) => r.enabled ).reduce( ( n, r ) => n + [ ...r.text ].length, 0 );
const pub = ( s: Skill ) => ( { slug: s.slug, name: s.name, when: s.when, enabled: s.enabled, source: s.source, chars: bytes( s.body ), updated: s.updated } );
const full = ( s: Skill ) => ( { ...pub( s ), body: s.body } );
const rulesGet = () => ( { items: rules.map( ( r ) => ( { ...r } ) ), total: total(), max_total: MAX_TOTAL, max_text: 1000 } );
const slugify = ( n: string ) => n.toLowerCase().normalize( 'NFKD' ).replace( /[^a-z0-9]+/g, '-' ).replace( /^-|-$/g, '' ) || 'skill';
const unique = ( base: string ) => {
	let s = base;
	for ( let i = 2; skills.some( ( x ) => x.slug === s ); i++ ) s = `${ base }-${ i }`;
	return s;
};

function checkSkill( b: Record< string, unknown >, self?: Skill ) {
	if ( 'name' in b ) {
		const n = String( b.name ?? '' ).trim();
		if ( ! n ) throw fail( 400, 'bad_value', 'Give this skill a name.', { field: 'name' } );
		if ( [ ...n ].length > 80 ) throw fail( 400, 'too_long', 'A name can be up to 80 characters.', { field: 'name', max: 80 } );
		if ( skills.some( ( x ) => x !== self && x.name.toLowerCase() === n.toLowerCase() ) ) throw fail( 400, 'name_taken', `A skill called “${ n }” already exists. Choose another name.`, { field: 'name' } );
	}
	if ( 'when' in b && ! String( b.when ?? '' ).trim() ) throw fail( 400, 'bad_value', 'Add a “When to use” line, so apps know when to load it.', { field: 'when' } );
	if ( 'body' in b && bytes( String( b.body ) ) > 20480 ) throw fail( 400, 'too_long', 'This skill is over 20 KB. Shorten it or split it into two skills.', { field: 'body', max: 20480 } );
}

/** For GET /admin/settings: Rules and Skills that are on. */
export const contextCounts = () => ( { rules: rules.filter( ( r ) => r.enabled ).length, skills: skills.filter( ( x ) => x.enabled ).length } );

/** Answers a D36 route, or undefined. */
export function skillsRoute( p: string, method: string, body: Record< string, unknown > ): unknown {
	if ( ! /^\/admin\/(skills|rules)/.test( p ) ) return undefined;
	if ( method !== 'GET' && q.get( 'srfail' ) && p === q.get( 'srfail' ) && ! failed.has( p ) ) {
		failed.add( p );
		throw fail( 500, 'internal_server_error', 'There has been a critical error on this website.' );
	}
	if ( p === '/admin/skills' && method === 'GET' ) return { items: skills.map( pub ), max: 100, limits: { name: 80, when: 200, body: 20480 } };
	if ( p === '/admin/skills' && method === 'POST' ) {
		if ( skills.length >= 100 ) throw fail( 400, 'skills_max', 'You have 100 skills, the most a site can have. Delete one to add another.' );
		checkSkill( { name: body.name, when: body.when, body: body.body ?? '' } );
		const s: Skill = { slug: unique( slugify( String( body.name ) ) ), name: String( body.name ).trim(), when: String( body.when ).trim(), body: String( body.body ?? '' ), enabled: body.enabled !== false, source: 'custom', updated: '2026-12-07' };
		skills.push( s );
		return full( s );
	}
	const dup = p.match( /^\/admin\/skills\/([a-z0-9-]+)\/duplicate$/ );
	if ( dup && method === 'POST' ) {
		const src = skills.find( ( x ) => x.slug === dup[ 1 ] );
		if ( ! src ) throw fail( 404, 'not_found', 'No such skill.' );
		if ( src.source !== 'builtin' ) throw fail( 400, 'bad_value', 'Only built-in skills can be duplicated.' );
		let name = `${ src.name } (copy)`;
		for ( let i = 2; skills.some( ( x ) => x.name.toLowerCase() === name.toLowerCase() ); i++ ) name = `${ src.name } (copy ${ i })`;
		const s: Skill = { ...src, slug: unique( slugify( name ) ), name, source: 'custom', enabled: true };
		src.enabled = false;
		skills.push( s );
		return { ...full( s ), turned_off: src.slug };
	}
	const one = p.match( /^\/admin\/skills\/([a-z0-9-]+)$/ );
	if ( one ) {
		const s = skills.find( ( x ) => x.slug === one[ 1 ] );
		if ( ! s ) throw fail( 404, 'not_found', 'No such skill.' );
		if ( method === 'GET' ) return full( s );
		if ( method === 'DELETE' ) {
			if ( s.source === 'builtin' ) throw fail( 400, 'builtin', 'Built-in skills can\'t be changed. Duplicate it to edit.' );
			skills = skills.filter( ( x ) => x !== s );
			return { deleted: s.slug };
		}
		if ( method === 'PUT' ) {
			if ( s.source === 'builtin' && Object.keys( body ).some( ( k ) => k !== 'enabled' ) ) throw fail( 400, 'builtin', 'Built-in skills can\'t be changed. Duplicate it to edit.' );
			checkSkill( body, s );
			for ( const k of [ 'name', 'when', 'body' ] as const ) if ( k in body ) s[ k ] = k === 'body' ? String( body[ k ] ) : String( body[ k ] ).trim();
			if ( 'enabled' in body ) s.enabled = !! body.enabled;
			return full( s );
		}
	}
	if ( p === '/admin/rules' && method === 'GET' ) return rulesGet();
	const over = ( next: Rule[] ) => {
		if ( total( next ) > MAX_TOTAL ) throw fail( 400, 'rules_total', 'Rules that are on can\'t be longer than 6,000 characters in total. Shorten a rule or turn one off.', { total: total( next ), max: MAX_TOTAL } );
	};
	const checkText = ( t: unknown ) => {
		const s = String( t ?? '' ).trim();
		if ( ! s ) throw fail( 400, 'bad_value', 'Write the rule first.', { field: 'text' } );
		if ( [ ...s ].length > 1000 ) throw fail( 400, 'too_long', 'A rule can be up to 1,000 characters.', { field: 'text', max: 1000 } );
		return s;
	};
	if ( p === '/admin/rules' && method === 'POST' ) {
		const r = { id: nextRule++, text: checkText( body.text ), enabled: body.enabled !== false };
		over( [ ...rules, r ] );
		rules.push( r );
		return { ...r, total: total() };
	}
	if ( p === '/admin/rules/order' && method === 'PUT' ) {
		const ids = body.ids as number[];
		if ( ! Array.isArray( ids ) || ids.length !== rules.length || ! rules.every( ( r ) => ids.includes( r.id ) ) ) throw fail( 400, 'bad_value', 'Send every rule id once.' );
		rules = ids.map( ( id ) => rules.find( ( r ) => r.id === id )! );
		return rulesGet();
	}
	const rid = p.match( /^\/admin\/rules\/(\d+)$/ );
	if ( rid ) {
		const r = rules.find( ( x ) => x.id === Number( rid[ 1 ] ) );
		if ( ! r ) throw fail( 404, 'not_found', 'No such rule.' );
		if ( method === 'DELETE' ) {
			rules = rules.filter( ( x ) => x !== r );
			return { deleted: r.id, total: total() };
		}
		if ( method === 'PUT' ) {
			const next = { ...r, ...( 'text' in body ? { text: checkText( body.text ) } : {} ), ...( 'enabled' in body ? { enabled: !! body.enabled } : {} ) };
			over( rules.map( ( x ) => ( x === r ? next : x ) ) );
			Object.assign( r, next );
			return { ...r, total: total() };
		}
	}
	return undefined;
}

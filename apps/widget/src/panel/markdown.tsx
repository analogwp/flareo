// Safe Markdown subset for AI answers: paragraphs, headings (as bold lines), lists,
// bold (** only: _ is common inside words and code), italics (*text* only, never inside a word; 1.0.1), inline code,
// fenced code, links. Output is Preact vnodes whose text is always a text node.
// Nothing here uses innerHTML or dangerouslySetInnerHTML; raw HTML in the answer shows as literal text.
import type { ComponentChildren, VNode } from 'preact';
import type { Source } from '../types';
import { t } from '../i18n';
import { splitCites } from './cite';

/**
 * Only http(s) links, resolved against the page. Anything else (javascript:, data:, mailto:) renders as text.
 * §10b: a backslash, whitespace or control character anywhere, or a username/password, is refused: browsers and
 * PHP disagree on such URLs (`https://evil.com\@site/x` is site to PHP, evil.com to the browser).
 */
export function safeHref(raw: string): string | null {
	const t = raw.trim();
	if (!t || /[\\\s\u0000-\u001f\u007f]/.test(t)) return null;
	try {
		const u = new URL(t, location.href);
		if (u.username || u.password) return null;
		return u.protocol === 'https:' || u.protocol === 'http:' ? u.href : null;
	} catch {
		return null;
	}
}

/** Which links in an answer may be clickable (§10b): those the server listed in `links`, or on the site's own host. */
export interface LinkScope {
	allowed: Set<string>;
	host: string;
}
/** Comparison key: host + path without a trailing slash + query; no fragment (as the server compares). */
export const linkKey = (href: string) => {
	const u = new URL(href);
	return u.host.toLowerCase() + (u.pathname.replace(/\/+$/, '') || '/') + u.search;
};
function scopedHref(raw: string, scope?: LinkScope): string | null {
	const href = safeHref(raw);
	if (!href || !scope) return href;
	const host = new URL(href).host.toLowerCase();
	// The page's own host counts too: site_host comes from home_url(), which can differ (www vs apex).
	return host === scope.host || host === location.host.toLowerCase() || scope.allowed.has(linkKey(href)) ? href : null;
}

// The bare-URL pattern is a strict subset of the server's (`(?:https?://|www\.)[^\s<>()]+`, class-link-filter.php):
// it also stops at brackets, quotes and a backslash, and never ends on punctuation.
/** J1 (JS audit): links from answers and sources send no Referer, no opener, and no ranking credit. */
export const REL = 'noopener noreferrer nofollow';

const INLINE = /(`[^`\n]+`)|(\*\*[^*\n]+\*\*)|(\[([^\]\n]+)\]\(([^)\s]+)\))|(https?:\/\/[^\s<>()\[\]"'\\]+[^\s<>()\[\]"'\\.,;:!?])|(\*[^\s*](?:[^*\n]*[^\s*])?\*)/g;
/** 1.0.1 item 7: a star next to one of these isn't emphasis (a*b*c, 2*3*4, **x** leftovers). */
const IN_WORD = /[\p{L}\p{N}_*]/u;

/** A4: a citation chip. A source with a URL is a link (same tab, like every link here); a knowledge entry is a label. */
export function Cite({ src }: { src: Source }): VNode {
	const href = src.url ? safeHref(src.url) : null;
	// D5: the chip shows the label (1, 2, 3… by first use), never the server's internal n.
	const num = src.label ?? src.n;
	const label = /* translators: 1: source number, 2: page title. */ t('Source %1$s: %2$s', num, src.title || src.url);
	return href ? (
		<a class="flareo-cite" href={href} rel={REL} aria-label={label} title={src.title}>
			{num}
		</a>
	) : (
		<span class="flareo-cite" role="note" aria-label={label} title={src.title}>
			{num}
		</span>
	);
}

/** Plain text with its [n] markers turned into chips (n in `cites`) or dropped; text only without a map. */
export function withCites(text: string, key: string, cites?: Map<number, Source>, streaming = false): ComponentChildren[] {
	if (!cites) return [text];
	return splitCites(text, cites, streaming).map((p, i) => (typeof p === 'string' ? p : <Cite key={`${key}c${i}`} src={p.src} />));
}

/** The streaming text (plain, not yet Markdown): chips outside code only, like the final message (A4: [n] in code
 *  stays literal). An open fence or backtick at the end counts as code until it closes. */
export function streamCites(text: string, cites: Map<number, Source>): ComponentChildren[] {
	const out: ComponentChildren[] = [];
	let last = 0;
	let i = 0;
	for (const m of text.matchAll(/```[\s\S]*?(?:```|$)|`[^`\n]*(?:`|$)/g)) {
		const at = m.index ?? 0;
		if (at > last) out.push(...withCites(text.slice(last, at), `s${i++}`, cites));
		out.push(m[0]);
		last = at + m[0].length;
	}
	if (last < text.length) out.push(...withCites(text.slice(last), `s${i}`, cites, true));
	return out;
}

export function inline(text: string, key = 'i', scope?: LinkScope, cites?: Map<number, Source>): ComponentChildren[] {
	const out: ComponentChildren[] = [];
	let last = 0;
	let n = 0;
	// Code is never touched: an [n] inside `code` stays literal.
	const plain = (s: string) => out.push(...withCites(s, `${key}p${n}`, cites));
	// Its own copy per call: inline() recurses, and exec() keeps its place in lastIndex.
	const re = new RegExp(INLINE);
	for (let m = re.exec(text); m; m = re.exec(text)) {
		const at = m.index;
		// *italic* only between non-word characters (CommonMark's rule for *, simplified): else the star stays text
		// and the scan goes on from the next character, so a later match there is still found.
		if (m[7] && (IN_WORD.test(text.charAt(at - 1)) || IN_WORD.test(text.charAt(at + m[0].length)))) {
			re.lastIndex = at + 1;
			continue;
		}
		if (at > last) plain(text.slice(last, at));
		const k = `${key}${n++}`;
		if (m[1]) out.push(<code key={k}>{m[1].slice(1, -1)}</code>);
		else if (m[2]) out.push(<strong key={k}>{inline(m[2].slice(2, -2), k, scope, cites)}</strong>);
		else if (m[7]) out.push(<em key={k}>{inline(m[7].slice(1, -1), k, scope, cites)}</em>);
		else if (m[3]) {
			const href = scopedHref(m[5], scope);
			out.push(href ? <a key={k} href={href} rel={REL}>{m[4]}</a> : m[4]);
		} else if (m[6]) {
			const href = scopedHref(m[6], scope);
			out.push(href ? <a key={k} href={href} rel={REL}>{m[6]}</a> : m[6]);
		}
		last = at + m[0].length;
	}
	if (last < text.length) plain(text.slice(last));
	return out;
}

type Block =
	| { t: 'p'; lines: string[] }
	| { t: 'h'; text: string }
	| { t: 'code'; text: string }
	| { t: 'ul' | 'ol'; items: string[] };

export function parse(src: string): Block[] {
	const lines = src.replace(/\r\n?/g, '\n').split('\n');
	const blocks: Block[] = [];
	let i = 0;
	while (i < lines.length) {
		const line = lines[i];
		if (/^\s*```/.test(line)) {
			const body: string[] = [];
			i++;
			while (i < lines.length && !/^\s*```/.test(lines[i])) body.push(lines[i++]);
			i++; // closing fence (or end)
			blocks.push({ t: 'code', text: body.join('\n') });
			continue;
		}
		if (!line.trim()) {
			i++;
			continue;
		}
		const h = line.match(/^\s{0,3}#{1,6}\s+(.*)$/);
		if (h) {
			blocks.push({ t: 'h', text: h[1].replace(/\s+#+\s*$/, '') });
			i++;
			continue;
		}
		const listRe = /^\s*([-*+]|\d+[.)])\s+(.*)$/;
		const li = line.match(listRe);
		if (li) {
			const t = /\d/.test(li[1]) ? 'ol' : 'ul';
			const items: string[] = [];
			while (i < lines.length) {
				const m = lines[i].match(listRe);
				if (m && (/\d/.test(m[1]) ? 'ol' : 'ul') === t) {
					items.push(m[2]);
					i++;
				} else if (lines[i].trim() && /^\s{2,}\S/.test(lines[i]) && items.length) {
					items[items.length - 1] += ' ' + lines[i].trim(); // wrapped continuation line
					i++;
				} else break;
			}
			blocks.push({ t, items });
			continue;
		}
		const para: string[] = [];
		while (i < lines.length && lines[i].trim() && !/^\s*```/.test(lines[i]) && !listRe.test(lines[i]) && !/^\s{0,3}#{1,6}\s/.test(lines[i])) {
			para.push(lines[i++].trim());
		}
		blocks.push({ t: 'p', lines: para });
	}
	return blocks;
}

export function Markdown({ text, scope, cites }: { text: string; scope?: LinkScope; cites?: Map<number, Source> }): VNode {
	return (
		<div class="md">
			{parse(text).map((b, i) => {
				const k = 'b' + i;
				switch (b.t) {
					case 'code':
						return (
							<pre key={k} tabIndex={0}>
								<code>{b.text}</code>
							</pre>
						);
					case 'h':
						return (
							<p key={k} class="md-h">
								<strong>{inline(b.text, k, scope, cites)}</strong>
							</p>
						);
					case 'ul':
					case 'ol': {
						const L = b.t;
						return <L key={k}>{b.items.map((it, j) => <li key={j}>{inline(it, `${k}-${j}-`, scope, cites)}</li>)}</L>;
					}
					default:
						return (
							<p key={k}>
								{b.lines.flatMap((l, j) => (j ? [<br key={`${k}br${j}`} />, ...inline(l, `${k}-${j}-`, scope, cites)] : inline(l, `${k}-${j}-`, scope, cites)))}
							</p>
						);
				}
			})}
		</div>
	);
}

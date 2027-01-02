/**
 * Finds, marks and links a phrase in the HTML of a post. Both editors use it.
 *
 * It reads the HTML as a list of tags and texts, so a phrase inside a link, a
 * heading or another highlight is never touched: a link placed there would
 * replace the one that exists, because HTML does not allow a link in a link.
 */
(function () {
	const TOKEN = /<!--[\s\S]*?-->|<\/?[a-z](?:"[^"]*"|'[^']*'|[^'">])*>/gi;
	const IS_HIGHLIGHT = /\sclass\s*=\s*(["'])(?:[^"']*\s)?ilsej-highlight(?:\s[^"']*)?\1/i;
	// No link may be placed inside these.
	const CLOSED = /^(?:a|h[1-6]|script|style|textarea|button|select)$/;
	// Words run on across these tags, and stop at all others.
	const INLINE = /^(?:a|abbr|b|bdi|bdo|cite|code|del|em|font|i|ins|kbd|mark|q|s|small|span|strong|sub|sup|u|var)$/;
	const EMPTY = /^(?:area|br|col|embed|hr|img|input|link|meta|source|track|wbr)$/;
	const SPACE = '(?:\\s|&nbsp;|&#160;)+';

	// These scripts are written without spaces, so a phrase may stand between two letters.
	const NO_SPACES = /[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}\p{Script=Thai}\p{Script=Lao}\p{Script=Khmer}\p{Script=Myanmar}]/u;

	function isWordChar(char) {
		return /[\p{L}\p{N}\p{M}_]/u.test(char) && !NO_SPACES.test(char);
	}

	function firstChar(text) {
		return Array.from(text.slice(0, 2))[0] || '';
	}

	function lastChar(text) {
		return Array.from(text.slice(-2)).pop() || '';
	}

	// The phrase as the HTML writes it: "R&D" is "R&amp;D" there.
	function encode(phrase) {
		return phrase.trim().replace(/&(?!(?:amp|lt|gt);)/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
	}

	function normalize(html) {
		return encode(html.replace(TOKEN, '').replace(new RegExp(SPACE, 'g'), ' ')).toLowerCase();
	}

	/**
	 * Split HTML into tags and texts.
	 *
	 * A text is closed when it is in a link, a heading or a highlight. A tag of a
	 * highlight knows the tag that closes or opens it.
	 */
	function parse(html) {
		const tokens = [];
		const open = [];
		let last = 0;

		function addText(end) {
			if (end > last) {
				tokens.push({ text: html.slice(last, end), closed: open.some(function (tag) { return tag.closed; }) });
			}
		}

		for (const match of html.matchAll(TOKEN)) {
			const tag = match[0];
			addText(match.index);
			last = match.index + tag.length;
			const name = (/^<\/?([a-z][^\s/>]*)/i.exec(tag) || ['', ''])[1].toLowerCase();
			const token = { tag: tag, name: name };
			tokens.push(token);
			if (!name || EMPTY.test(name)) { continue; }
			if (tag.charAt(1) !== '/') {
				token.highlight = ('mark' === name || 'span' === name) && IS_HIGHLIGHT.test(tag);
				// Whether the highlight itself is in a link or a heading.
				token.inside = open.some(function (parent) { return CLOSED.test(parent.name); });
				token.closed = token.highlight || CLOSED.test(name);
				open.push(token);
				continue;
			}
			const at = open.map(function (parent) { return parent.name; }).lastIndexOf(name);
			if (at > -1) {
				token.highlight = open[at].highlight;
				open[at].end = token;
				open.length = at;
			}
		}
		addText(html.length);
		return tokens;
	}

	function join(tokens) {
		return tokens.map(function (token) { return token.tag || token.text; }).join('');
	}

	// The character next to a text, past inline tags. Empty at the edge of a block.
	function neighbor(tokens, index, step) {
		for (let i = index + step; tokens[i]; i += step) {
			if (tokens[i].text) {
				return step > 0 ? firstChar(tokens[i].text) : lastChar(tokens[i].text);
			}
			if (tokens[i].name && !INLINE.test(tokens[i].name)) { return ''; }
		}
		return '';
	}

	/**
	 * Put two tags around the first place where the phrase stands as plain text.
	 *
	 * @return {string|null} The new HTML, or null when there is no such place.
	 */
	function wrap(html, phrase, before, after) {
		const encoded = encode(String(phrase || ''));
		if (!encoded) { return null; }
		const body = encoded.split(/\s+/).map(function (word) {
			return word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
		}).join(SPACE);
		const startsWord = isWordChar(firstChar(encoded));
		const endsWord = isWordChar(lastChar(encoded));
		const isOneWord = /^[\p{L}\p{N}\p{M}_]+$/u.test(encoded);
		const tokens = parse(html);

		for (let i = 0; i < tokens.length; i++) {
			const text = tokens[i].text;
			if (!text || tokens[i].closed) { continue; }
			// An entity counts as one character: "amp" is not a word in "&amp;".
			const search = new RegExp('(' + body + ')|&(?:#\\d+|#x[\\da-f]+|[a-z][a-z\\d]*);', 'giu');
			let match;
			while ((match = search.exec(text))) {
				if (!match[1]) { continue; }
				const end = match.index + match[1].length;
				const left = match.index ? lastChar(text.slice(0, match.index)) : neighbor(tokens, i, -1);
				const right = end < text.length ? firstChar(text.slice(end)) : neighbor(tokens, i, 1);
				if ((startsWord && isWordChar(left)) || (endsWord && isWordChar(right)) || (isOneWord && '-' === right)) {
					search.lastIndex = match.index + 1;
					continue;
				}
				tokens[i].text = text.slice(0, match.index) + before + match[1] + after + text.slice(end);
				return join(tokens);
			}
		}
		return null;
	}

	/**
	 * Replace the highlight around a phrase with two other tags.
	 *
	 * @return {string|null} The new HTML, or null when the phrase has no highlight that may become a link.
	 */
	function replace(html, phrase, before, after) {
		const wanted = normalize(String(phrase || ''));
		const tokens = parse(html);
		for (let i = 0; i < tokens.length; i++) {
			const token = tokens[i];
			if (!token.highlight || !token.end || token.inside) { continue; }
			const content = tokens.slice(i + 1, tokens.indexOf(token.end));
			if (normalize(join(content)) !== wanted || content.some(function (part) { return 'a' === part.name; })) { continue; }
			token.tag = before;
			token.end.tag = after;
			return join(tokens);
		}
		return null;
	}

	/**
	 * Remove every highlight and keep its text.
	 */
	function clear(html) {
		if (html.indexOf('ilsej-highlight') < 0) { return html; }
		return join(parse(html).filter(function (token) { return !token.highlight; }));
	}

	window.ilsejHighlight = { wrap: wrap, replace: replace, clear: clear };
})();

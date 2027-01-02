/**
 * Tests for assets/js/ilsej-highlight.js. Run: npm test
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const window = {};
vm.runInNewContext(readFileSync(new URL('../../assets/js/ilsej-highlight.js', import.meta.url), 'utf8'), { window });
const { wrap, replace, clear } = window.ilsejHighlight;

const mark = (html, phrase) => wrap(html, phrase, '<mark class="ilsej-highlight">', '</mark>');
const link = (html, phrase) => wrap(html, phrase, '<a href="new">', '</a>');

test('a phrase inside a link is passed over for the next plain one', () => {
	assert.equal(
		link('Read <a href="old">proof of stake</a> first. Then proof of stake again.', 'proof of stake'),
		'Read <a href="old">proof of stake</a> first. Then <a href="new">proof of stake</a> again.'
	);
});

test('a phrase that stands only in a link, a heading or a highlight is not found', () => {
	assert.equal(link('<a href="old">about <strong>proof of stake</strong></a>', 'proof of stake'), null);
	assert.equal(link('<h2 class="x">Proof of stake</h2>', 'proof of stake'), null);
	assert.equal(mark('<mark class="ilsej-highlight">proof of stake</mark>', 'stake'), null);
});

test('text after a link or a heading is open again', () => {
	assert.equal(link('<h2>Bots</h2><p>Bots talk.</p>', 'bots'), '<h2>Bots</h2><p><a href="new">Bots</a> talk.</p>');
	assert.equal(link('<a href="old">x</a> <strong>bots</strong>', 'bots'), '<a href="old">x</a> <strong><a href="new">bots</a></strong>');
});

test('only whole words match', () => {
	assert.equal(mark('proof of stakeholders', 'proof of stake'), null);
	assert.equal(mark('robots and bot-like', 'bot'), null);
	assert.equal(mark('<strong>bit</strong>coin', 'bit'), null);
	assert.equal(mark('caf\u00e9s', 'caf'), null);
});

test('a phrase is found after a bracket or a quotation mark and with an ampersand', () => {
	assert.equal(link('(proof of stake)', 'proof of stake'), '(<a href="new">proof of stake</a>)');
	assert.equal(link('"cold wallets"', 'cold wallets'), '"<a href="new">cold wallets</a>"');
	assert.equal(link('big R&amp;D budgets', 'R&D budgets'), 'big <a href="new">R&amp;D budgets</a>');
	assert.equal(link('proof&nbsp;of stake', 'proof of stake'), '<a href="new">proof&nbsp;of stake</a>');
});

test('nothing in a tag, a comment or an entity matches', () => {
	assert.equal(mark('<img alt="a > bots"><!-- bots -->', 'bots'), null);
	assert.equal(mark('this &amp; that', 'amp'), null);
});

test('scripts without spaces match between letters', () => {
	assert.equal(link('暗号資産の取引', '暗号資産'), '<a href="new">暗号資産</a>の取引');
});

test('a highlight becomes a link, and only the one of that phrase', () => {
	const html = '<mark class="ilsej-highlight" data-x="1">proof of stake</mark> and <mark class="ilsej-highlight">stake</mark>';
	assert.equal(
		replace(html, 'Stake', '<a href="new">', '</a>'),
		'<mark class="ilsej-highlight" data-x="1">proof of stake</mark> and <a href="new">stake</a>'
	);
});

test('a highlight in a link never becomes a link', () => {
	assert.equal(replace('<a href="old"><mark class="ilsej-highlight">stake</mark></a>', 'stake', '<a href="new">', '</a>'), null);
});

test('clear removes every highlight and nothing else', () => {
	assert.equal(
		clear('<p><span class="ilsej-highlight" style="background-color: yellow;">a <span style="color:red">b</span>\nc</span> <span class="x">d</span> <mark>e</mark></p>'),
		'<p>a <span style="color:red">b</span>\nc <span class="x">d</span> <mark>e</mark></p>'
	);
	assert.equal(clear('no highlight'), 'no highlight');
});

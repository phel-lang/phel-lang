import assert from 'node:assert/strict';
import fs from 'node:fs';
import { test } from 'node:test';

import { cardHtml, escapeHtml, highlight, problemsOf } from './cards.mjs';

const example = JSON.parse(fs.readFileSync(new URL('./example-1.1.0.json', import.meta.url), 'utf8'));
const withoutColors = (html) => html.split(/<span style="color:#[0-9a-f]{6}">|<\/span>/).join('');

test('the example has no problem, and every card of it can be drawn', () => {
    assert.deepEqual(problemsOf(example), []);
    for (const { card } of example.posts) cardHtml(card, example.version);
});

test('coloring changes no text', () => {
    const code = '(str/join "a \\";\\" b" [vec-3 nil? 1.5]) ; => "1,2" & <b>';
    assert.equal(withoutColors(highlight(code)), escapeHtml(code));
});

test('a name is marked anywhere, also in a string and in a comment', () => {
    assert.equal(withoutColors(highlight('(->«A» "«A»") ; «A»')), '(-&gt;<mark>A</mark> &quot;<mark>A</mark>&quot;) ; <mark>A</mark>');
});

test('bars keep the ratio of their values', () => {
    const group = { title: 't', unit: 's', old: { label: '1', value: 5 }, new: { label: '2', value: 10 } };
    const widths = [...cardHtml({ kind: 'bars', groups: [group] }, '1').matchAll(/width:(\d+)px"/g)].map(([, width]) => width);
    assert.deepEqual(widths, ['400', '800']);
});

test('an unknown kind of card is named', () => {
    assert.throws(() => cardHtml({ kind: 'pie' }, '1.1'), /Unknown kind of card: pie/);
});

test('a post is measured as X does, and a card needs an alt text', () => {
    const posts = [
        { text: 'x'.repeat(281) },
        { text: '\u2192'.repeat(141) },
        { text: `${'x'.repeat(250)} https://example.com/${'y'.repeat(100)}` },
        { text: 'ok', card: { kind: 'code', code: 'x' } },
    ];
    assert.deepEqual(problemsOf({ posts }), [
        'post 1 has 281 characters, 280 fit',
        'post 2 has 282 characters, 280 fit',
        'the card of post 4 has no alt text',
    ]);
});

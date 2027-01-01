import assert from 'node:assert/strict';
import fs from 'node:fs';
import { test } from 'node:test';

import { cardHtml, fontSize, highlight, lengthOnX, problemsOf } from './cards.mjs';

const example = JSON.parse(fs.readFileSync(new URL('./example-1.1.0.json', import.meta.url), 'utf8'));
const textOf = (html) => html.replace(/<style>.*<\/style>/s, '').replace(/<[^>]*>/g, '');

test('the example has no problem and every card of it can be drawn', () => {
    assert.deepEqual(problemsOf(example), []);
    for (const { card } of example.posts) {
        assert.match(cardHtml(card, example.version), /Phel 1\.1/);
    }
});

test('a highlighted code keeps its text', () => {
    const code = '(defrecord Point [x y]\n  \\Stringable) ; => "1,2" & <b>';
    const plain = textOf(highlight(code)).replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&amp;/g, '&');
    assert.equal(plain, code);
});

test('a marked name loses its marks', () => {
    assert.equal(highlight('«Point»'), '<mark>Point</mark>');
});

test('text from the description cannot become HTML', () => {
    const html = cardHtml({ kind: 'terminal', lines: ['$ <script>x</script>'] }, '1.1');
    assert.doesNotMatch(html, /<script>/);
});

test('a long line gets a smaller font', () => {
    const room = { width: 1000, height: 600, max: 50 };
    assert.equal(fontSize('short', room), 50);
    assert.ok(fontSize('x'.repeat(80), room) < 25);
});

test('the longer bar is the larger value, also when the new one is', () => {
    const group = { title: 't', unit: 's', old: { label: '1', value: 5 }, new: { label: '2', value: 10 } };
    const widths = [...cardHtml({ kind: 'bars', groups: [group] }, '1').matchAll(/width:(\d+)px"/g)].map(([, width]) => Number(width));
    assert.deepEqual(widths, [400, 800]);
});

test('an unknown kind is named', () => {
    assert.throws(() => cardHtml({ kind: 'pie' }, '1.1'), /Unknown kind of card: pie/);
});

test('a long post, a long dash and a card without alt text are reported', () => {
    const problems = problemsOf({
        posts: [
            { text: 'x'.repeat(281) },
            { text: 'a \u2014 b' },
            { text: 'ok', card: { kind: 'code', code: 'x' } },
            { text: `${'x'.repeat(250)} https://example.com/${'y'.repeat(100)}` },
        ],
    });
    assert.deepEqual(problems, [
        'post 1 has 281 characters, 280 fit',
        'post 2 has a long dash',
        'the card of post 3 has no alt text',
    ]);
});

test('a name keeps one color, whatever it holds', () => {
    for (const name of ['vec-3', 'x-true', 'true-ish', 'nil?', 'a.b/c']) {
        assert.equal(highlight(name), name);
    }
    assert.equal(highlight('1.5'), '<span style="color:#fca5a5">1.5</span>');
    assert.match(highlight('(str/join x)'), />str\/join</);
    assert.match(highlight(':a/b'), />:a\/b</);
});

test('a string with quotes and a semicolon stays one string', () => {
    assert.match(highlight('(str "say \\";\\" now" (f))'), />&quot;say \\&quot;;\\&quot; now&quot;</);
});

test('a name is marked in a string and in a comment, too', () => {
    assert.match(highlight('"«Point»" ; «Point»'), /<mark>Point<\/mark>.*<mark>Point<\/mark>/);
});

test('a length is counted as X does', () => {
    assert.equal(lengthOnX('界'.repeat(10)), 20);
    assert.equal(lengthOnX('a → b'), 6);
    assert.equal(lengthOnX('see phel-lang.org now'), 31);
    assert.equal(lengthOnX('phel.phar'), 9);
});

test('a file of another shape and a label that does not fit are reported', () => {
    assert.deepEqual(problemsOf({ tweets: [] }), ['the file has no "posts"']);
    const group = { title: 't', unit: 'requests per second', old: { label: '1', value: 1200.5 }, new: { label: '2', value: 0 } };
    assert.equal(problemsOf({ posts: [{ text: 'x', card: { kind: 'bars', alt: 'x', groups: [group] } }] }).length, 2);
});

test('two bars of zero have a width', () => {
    const group = { title: 't', unit: 's', old: { label: '1', value: 0 }, new: { label: '2', value: 0 } };
    assert.doesNotMatch(cardHtml({ kind: 'bars', groups: [group] }, '1'), /NaN/);
});

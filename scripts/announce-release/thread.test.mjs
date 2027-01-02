import { describe, it } from 'node:test';
import assert from 'node:assert/strict';

import { MAX_POST_LENGTH, buildThread, lengthOnX } from './thread.mjs';

const releaseUrl = 'https://github.com/phel-lang/phel-lang/releases/tag/v1.2.3';
const threadOf = (sections) => buildThread({ version: '1.2.3', sections, releaseUrl });

describe('buildThread', () => {
    it('gives the release, one post for each highlight and how to update', () => {
        assert.deepEqual(threadOf({ Highlights: ['First.', 'Second.'], Added: ['left out (#1)'] }), [
            'Phel 1.2.3 is out.',
            'First.',
            'Second.',
            `To update:\n\ncomposer require phel-lang/phel-lang:^1.2.3\n\nRelease notes: ${releaseUrl}`,
        ]);
    });

    it('gives one post for a release without highlights', () => {
        assert.deepEqual(threadOf({ Fixed: ['a fix (#1)'] }), [`Phel 1.2.3 is out.\n\n${releaseUrl}`]);
    });

    it('has at most ten posts', () => {
        assert.equal(threadOf({ Highlights: Array(20).fill('One.') }).length, 10);
    });

    it('cuts a highlight that does not fit, also when it has wide characters', () => {
        for (const long of ['x'.repeat(400), '\u{1F680}'.repeat(200)]) {
            const post = threadOf({ Highlights: [long] })[1];
            assert.ok(lengthOnX(post) <= MAX_POST_LENGTH && lengthOnX(post) > MAX_POST_LENGTH - 2);
            assert.match(post, /\.\.\.$/);
        }
    });

    it('writes links, bold text and code as plain text', () => {
        assert.equal(threadOf({ Highlights: ['**BREAKING**: See [the guide](https://x) and `for`.'] })[1], 'BREAKING: See the guide and for.');
    });
});

describe('lengthOnX', () => {
    it('counts a link as 23', () => {
        assert.equal(lengthOnX(`a ${releaseUrl}`), 25);
    });
});

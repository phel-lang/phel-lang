#!/usr/bin/env node
/**
 * Draws the images of a release thread and checks its posts.
 *
 *     node scripts/make-cards.mjs cards.json out/
 *
 * `cards.json` holds `version` and `posts`, each with a `text` and a `card`.
 * Example: scripts/announce-release/example-1.1.0.json. Needs Chrome: set
 * CHROME to its binary when it is not found.
 */

import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import process from 'node:process';

import { cardHtml, problemsOf } from './announce-release/cards.mjs';

const BROWSERS = [
    process.env.CHROME,
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium',
];

const [source, target] = process.argv.slice(2);
if (!source || !target) {
    console.error('Usage: node scripts/make-cards.mjs <cards.json> <directory>');
    process.exit(2);
}

const thread = JSON.parse(fs.readFileSync(source, 'utf8'));
const problems = problemsOf(thread);
if (problems.length > 0) {
    console.error(problems.join('\n'));
    process.exit(1);
}

const browser = BROWSERS.find((file) => file && fs.existsSync(file));
if (!browser) {
    console.error('No Chrome found. Set CHROME to its binary.');
    process.exit(1);
}

// With a handler, a stop ends Chrome first and then reaches `finally`.
for (const signal of ['SIGINT', 'SIGTERM']) process.on(signal, () => process.exit(1));

fs.mkdirSync(target, { recursive: true });
const work = fs.mkdtempSync(path.join(os.tmpdir(), 'phel-cards-'));
try {
    thread.posts.forEach(({ card }, index) => {
        if (!card) return;
        const page = path.join(work, `${index}.html`);
        const image = path.resolve(target, `${String(index + 1).padStart(2, '0')}-${card.kind}.png`);
        fs.rmSync(image, { force: true });
        fs.writeFileSync(page, cardHtml(card, thread.version));
        execFileSync(
            browser,
            ['--headless=new', '--disable-gpu', '--hide-scrollbars', `--user-data-dir=${path.join(work, 'profile')}`, '--window-size=1600,900', `--screenshot=${image}`, `file://${page}`],
            { stdio: 'ignore', timeout: 30000 },
        );
        if (!fs.existsSync(image)) throw new Error(`Chrome did not write ${image}`);
        console.log(image);
    });
} catch (error) {
    console.error(error.message.split('\n')[0]);
    process.exitCode = 1;
} finally {
    fs.rmSync(work, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
}

/**
 * Turns the description of a card into the HTML page that `make-cards.mjs`
 * photographs. Kinds: bars, table, code, rename, terminal, notes.
 */

const LOGO =
    '<svg height="56" viewBox="0 0 200.3 167.7" fill="none" stroke="#fff" stroke-width="3">' +
    '<path d="M6 66l95 96h36V93l-36-74H42L6 56v106h36l24-35"/>' +
    '<path d="M137 93l58-3-12-58-32-26h-34l-16 13-23 9-12 22 46 52z"/>' +
    '<path d="M195 90l-12 57h-13l-2-56m2 56l-13-11h12"/></svg>';

const CSS = `*{margin:0;box-sizing:border-box}
body{width:1600px;height:900px;background:#512da8;display:flex;align-items:center;justify-content:center;position:relative;padding-bottom:70px;font-family:"SF Mono",Menlo,"DejaVu Sans Mono",monospace;color:#e2e8f0}
.card{background:#12151c;border-radius:28px;padding:52px 72px;width:1400px}
pre{font:inherit;font-weight:500;line-height:1.5}
mark{background:#fbbf24;color:#12151c;border-radius:8px;padding:0 6px;margin:0 -6px}mark *{color:inherit!important}
footer{position:absolute;right:56px;bottom:34px;display:flex;align-items:center;gap:16px;font-weight:600;font-size:28px;color:#fff}
h2{font-size:38px;font-weight:600;margin-bottom:26px}
.group+.group{margin-top:54px}
.row{display:flex;align-items:center;gap:28px;height:78px;font-size:38px}
.row b{width:80px;font-weight:500;color:#94a3b8}.row i{flex-shrink:0;height:54px;border-radius:10px;background:#475569}
.new b{color:#fff}.new i{background:#7ee2b8}.new span{color:#7ee2b8;font-weight:600}
.prompt{color:#c4b5fd}.good{color:#7ee2b8}.dim{color:#94a3b8}.bad{color:#fca5a5}
table{width:100%;border-collapse:collapse;font-size:46px}
td,th{padding:22px 0;text-align:right;font-weight:600}th{color:#94a3b8;font-size:34px;font-weight:500}
td:first-child,th:first-child{text-align:left;font-weight:500}th+th{width:220px}tr+tr td{border-top:2px solid #262c36}
.two{display:flex;gap:48px}.two .card{width:690px;padding:44px 48px}.two h2{color:#94a3b8;font-size:30px;margin-bottom:20px}
.note{font-size:40px;line-height:1.5}.note+.note{margin-top:44px;padding-top:44px;border-top:2px solid #262c36}
.note small{font-size:32px;color:#94a3b8;display:block}.tag{background:#1f3b33;color:#7ee2b8;border-radius:10px;padding:4px 18px;font-size:30px;margin-left:20px}`;

const COLORS = {
    comment: '#94a3b8',
    string: '#7ee2b8',
    keyword: '#fbbf24',
    number: '#fca5a5',
    form: '#c4b5fd',
    php: '#f9a8d4',
    call: '#67e8f9',
    bracket: '#94a3b8',
};

const NAME = '[^\\s()\\[\\]{}"«»;]';

const TOKEN = new RegExp(
    [
        '(?<comment>;.*)',
        '(?<string>"(?:\\\\.|[^"\\\\])*")',
        `(?<keyword>\\^?::?[\\w*]${NAME}*)`,
        `(?<php>php/${NAME}+|\\\\[A-Z]\\w*)`,
        `(?<number>-?\\d[\\d._/]*(?!${NAME})|(?:nil|true|false)(?!${NAME}))`,
        `(?<form>(?<=\\()(?:ns|def|defn|defmacro|defrecord|defstruct|defprotocol|let|for|if|when|fn|loop)(?!${NAME}))`,
        `(?<call>(?<=\\()${NAME}+)`,
        `(?<name>${NAME}+)`,
        '(?<bracket>[()\\[\\]{}])',
    ].join('|'),
    'g',
);

const BAR_WIDTH = 800;
const LABEL_LENGTH = 13;

export function escapeHtml(text) {
    return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

/** Colors Phel code. `«name»` marks a name, also in a string or a comment. */
export function highlight(code) {
    let html = '';
    let end = 0;
    for (const match of code.matchAll(TOKEN)) {
        html += escapeHtml(code.slice(end, match.index));
        const [kind, text] = Object.entries(match.groups).find(([, value]) => value !== undefined);
        html += COLORS[kind] ? `<span style="color:${COLORS[kind]}">${escapeHtml(text)}</span>` : escapeHtml(text);
        end = match.index + text.length;
    }
    return (html + escapeHtml(code.slice(end))).replaceAll('«', '<mark>').replaceAll('»', '</mark>');
}

/** The largest size, up to `max`, at which every line fits in `width` and `height` pixels. */
export function fontSize(text, { width, height, max }) {
    const lines = text.replace(/[«»]/g, '').split('\n');
    const longest = Math.max(...lines.map((line) => line.length));
    return Math.floor(Math.min(max, width / (longest * 0.602), height / (lines.length * 1.5)));
}

const pre = (html, text, room) => `<pre style="font-size:${fontSize(text, room)}px">${html}</pre>`;

const KINDS = {
    bars({ groups }) {
        return groups
            .map(({ title, unit, old, new: now }) => {
                const most = Math.max(old.value, now.value) || 1;
                const row = (kind, { label, value }) =>
                    `<div class="row ${kind}"><b>${escapeHtml(label)}</b>` +
                    `<i style="width:${Math.round((BAR_WIDTH * value) / most)}px"></i><span>${escapeHtml(value)} ${escapeHtml(unit)}</span></div>`;
                return `<div class="group"><h2>${escapeHtml(title)}</h2>${row('', old)}${row('new', now)}</div>`;
            })
            .join('');
    },
    table({ title, columns, rows }) {
        const head = ['', ...columns].map((name) => `<th>${escapeHtml(name)}</th>`).join('');
        const body = rows
            .map(([code, old, now]) => `<tr><td>${highlight(code)}</td><td class="bad">${escapeHtml(old)}</td><td class="good">${escapeHtml(now)}</td></tr>`)
            .join('');
        return `<h2>${escapeHtml(title)}</h2><table><tr>${head}</tr>${body}</table>`;
    },
    code({ code }) {
        return pre(highlight(code), code, { width: 1240, height: 640, max: 56 });
    },
    terminal({ lines }) {
        const html = lines
            .map((line) => {
                if (line.startsWith('$ ')) return `<span class="prompt">$</span> ${escapeHtml(line.slice(2))}`;
                if (line.startsWith('+ ')) return `<span class="good">${escapeHtml(line.slice(2))}</span>`;
                if (line.startsWith('- ')) return `<span class="dim">${escapeHtml(line.slice(2))}</span>`;
                return escapeHtml(line);
            })
            .join('\n');
        return pre(html, lines.join('\n'), { width: 1240, height: 640, max: 38 });
    },
    notes({ notes }) {
        return notes
            .map(({ title, tag, lines }) => `<div class="note">${escapeHtml(title)}<span class="tag">${escapeHtml(tag)}</span>${lines.map((line) => `<small>${escapeHtml(line)}</small>`).join('')}</div>`)
            .join('');
    },
};

function rename({ code, from, to }) {
    return ['from', 'to']
        .map((side) => {
            const name = side === 'from' ? from : to;
            const text = code.replaceAll('{name}', `«${name}»`);
            const title = side === 'from' ? `Rename ${from} ...` : `... to ${to}`;
            return `<div class="card"><h2>${escapeHtml(title)}</h2>${pre(highlight(text), text, { width: 580, height: 560, max: 37 })}</div>`;
        })
        .join('');
}

export function cardHtml(card, version) {
    let body;
    if (card.kind === 'rename') {
        body = `<div class="two">${rename(card)}</div>`;
    } else if (Object.hasOwn(KINDS, card.kind)) {
        body = `<div class="card">${KINDS[card.kind](card)}</div>`;
    } else {
        throw new Error(`Unknown kind of card: ${card.kind}. Use ${[...Object.keys(KINDS), 'rename'].join(', ')}.`);
    }
    return `<!doctype html><meta charset="utf-8"><style>${CSS}</style>${body}<footer>${LOGO}Phel ${escapeHtml(version)}</footer>`;
}

const LINK = /https?:\/\/\S+|(?<![\w@/.-])(?:[\w-]+\.)+(?:com|dev|es|io|net|org)(?![\w.-]*\w)(?:\/\S*)?/g;
const LIGHT = [[0, 4351], [8192, 8205], [8208, 8223], [8242, 8247]];

/** The length as X counts it: 23 for a link, 2 for a character such as an emoji or an arrow. */
export function lengthOnX(text) {
    return [...text.replace(LINK, 'x'.repeat(23))]
        .map((character) => character.codePointAt(0))
        .reduce((sum, code) => sum + (LIGHT.some(([from, to]) => code >= from && code <= to) ? 1 : 2), 0);
}

/** What is wrong with a thread before anybody posts it. */
export function problemsOf({ posts }) {
    if (!Array.isArray(posts)) return ['the file has no "posts"'];

    return posts.flatMap(({ text, card }, index) => {
        const length = lengthOnX(text);
        const found = [];
        if (length > 280) found.push(`post ${index + 1} has ${length} characters, 280 fit`);
        if (/[–—]/.test(text)) found.push(`post ${index + 1} has a long dash`);
        if (card && !card.alt) found.push(`the card of post ${index + 1} has no alt text`);
        for (const { unit, old, new: now } of card?.groups ?? []) {
            for (const { value } of [old, now]) {
                if (!(Number.isFinite(value) && value >= 0)) found.push(`the card of post ${index + 1} has a bar without a number`);
                else if (`${value} ${unit}`.length > LABEL_LENGTH) found.push(`"${value} ${unit}" on the card of post ${index + 1} is too long for its bar`);
            }
        }
        return found;
    });
}

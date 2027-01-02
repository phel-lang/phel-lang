/** Builds the posts of a release from its CHANGELOG sections. */

export const MAX_POST_LENGTH = 280;
const MAX_HIGHLIGHTS = 8;

// X counts a link as 23, and a character outside these ranges, such as an emoji, as 2.
const WIDE = /[^\u0000-\u10ff\u2000-\u200d\u2010-\u201f\u2032-\u2037]/gu;
export const lengthOnX = (text) => text.replace(/https?:\/\/\S+/g, 'x'.repeat(23)).replace(WIDE, 'xx').length;

function postFrom(highlight) {
    const text = highlight.replace(/\[([^\]]+)\]\([^)]+\)/g, '$1').replace(/\*\*([^*]+)\*\*/g, '$1').replaceAll('`', '');
    if (lengthOnX(text) <= MAX_POST_LENGTH) return text;
    const characters = [...text];
    while (lengthOnX(`${characters.join('')}...`) > MAX_POST_LENGTH) characters.pop();
    return `${characters.join('')}...`;
}

/** The release, its highlights and how to update; only the release when it has no highlights. */
export function buildThread({ version, sections, releaseUrl }) {
    const intro = `Phel ${version} is out.`;
    const highlights = sections.Highlights ?? [];
    if (highlights.length === 0) return [`${intro}\n\n${releaseUrl}`];

    return [
        intro,
        ...highlights.slice(0, MAX_HIGHLIGHTS).map(postFrom),
        `To update:\n\ncomposer require phel-lang/phel-lang:^${version}\n\nRelease notes: ${releaseUrl}`,
    ];
}

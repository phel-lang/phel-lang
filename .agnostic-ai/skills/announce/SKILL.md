---
description: Write the thread for a release or other Phel news for X and similar sites, with one image per post. Use when asked to announce, post or share a release.
argument-hint: "[version or topic]"
---

# Announce

Model: `scripts/announce-release/example-1.1.0.json`, the thread for 1.1.0. The draft that `announce-release.yml` attaches to its run lists every changelog entry: use it to miss nothing, not as the thread.

## 1. Choose

Read `### Highlights` and the rest of the version's section in `CHANGELOG.md`. Pick what a user notices: speed with numbers, new syntax, wrong results fixed, tools. At most ten posts, one idea each: first the release, last how to update. Leave out what needs a paragraph to explain.

## 2. Check every claim

Run each example with `phel.phar` of the release before and of this one, each with its own `PHEL_DIR`. Put only what you saw in a post or an image: real output, real counts, numbers from the changelog. When a claim cannot be reproduced, change it to one that can. File an issue for each fault you find and keep it out of the thread. A security fault goes to the user only, per `.github/SECURITY.md`.

## 3. Write

- Plain words and short sentences. Say who does what: "We fixed", "You can write".
- No hype, no "in this thread", no closing call, no emoji, no long dash.
- At most 280 characters; a link counts as 23, an emoji or an arrow as 2.
- Commands that people copy stay in the text, also when the image shows them.

## 4. Draw

One card per post, in the kind that shows the point:

| Kind | For |
|---|---|
| `bars` | a number before and after |
| `table` | counts or results in two versions |
| `code` | new syntax, with its result as `; =>` |
| `rename` | the same code before and after |
| `terminal` | a command and what it prints: `$ ` command, `+ ` good output, `- ` other output |
| `notes` | a few facts, such as advisories |

Write `cards.json` outside the repository, in the shape of the example, then:

```bash
node scripts/make-cards.mjs cards.json <directory>
```

It stops on a long post, a long dash or a card without `alt`. Look at every image. `alt` says what the image shows, with the code or the numbers.

## 5. Post

Show the user the whole text and the images, and wait for a clear yes. Praise for a draft is not a yes, and a changed draft needs a new one. Without a yes, or without a browser, hand over the text, the images and the `alt` texts.

In the browser:

- Post as `@phel_lang`. It is a delegated account: choose it in the account menu, then open the composer without loading a page, because a reload goes back to the personal account. Check "You're posting for @phel_lang".
- Address buttons and fields by reference, not by position: the window changes its size. Before typing, see that the cursor is in the field.
- Upload through the file input, then set the description of each image.
- Read the thread from top to bottom before "Post all", and open it afterwards.

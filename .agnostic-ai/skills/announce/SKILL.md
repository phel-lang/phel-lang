---
description: Write the thread for a release or other Phel news for X and similar sites, with one image per post. Use when asked to announce, post or share a release.
argument-hint: "[version or topic]"
---

# Announce

Model: `scripts/announce-release/example-1.1.0.json`, the thread for 1.1.0.

1. **Choose** from the version's section in `CHANGELOG.md` what a user notices. At most ten posts, one idea each: first the release, last how to update.
2. **Check every claim.** Run each example with `phel.phar` of the release before and of this one, each with its own `PHEL_DIR`. Use only what you saw and numbers from the changelog. File an issue for a fault you find; a security fault goes to the user only.
3. **Write** plain, short sentences that say who does what. No hype, emoji, long dash, "in this thread" or closing call. Keep commands that people copy in the text.
4. **Draw.** Write `cards.json` outside the repository, in the shape of the example, and run `node scripts/make-cards.mjs cards.json <directory>`. Look at every image.

   | Kind | For |
   |---|---|
   | `bars` | a number before and after |
   | `table` | results in two versions |
   | `code` | new syntax, with its result as `; =>` |
   | `rename` | the same code with another name |
   | `terminal` | a command (`$ `) and its output (`+ ` good, `- ` other) |
   | `notes` | a few facts, such as advisories |

5. **Ask.** Show the whole text and the images, and wait for a clear yes to post. Praise is not a yes.
6. **Post** in the browser as `@phel_lang`, a delegated account: pick it in the account menu and open the composer without loading a page, or X goes back to the personal account. Use element references, because the window changes its size. Set the `alt` text of each image, read the thread once more, post, and open it.

Without a browser, hand over the text, the images and the `alt` texts.

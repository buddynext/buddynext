# Reaction emoji assets

Vendored emoji SVGs used by `templates/parts/post-reaction-summary.php` and
every other surface that shows the 6 canonical BuddyNext reaction types.
Since 1.3.1 those six are Google's Noto Emoji (Apache 2.0, see `NOTICE`); the
rest of this folder is Microsoft Fluent Emoji.

## Source

The six built-in reactions: [googlefonts/noto-emoji](https://github.com/googlefonts/noto-emoji)
`2D/svg`, Apache License 2.0, Copyright 2013 Google, Inc. The files are the
upstream files unmodified; `NOTICE` has the licence text and a SHA-256 for each.

| BuddyNext reaction slug | Noto file |
| --- | --- |
| `like`  | `emoji_u1f44d.svg` (thumbs up) |
| `love`  | `emoji_u2764.svg` (red heart) |
| `haha`  | `emoji_u1f602.svg` (face with tears of joy) |
| `wow`   | `emoji_u1f632.svg` (astonished face) |
| `sad`   | `emoji_u1f62d.svg` (loudly crying face) |
| `angry` | `emoji_u1f620.svg` (angry face) |

The extra emoji below (celebrate, fire, rocket ...) stay Microsoft Fluent Emoji
([microsoft/fluentui-emoji](https://github.com/microsoft/fluentui-emoji), MIT code,
CC BY 4.0 assets).

These six match `ReactionService::REACTION_TYPES`.

## Why not native Unicode emoji

Native emoji characters render with whatever the OS font ships (Apple
Color Emoji on macOS / iOS, Segoe UI Emoji on Windows, Noto on
Android / Linux). The same reaction therefore looks visually different
on different platforms. Microsoft Fluent SVGs render identically
everywhere because we ship the asset.

## Adding a new reaction type

If Pro adds a reaction type via the `buddynext_reaction_types` filter:

1. Pick the matching emoji from the Fluent gallery at
   <https://github.com/microsoft/fluentui-emoji/tree/main/assets>.
2. Drop the Flat variant SVG into this directory, renamed to match the
   reaction slug (e.g. `celebrate.svg`).
3. The helper resolves the slug → file automatically. No code change.

## Custom-reaction picker set

The additional emoji in this folder (fire, rocket, clap, hundred, trophy,
thinking, eyes, star-struck, etc.) are also Microsoft Fluent Emoji (Flat,
32×32) from the same [microsoft/fluentui-emoji](https://github.com/microsoft/fluentui-emoji)
source and license (MIT code / CC-BY 4.0 assets). They populate the Pro
custom-reactions picker (Settings → Reactions) so every reaction — default or
custom — is one consistent Fluent set. Drop more Flat-style SVGs here to expand
the picker's choices.

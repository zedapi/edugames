# Fonts shipped with the deck viewer

Every face below is licensed under the SIL Open Font License 1.1 (`OFL.txt`), which requires
the licence and the copyright notice to travel with the work. Only the WOFF2 subsets listed
are vendored; no upstream CSS is used. Files are the static subsets published by Fontsource
(`@fontsource/<package>@5`, `files/<name>.woff2`) and keep that project's file names.

## Display and body faces (Latin, Latin Extended, Cyrillic)

Bad Script, Caveat, Cormorant, Didact Gothic, EB Garamond, Fira Sans Condensed, IBM Plex Mono,
IBM Plex Sans, JetBrains Mono, Lora, Montserrat, Nunito, Oswald, PT Sans, Rubik, Space Grotesk.

Space Grotesk publishes no Cyrillic subset, so a Cyrillic deck on a template using it falls to
Noto Sans, which is the point of the per-script stack below.

## Per-script faces

`Noto Sans` (Cyrillic, Greek) plus `Noto Sans Arabic`, `Noto Sans Armenian`, `Noto Sans Bengali`,
`Noto Sans Canadian Aboriginal`, `Noto Sans Devanagari`, `Noto Sans Ethiopic`, `Noto Sans Georgian`,
`Noto Sans Gujarati`, `Noto Sans Gurmukhi`, `Noto Sans Hebrew`, `Noto Sans JP`, `Noto Sans Kannada`,
`Noto Sans KR`, `Noto Sans Khmer`, `Noto Sans Lao`, `Noto Sans Malayalam`, `Noto Sans Myanmar`,
`Noto Sans Oriya`, `Noto Sans SC`, `Noto Sans Sinhala`, `Noto Sans Tamil`, `Noto Sans Telugu`,
`Noto Sans Thaana`, `Noto Sans Thai`, `Noto Sans Yi`, `Noto Serif Tibetan`.

Each is declared in `themes.css` with the `unicode-range` of its own script, so a Latin deck
downloads none of them and a deck in one script downloads exactly one. The Han family follows
the deck's own `lang` (`deck.css` `--cjk`), because `ja`, `ko` and `zh` want different glyph
forms for the same code points.

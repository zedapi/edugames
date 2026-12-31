# Official content sets

Platform-authored game sets imported by `php artisan content:import-official-sets` (EG-CONTENT-01 S2) as the `qobilbek` account (users.id 2). Brief: `tasks/official-english-sets-20261013/brief.md`.

## Layout

- `schema.json` — JSON Schema (draft 2020-12) for authors and editors of files in this repository. The importer does not read the schema. It enforces the same content rules in `OfficialSetImporter` and then the builder rules (`StoreGameContentSetRequest`). The importer accepts any builder language; this directory holds English, Russian, German, Spanish and Uzbek sets. `uz/` holds the 15 Odd One Out word sets, 13 generated maths sets, 9 maths sets with question pictures, 6 maths boards with question pictures, 11 maths sets by grade and 22 grouping sets with picture cards.
- `home-card-pools.json` — the sets behind the home page cards, read by `config/home.php`: `pools.<game>.<topic>.<language>` lists identifiers, a `source` of this directory or the `uuid` of a set made in the builder, and `titles` names each `uuid`. Every Baraban set also stands in the tug-of-war or true/false list. `added` lists the 67 sets of 2026-12-24. It is not a set and lies outside the language directories, so the importer never reads it.
- `pictures/<name>.webp` — repository-managed pictures of odd-one-out answer options and of tug-of-war and jeopardy questions. The `image` field (`pictures/<name>.webp`) of an option or a question names one and is looked up exactly like `cover`.
- `en/plan.md` — the approved list of sets, by phase.
- `<lang>/<source>.json` (`uz`, `en`, `ru`, `de`, `es`) — one file per set; the file name equals its `source`.
- `covers/<name>.webp` — repository-managed 16:9 preview images shared by every language. A set's `cover` field (`covers/<name>.webp`) names one; RU/DE/ES sets reuse the English image of the same topic, and a topic with no matching image has no `cover`. A `<lang>/covers/` directory, if present, takes precedence for that language.
- Within the 36-set language matrix, `ru/`, `de/`, `es/` mirror the English sets one to one (same game, level, grades, CEFR and subject), see `ru-de-es-plan.md`; the 15 word sets `<lang>-odd-one-out-{easy,medium,hard}-*` in each of `uz/`, `ru/` and `en/`, and the five picture sets `en-odd-one-out-pictures-01` to `-05`, are outside that matrix and carry no cover. The generated maths sets below are outside it as well, and so are six sets that exist in English only: `en-grammar-there-is-are-a1`, `en-grammar-comparatives-a2`, `en-grammar-prepositions-a2`, `en-vocab-everyday-board-a1`, `en-vocab-word-power-board-a2` and `en-grammar-mixed-board-a2`. Language sets use the subject of that language: `rus_tili`, `DE_LANG`, `ES_LANG` (the last one added by migration `2026_10_14_120000_add_spanish_language_subject`).

## Generated maths sets

The 61 maths sets of the home page cards are written by `scripts/build-home-card-sets.php`, never by hand:

| Files | Game | Languages |
|---|---|---|
| `math-<lang>-true-false-01` to `-05` | true/false: ten true and ten false equations | all five |
| `math-<lang>-odd-one-out-01` to `-05` | odd one out: three expressions with one value and a fourth with another | all five |
| `math-<lang>-arithmetic-board-01`, `-02` | jeopardy: four operations and a missing number | all five |
| `math-uz-arithmetic-board-03` | the same board | `uz` only |

- Sets 01 to 03 and boards 01 and 03 are easy (grades 1–4, numbers up to 100); sets 04 and 05 and board 02 are medium (grades 5–7).
- The seed is fixed and the numbers are the same in every language; only the texts differ. To change a number or a text, change the generator and run it again.
- `php scripts/build-home-card-sets.php` writes the files. With `--check` it writes nothing and exits non-zero if a committed file differs.
- They are not indexed, and the odd-one-out sets are not ranked (see the flags below). Board 01 of every language names the cover `covers/math-board-operations-1.webp`, board 02 `-2` and board 03 `-3`; the other sets carry no cover. Their pictures on the home page, `public/images/home-cards/math-*.webp`, are drawn by `scripts/build-home-card-pictures.mjs`, which needs Playwright.

## Uzbek maths sets with question pictures

`uz/math-uz-picture-counting`, `-shop`, `-scale`, `-bus-clock` and `-pizza` are tug-of-war sets of 20 questions, each drawn from its own numbers.

- `scripts/build-picture-sets.mjs` writes the five JSON files and their 100 `pictures/math-uz-*.webp` from `scripts/picture-sets/questions.mjs`, never by hand. Three pairs of the pictures are the same drawing and are uploaded once.
- `node scripts/build-picture-sets.mjs` writes the JSON. With `--draw` it also draws the pictures whose scene has changed, which needs Playwright; `--draw=<source>,<source>` draws only those sets.
- `scripts/picture-sets/drawn.json` is written by `--draw` and records, for every picture, the hash of the scene it was drawn from and the SHA-256 of the file. A change to a number, to the drawing code, to an object or to the font changes the scene hash.
- `node scripts/build-picture-sets.mjs --check` writes nothing and exits non-zero if a JSON file, a scene or a picture differs from what is committed.
- The pictures are not byte-stable between browser versions: a redraw can change their hashes, and the next import then reports `update`. A picture whose scene is unchanged is therefore not drawn again, unless its file is missing or altered.
- The font in the pictures, Outfit, is under the SIL Open Font License (`scripts/picture-sets/OFL.txt`).
- They carry no cover, are indexed and are ranked.

`uz/math-uz-picture-cross-ten`, `-times`, `-remainder` and `-long-division` are four more tug-of-war sets of 20 questions, written by the same script: ten-frames, number lines, rows, boxes and long division drawn step by step.

- Their questions stand in `scripts/picture-sets/topics.mjs` and their scenes in `scripts/picture-sets/topic-scenes.mjs`. The 80 pictures are `pictures/math-uz-<cross-ten|times|remainder|corner>-<number>.webp`, at most 40,000 bytes each.
- A hidden value is a violet tile with a question mark.
- `tests/js/picture-topics.test.mjs` works out every answer and every scene number again from the prompt.
- They carry no cover, are indexed and are ranked. Import each alone with the digest commands under *Uzbek maths sets by grade*, with 60 seconds between files.

`uz/math-uz-picture-board-shop`, `-time`, `-shapes`, `-fractions`, `-scale` and `-charts` are jeopardy boards of 5 categories and 4 rows, written by the same script.

- Their questions stand in `scripts/picture-sets/boards.mjs` and the scenes only they use in `scripts/picture-sets/board-scenes.mjs`. An answer is computed from the numbers of its scene; only the names of shapes are written as words.
- 116 of the 120 questions carry a picture, `pictures/math-uz-board-<board>-<number>.webp`, at most 40,000 bytes each. A picture never prints the answer.
- `tests/js/picture-boards.test.mjs` works out every answer a second time from the prompt and the scene.
- Each names its own cover, is indexed and is ranked.

## Uzbek maths sets by grade

`scripts/build-math-sets.php` writes 11 tug-of-war sets in `uz/`, never by hand: `math-uz-g1-within-10`, `-g1-cross-ten`, `-g2-times-2-5`, `-g2-times-6-9`, `-g3-remainder` and `-g3-long-division` (30 questions, indexed), and `math-uz-g1-mixed` to `-g5-mixed` (40 questions, not indexed). They carry no cover and are ranked.

- `php scripts/build-math-sets.php` writes the files. With `--check` it writes nothing and exits non-zero naming every differing, missing or extra `math-uz-g[1-5]-*.json`.
- The seed is fixed. `tests/Feature/MathSetAnswersTest.php` works out every answer again without the generator.
- The calculations the generator reserves for the lesson pages appear in none of these 11 sets, and a lesson shares no calculation with the set its own button opens (`tests/Feature/MathsContentFilesTest.php`).
- The 15 grade sets, these 11 and the four picture sets `math-uz-picture-cross-ten`, `-times`, `-remainder` and `-long-division`, are never imported by directory. Import each alone, with `--only-new`: it refuses anything but the creation of one new set, and with `--apply` it needs `--digest`, the digest of the approved plan.
- The digest covers the bytes of the set file, with `level`, `ranked` and `indexed`, and the bytes of its cover and pictures. It holds no database id, so one value holds on every host.
- On the machine where the owner's approved version is looked at, the dry run prints the digest as `Digest: <64 hex characters>`:

  ```
  php artisan content:import-official-sets database/official-sets/uz/math-uz-g1-within-10.json --only-new
  ```

- On the host, type the approved digest in as a literal in place of `APPROVED_DIGEST`. Never compute it there.

  ```
  php artisan content:import-official-sets database/official-sets/uz/math-uz-g1-within-10.json --only-new --digest=APPROVED_DIGEST --apply
  ```

## Field mapping to the builder payload (`StoreGameContentSetRequest`)

| File field | Builder field | Notes |
|---|---|---|
| `source` | `config.official_source` | Idempotency key: a re-import updates the set holding this key instead of creating a new one. |
| `cover` | `cover_media_id` | Optional `covers/<name>.webp`, looked up in the set's language directory first, then in the shared directory above it; the file must stay inside the directory it was found in and pass the normal cover upload validation. Its content hash participates in idempotency, and sets with the same cover hash share one uploaded media asset. |
| `groups` | `groups` | Grouping only. Two to eight objects, each a kebab-case `key`, a `name` of 1-60 characters and a `color` out of `emerald`, `blue`, `violet`, `amber`, `rose`, `cyan`, `lime`, `orange`. |
| grouping `group`, `image` or `text` | `questions.*.group_key`, `type`, `text` | Grouping only. A card names its group and carries exactly one of `image` (`pictures/<name>.webp`) or `text`; every group needs at least three cards and no card repeats inside a set. |
| grouping `alt` | `questions.*.alt` | Picture cards only. 1-160 characters in the set language, naming the drawing for a screen reader. Required for a new or replaced picture, that is, one whose bytes are not among the picture hashes the stored set keeps from its last import (`config.official_pictures`); on a first import that is every picture card. The one exception is the first import of the 22 shipped `uz/uz-grouping-*` file names listed in `OfficialSetImporter::UNNAMED_PICTURE_SOURCES`. A card whose picture the stored set already holds may omit it, but the file owns the text: a re-import without `alt` removes the stored description. Unique inside a set; it must not contain a group name as a whole word, which would give the answer away. It is never printed on the card. A builder save keeps it while the card keeps its picture. |
| `options[].image` | `questions.*.options.*` picture | Odd one out only. An option is a text or `{"text": "Apple", "image": "pictures/apple.webp"}`; the four options of a question all carry a picture or none, with four different pictures. Each picture passes the builder's question-image rules, its hash participates in idempotency, and one picture is uploaded once and shared by every option and set of the owner that uses it (`config.official_pictures`). |
| `questions[].image` | `questions.*` picture | Tug of war and jeopardy only, optional per question: `"image": "pictures/clock.webp"` beside `prompt`. The picture passes the builder's question-image rules, its hash participates in idempotency, and one picture is uploaded once and shared by every question and set of the owner that uses it (`config.official_pictures`). |
| `game_key`, `title`, `description`, `language` | same | `visibility` is always `public`. |
| `subject_code` | `subject_id` | Resolved through `education_subjects.code`. |
| `grades` | `grade_ids` | **Grade numbers, not ids.** Resolved through `education_grades.number` (id = number + 1 today, never assume it). |
| `level`, `cefr` | — | Repository metadata; surfaced to players only through `title` and `description`. |
| `ranked` | `config.official_ranked` | Optional boolean, default `true`. `false` keeps the rounds of an odd-one-out set out of the leaderboards. Such a set is stored with `config.official_level` set to `null`, so a release that does not know the flag does not rank it either. |
| `indexed` | `config.official_indexed` | Optional boolean, default `true`. `false` puts `noindex, nofollow` on the set page and on every play page of the set, and leaves the set out of the sitemap. |
| `board_rows`, `point_step`, `categories` | same | Jeopardy only; `questions` count must equal `categories × board_rows`. |
| test `prompt`, `options[4]`, `correct_option` | `questions.*.type=test`, `prompt`, `options.*.text`, `correct_option` | |
| true/false `prompt`, `correct` | `questions.*.type=true_false`, `prompt`, `correct_bool` | Option labels come from `games.true_label`/`false_label` in the set language. |
| match pair `left`, `right` | `questions.*.left_type=text`, `left_text`, `right_type=text`, `right_text` | |
| jeopardy `category`, `points`, `prompt`, `answer` | `questions.*.category`, `points`, `content_type=text`, `prompt`, `answer` | `points` is a multiple of `point_step`, one cell per category × row. With an `image` the question is stored as `content_type=image` and `prompt` becomes its `caption`, shown under the picture. |
| `note` | — | Reviewer-facing source note; never imported. |

`ranked` and `indexed` are not part of the payload hash. The importer compares each with the stored value and reports `update` when it differs; a set stored without the keys counts as ranked and indexed.

## Grouping sets with picture cards

`uz/uz-grouping-*` are the 22 Uzbek sets whose cards are drawings from `pictures/`: 13 for grades 1 to 3 and 9 anchored on the grade 3 and 4 science and `tarbiya` topics.

- A card is a picture alone: the importer gives it no caption, so only the title, the description, the group names and the card descriptions (`alt`, absent from `uz-grouping-colors` and `uz-grouping-shapes`) are in Uzbek. A copy in another language keeps every picture and needs those strings translated; its file name is not among the exempt ones, so every picture card carries an `alt`.
- A picture card is planned as the relative path of its picture and becomes an image card when the upload is attached, so the plan writes nothing and the builder rules still see a complete payload.
- Pictures are shared the same way odd-one-out option pictures are: one upload per drawing per owner, recorded in `config.official_pictures`.
- A re-import keeps the group rows and the card rows on the items they already own, so a room in progress keeps its board.
- Each of the 22 carries its own cover in `covers/`, drawn in the family of the other covers; see *Cover image production*.

## Content rules (summary of the brief)

- Exactly one correct answer; plausible, non-arguable distractors; no "all/none of the above".
- Prompt ≤ 160 and option/answer ≤ 60 characters so a 360 px screen fits them.
- One standard per language: American English, standard Russian (with «ё»), German of Germany, peninsular Spanish; decimal comma in ru/de/es. CEFR ceiling for language sets; facts that do not age.
- No text copied from textbooks or other sites.

## Editing an imported set

Edit the file and re-import it; do not edit the set in the builder.
- A builder edit survives only until the file changes. The next import then overwrites it. A grouping card moved to another group in the builder is the exception the status cannot see: the group key is not a picture and not a file byte, so the set stays `unchanged` until the file itself changes.
- A background given to a grouping set or to one of its groups in the builder is outside the import's authority: no file names one, so every re-import leaves it in place.
- A picture changed in the builder on a set with option or question pictures does not wait for the file to change: the next import reports `update` and rewrites the whole set. The same happens when a stored picture is missing or cannot be served, and the import uploads it again.
- A re-import keeps question ids by position, so in-progress rooms keep their questions. Even so, run content changes outside school hours.

## Running

- `php artisan content:import-official-sets database/official-sets/<lang>` prints the plan, including the owner, and writes nothing. Run it once per language directory.
- Always do this dry run first and read its table before writing anything.
- The plan of this version must show, on a site that already holds the earlier files:
  - `create` for six files: `uz/math-uz-picture-board-shop`, `-time`, `-shapes`, `-fractions`, `-scale` and `-charts`;
  - `create` for the 22 `uz/uz-grouping-*` files;
  - `update`, once, for 14 files that gained a cover: the 11 `math-<lang>-arithmetic-board-*` files and `en/en-vocab-everyday-board-a1`, `en/en-vocab-word-power-board-a2` and `en/en-grammar-mixed-board-a2`;
  - `unchanged` for every other file.
- The 15 grade sets are never imported by directory: a dry run of the directory shows `create` for the 15 maths sets by grade: import each of them alone, as under *Uzbek maths sets by grade*.
- On a site without the home page card sets, the 67 files listed in `added` of `home-card-pools.json` show `create` too (18 in `en`, 13 in `uz`, 12 each in `ru`, `de` and `es`), the 11 arithmetic boards among them.
- If any other file shows `update`, do not import the directory: `--apply` would write that file too. Import the files you want one by one instead. The command also accepts the path of a single file, `database/official-sets/<lang>/<source>.json`; dry-run each file, then run it again with `--apply`.
- Add `--apply` to write. The owner is the account in `edugames.official_sets.owner_id`; the plan prints it.
- Any invalid file aborts the whole batch.
- `--apply` holds a lock for up to an hour, so a second run is refused while one is going. A run that was killed leaves the lock behind until it expires.
- Picture uploads are paced under the CDN's per-minute limit and counted per process: wait 60 seconds before running again. A set whose picture is not ready on the CDN is not written and the run stops; sets written before it stay.
- `en-odd-one-out-pictures-01` to `-05` stand in the `odd_one_out.other.en` home card pool; a set that is not on the site is replaced by another one. Run them one file at a time, dry run then `--apply`, and wait 60 seconds between files. Never run the whole `en/` directory on a live site:

  ```
  php artisan content:import-official-sets database/official-sets/en/en-odd-one-out-pictures-01.json
  php artisan content:import-official-sets database/official-sets/en/en-odd-one-out-pictures-01.json --apply
  sleep 60
  ```

  and the same for `-02` to `-05`.
- Import the five Uzbek picture sets only on a site whose tug-of-war screen shows a question picture at least 80 px high on a 360×640 phone; before that its pictures were 36 px high and could not be counted. One file at a time, dry run then `--apply`, and wait 60 seconds between files:

  ```
  php artisan content:import-official-sets database/official-sets/uz/math-uz-picture-counting.json
  php artisan content:import-official-sets database/official-sets/uz/math-uz-picture-counting.json --apply
  sleep 60
  ```

  and the same for `-shop`, `-scale`, `-bus-clock` and `-pizza`.
- Import the six Uzbek picture boards the same way, one file at a time from `math-uz-picture-board-shop.json` on, with 60 seconds between files.
- Import the 22 Uzbek grouping sets the same way, one file at a time, dry run then `--apply`, 60 seconds between files; a directory run would replan the other 57 Uzbek files and rewrite any whose hash has drifted:

  ```
  for f in database/official-sets/uz/uz-grouping-*.json; do
    php artisan content:import-official-sets "$f"
  done
  ```

  Every line must read `create`; only then run the same loop again with `--apply` and a `sleep 60` between files. The gap is what the CDN's per-minute
  limit needs: on 2026-12-30 a 5-second gap made `MediaUploadService` raise `cdn_media_http_429` on the fifth set and five of nine landed half built.
  A second `--apply` of the same file repairs it, and a re-plan then reads `unchanged`. The sets are public, ranked and indexed, and none of them
  stands in a home page card pool.
- A killed run keeps the lock. Free it only when no import process is left: `php artisan tinker --execute='Cache::lock(App\Console\Commands\ImportOfficialSetsCommand::LOCK_KEY)->forceRelease();'`.

## Cover image production

The seven FU-3 grammar covers were generated with Codex's built-in `image_gen` tool. These existing covers were supplied as style references only:

- `covers/en-grammar-present-tenses-a2.webp`
- `covers/en-grammar-past-simple-a2.webp`
- `covers/en-grammar-conditionals-b1.webp`

Every generation used this shared prompt:

```text
Use case: stylized-concept
Asset type: official educational game-set cover
Input images: style references only; do not copy their subjects or layouts
Style/medium: polished friendly 3D clay-like classroom illustration, rounded forms, soft tactile materials, expressive child-safe design, same visual family as the references
Composition/framing: wide cinematic 16:9 cover, one immediately readable focal concept, balanced foreground and background, generous safe margins, no border
Lighting/mood: soft warm studio daylight, gentle global illumination, cheerful and inviting
Color palette: bright classroom colors—sky blue, sunny yellow, coral, teal, violet and fresh green—with clean contrast
Constraints: absolutely no words, no letters from any alphabet, no numbers, no captions, no labels, no logos, no watermark, no UI, no book or sign with writing; avoid gibberish text; do not imitate a branded character
```

The file-specific prompt appended to the shared prompt was:

### `ru-grammar-cases-a2.webp`

```text
Scene/backdrop: playful classroom diorama built around one large rounded turquoise box on a warm wooden floor
Subject: the same cute orange cat shown as five small toy-like poses around the box—inside the box, sitting on top, crouching under a raised box platform, standing next to the box, and beside a friendly child; the repeated cat clearly communicates one character in different spatial roles
Composition detail: arrange the five positions as a clean visual sequence across the wide frame without panels or labels
```

The first result showed four cats, so it received this corrective edit:

```text
Use case: precise-object-edit
Asset type: official educational game-set cover
Input image: edit target
Primary request: keep this exact bright 3D classroom scene and turquoise box, but adjust the cats so there are exactly five clearly visible, consistent orange cats demonstrating five distinct positions: one cat on top of the box, one cat inside the box, one cat underneath the raised box or lid area, one cat standing next to the box on the floor without touching the child, and one cat beside the child as the child's friend.
Invariants: preserve the same composition, child, classroom, color palette, soft lighting, rounded 3D style and wide 16:9 framing.
Constraints: exactly five cats, all clearly separated and fully readable; absolutely no words, letters, numbers, labels, logos or watermark; do not add panels or arrows.
```

### `ru-grammar-motion-verbs-b1.webp`

```text
Scene/backdrop: sunny miniature school-and-park neighborhood with smooth winding paths
Subject: a cheerful child walking along a clear one-way path toward a school; a second looping path leads from the park and back; a bright toy-like bus travels on a separate one-way road
Composition detail: use curved path shapes and simple directional arrows only, no road signs, no route numbers, no text
```

### `ru-grammar-noun-gender-a1.webp`

```text
Scene/backdrop: cozy bright classroom sorting corner
Subject: three rounded display shelves clearly color-coded blue, coral red and fresh green; familiar everyday objects are neatly sorted into three groups—ball and toy car, flower and cup, apple and small clock—with no labels
Composition detail: frontal three-quarter view, the three shelf groups are equal visual anchors, uncluttered and easy to scan
```

### `ru-grammar-participles-b2.webp`

```text
Scene/backdrop: whimsical sunny park classroom tableau frozen at a magical instant
Subject: a girl absorbed in reading on a bench, a colorful kite suspended mid-flight, and a golden fallen leaf being gently picked up by another child; subtle sparkling motion trails freeze each action as a visible quality
Composition detail: one cohesive scene, not separate panels; the reading, flying and fallen/picked-up actions must all be instantly readable
```

### `ru-grammar-verb-aspect-b1.webp`

```text
Scene/backdrop: a playful backyard workshop with one wooden fence spanning the wide frame
Subject: split continuous scene showing the same cheerful boy painting the left half of the fence while it is visibly in progress, and the right half completely painted, dry and tidy; a simple green check mark floats near the finished side
Composition detail: use a soft curved visual divide, paintbrush and open paint pot on the active side, neat finished fence on the completed side; no written signs
```

### `de-grammar-nebensaetze-b1.webp`

```text
Scene/backdrop: sunny miniature railway classroom landscape
Subject: a friendly rounded main engine pulls several large colorful wagons, while a smaller contrasting wagon is securely hooked behind the main group by an oversized visible coupling; the chain of connected parts clearly communicates one main clause joined to a dependent clause
Composition detail: diagonal three-quarter view with couplings prominent, smooth toy-like train, no station signs, no symbols or lettering on the wagons
```

### `es-grammar-ser-estar-a1.webp`

```text
Scene/backdrop: a clean split scene with the same friendly young woman represented twice
Subject: on one side she is confidently teaching in a sunny classroom while holding plain colorful books, showing her enduring role; on the other side she is the exact same person temporarily tired and wrapped in a cozy cardigan beside a rainy window, holding a warm cup
Composition detail: soft curved split, consistent face and outfit colors across both sides, permanent identity versus temporary condition must read visually without labels
```

The generated PNGs were center-cropped and encoded with ImageMagick:

```bash
convert <source.png> -resize '1672x941^' -gravity center -extent 1672x941 -strip -quality <quality> covers/<source>.webp
```

Quality was `75` except `ru-grammar-motion-verbs-b1.webp` (`68`) and `ru-grammar-noun-gender-a1.webp` (`83`) so every file stayed near the 100–150 KB target.

### The 22 grouping covers

They were drawn through `ops/scripts/draw-illustration.py` (OpenAI Images, `gpt-image-2.6-flare`, `--opaque --no-style`), with `covers/en-vocab-animals-a1.webp` as the only reference and this shared style appended to every subject:

```text
Style: polished friendly 3D clay-like illustration, rounded soft tactile forms, expressive child-safe design, the same visual family as the reference image, which is a style reference only - do not copy its subjects or its layout. Composition: a wide cinematic scene, one immediately readable idea, balanced foreground and background, generous margins, no border. Lighting: soft warm daylight, gentle global illumination, cheerful and inviting. Colour: bright classroom colours - sky blue, sunny yellow, coral, teal, violet and fresh green - with clean contrast. Absolutely no words, no letters of any alphabet, no numbers, no captions, no labels, no logos and no watermark.
```

Each master was then cut to the shared cover size with the command above. The subjects, one per file:

- `covers/uz-grouping-animal-worlds.webp` — Four cheerful little animals of four different worlds in one bright scene: a deer standing on the grass, a peacock on a low branch, a big butterfly in the air, and a small orange fish in clear shallow water in the foreground.
- `covers/uz-grouping-animals-home-wild.webp` — A sunny scene split by a low wooden fence: on the left a friendly cat, a cow and a sheep stand on the grass beside a small red barn, on the right a lion cub, a brown bear and a fox stand among the trees of a forest clearing, all of them looking at the viewer.
- `covers/uz-grouping-clothes-shoes.webp` — An open children's wardrobe with rounded soft doors: a blue shirt and a red coat hanging on wooden hangers above, a pair of white sneakers and a pair of brown boots on the shelf below.
- `covers/uz-grouping-colors.webp` — Four tidy groups of soft rounded 3D shapes sorted by colour on a bright clean floor: a red group, a blue group, a green group and a yellow group, each group a small pile of a circle, a square and a star of that one colour.
- `covers/uz-grouping-food-drinks.webp` — A festive table seen from the front: a round golden loaf of bread and a triangular pastry on a white plate on the left, a tall glass of orange juice and a steaming cup of tea on the right.
- `covers/uz-grouping-fruit-vegetables.webp` — A sunlit wooden table seen from the front: on the left a woven basket spilling a red apple, a bunch of grapes and a pear, on the right an open crate with a carrot, a tomato and a cucumber.
- `covers/uz-grouping-healthy-food.webp` — A wide scene in two moods: on the sunlit left a crisp red apple, a carrot and a glass of milk on fresh grass, on the cooler right a frosted cupcake and a bottle of fizzy drink on a plain floor.
- `covers/uz-grouping-home-kitchen.webp` — A cosy living room corner: a small soft sofa and a round wooden table, and on the table a white plate, a cup and a spoon, with a warm window light behind.
- `covers/uz-grouping-living-made.webp` — A wide scene split down the middle: on the left a green meadow with a white rabbit, a butterfly and a small bird, on the right a smooth wooden floor with a red toy car, a striped ball and a blue cup.
- `covers/uz-grouping-music-sport.webp` — On a bright wooden floor: a wooden guitar and a round frame drum on the left, a football and a tennis racket with a shuttlecock on the right.
- `covers/uz-grouping-school-toys.webp` — A tidy school desk in a sunny room: on the left a pencil, an open notebook and a green backpack, on the right a teddy bear, a colourful ball and three wooden blocks.
- `covers/uz-grouping-shapes.webp` — Four large soft rounded 3D geometric shapes standing on a bright clean floor: a square, a triangle, a five-pointed star and a long rectangle, each in a different cheerful colour, each with a happy simple face, arranged in a row across the wide frame.
- `covers/uz-grouping-transport-kinds.webp` — One bright toy world across the wide frame: a yellow bus on a winding road in the foreground, a small propeller aeroplane in the blue sky above, and a little white boat on calm blue water at the right.
- `covers/uz-grouping-body-organs.webp` — A cheerful child standing with arms open on a bright floor, and floating beside the child two soft rounded friendly shapes of a heart and a pair of lungs, gentle and not frightening.
- `covers/uz-grouping-habitats.webp` — One wide scene split into four small worlds from left to right: a green forest with a brown bear, a sandy desert with a camel, blue water with a bright fish, and white snow with a penguin.
- `covers/uz-grouping-hygiene.webp` — A bright clean bathroom shelf seen from the front: a toothbrush in a cup with a tube of toothpaste, a pink bar of soap with foam, a folded blue towel and a comb.
- `covers/uz-grouping-light-sound.webp` — A wide scene in two halves: on the left a lit table lamp and a burning candle giving warm light, on the right a golden hand bell and a loudspeaker with soft sound rings around them.
- `covers/uz-grouping-materials.webp` — Three small groups of objects on a bright wooden table: a golden key with a horseshoe, a cut log with a wooden spoon, and a clear glass jar with a glass bottle.
- `covers/uz-grouping-national.webp` — A festive Uzbek table seen from the front: a round plate of plov beside a round stamped flat bread, an embroidered black skullcap and a striped quilted robe behind it, and a long necked dutor leaning at the side.
- `covers/uz-grouping-plant-groups.webp` — A sunny garden showing three plants side by side on the grass: a tall broad tree with a thick trunk, a low round berry bush, and a small flowering herb.
- `covers/uz-grouping-profession-tools.webp` — A bright workshop wall with three sets of tools hanging: a doctor's stethoscope and thermometer, a builder's hammer and yellow hard hat, and a cook's white hat with a ladle.
- `covers/uz-grouping-seasons.webp` — One wide scene in four parts from left to right: snow with a small snowman, spring grass with red tulips, a summer sun over a striped beach umbrella, and orange autumn leaves falling.

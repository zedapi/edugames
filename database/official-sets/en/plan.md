# Official English sets — plan

Approved by the owner on 2026-10-13. The decisions are recorded in `tasks/official-english-sets-20261013/brief.md`:
- D1–D3: the sets are authored by qobilbek, cover varied levels and cover varied directions.
- D4: no "Official" badge.
- D5: an English teacher reviews the questions, and the owner approves a sample.
- D6: a 10-set pilot comes first; the remaining 26 follow after one week without issues.

Every set has 20 questions. Jeopardy uses 4 rows × 5 categories with `point_step` 100.

## Phase 1a — pilot (10 sets)

| # | `source` | Title | Game | Subject | Grades | Level |
|---|---|---|---|---|---|---|
| 1 | `en-vocab-animals-a1` | English Vocabulary: Animals — Easy (A1) | tug_of_war | ENGLISH | 1–4 | easy, A1 |
| 2 | `en-vocab-daily-routines-a2` | English Vocabulary: Daily Routines — Medium (A2) | match_pairs | ENGLISH | 5–7 | medium, A2 |
| 3 | `en-grammar-present-tenses-a2` | English Grammar: Present Simple vs Continuous — Medium (A2) | true_false | ENGLISH | 5–7 | medium, A2 |
| 4 | `en-grammar-conditionals-b1` | English Grammar: Conditionals — Hard (B1) | tug_of_war | ENGLISH | 8–11 | hard, B1 |
| 5 | `math-en-add-subtract-easy` | Math in English: Addition & Subtraction — Easy | tug_of_war | matematika | 1–4 | easy |
| 6 | `math-en-algebra-basics-hard` | Math in English: Algebra Basics — Hard | jeopardy | algebra | 8–11 | hard |
| 7 | `science-en-human-body-medium` | Science: The Human Body — Medium | tug_of_war | tabiiy_fanlar | 5–7 | medium |
| 8 | `geo-en-continents-oceans-easy` | Geography: Continents & Oceans — Easy | jeopardy | tabiiy_fanlar | 1–4 | easy |
| 9 | `geo-en-countries-capitals-hard` | Geography: Countries & Capitals — Hard | tug_of_war | geografiya | 8–11 | hard |
| 10 | `it-en-computer-basics-medium` | Computers: Hardware & Internet Basics — Medium | tug_of_war | informatika | 5–7 | medium |

The pilot covers all 6 directions, all 3 levels and all 4 game types.

Each `subject_code` must be linked to at least one of the set's grades through `education_subject_levels`, because the builder validation enforces this. The prod links checked on 2026-10-13 are:

| Subject | Grades |
|---|---|
| ENGLISH | 1–11 |
| matematika | 1–7 |
| algebra | 8–11 |
| tabiiy_fanlar | 1–6 |
| geografiya | 7–10 |
| informatika | 1–11 |

Because of these links:
- grades 8–11 math uses `algebra`;
- grades 1–4 world geography uses `tabiiy_fanlar`;
- grades 8–11 science in 1b uses `fizika` / `biologiya` / `astronomiya`.

Jeopardy categories:
- #6: Equations, Exponents, Percent, Geometry, Word Problems.
- #8: Continents, Oceans, Animals of the World, World Landmarks, Weather.

## Phase 1a status

Live on prod since 2026-10-14 (owner option B: the teacher reviews the live sets).

## Phase 1b — remaining 26 sets (drafted 2026-10-14)

The owner ordered 1b on 2026-10-14, the same day 1a went live.

Game split: 16 tug_of_war, 3 jeopardy, 4 match_pairs, 3 true_false.

Subjects follow the prod links:
- grades 8–11 math uses `algebra`;
- Space & the Solar System uses `astronomiya`;
- Forces & Motion uses `fizika`;
- grades 1–4 weather uses `tabiiy_fanlar`;
- Landforms, Flags and Climate use `geografiya`.

The game mix stays as in the brief: about 60% tug_of_war, 15% jeopardy, 15% match_pairs, 10% true_false.

| Direction | Easy | Medium | Hard |
|---|---|---|---|
| English vocabulary | Colors & Shapes (A1) | Food & Cooking (A2) | Travel & Places (B1), Feelings & Personality (B1) |
| English grammar | Plurals & Articles (A1), Can / Can't (A1) | Past Simple (A2) | Present Perfect (B1), Passive Voice (B2) |
| Math in English | Shapes & Measurement, Time & Money | Fractions & Decimals, Multiplication & Division | Word Problems |
| Science | Plants & Animals | Matter & Energy | Space & the Solar System, Forces & Motion |
| Geography & world | Weather & Seasons | Landforms & Rivers, Flags & Countries | Climate Zones & Biomes |
| Computers & IT | Using a Computer Safely | Internet Safety | Coding Concepts, Data & Spreadsheets |

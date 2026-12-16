# Official RU / DE / ES sets — plan

The owner ordered these on 2026-10-14. Each of ru, de and es mirrors the 36-set English language matrix in `en/plan.md` one to one; the `<lang>-odd-one-out-*` sets are outside that matrix. The game, level, grades, CEFR and subject are the same, with these differences:
- Language sets use that language's own subject: `rus_tili`, `DE_LANG` or `ES_LANG`. The last one is added by migration `2026_10_14_120000_add_spanish_language_subject`.
- Grammar topics are chosen per language for the same CEFR slot.
- Questions are written natively for each language, not translated.

Owner decisions:
- No covers for now.
- Shipped in the same release as EN phase 1b.
- Public on import (option B: a teacher reviews the live sets).

`ImportOfficialSetsCommandTest` checks the mirror, the uniqueness rules and the 5/5/5/5 tug_of_war answer balance.

Standards:
- ru: standard Russian with «ё».
- de: German of Germany.
- es: peninsular Spanish.

All three use a decimal comma, metric units and the local school notation (`·`/`:` in ru, de and es). Money is in roubles (ru) or euros (de, es).

## Russian (`ru/`)

| `source` | Title | Game | Subject | Grades | Level |
|---|---|---|---|---|---|
| `geo-ru-climate-biomes-hard` | География: Климатические пояса и природные зоны — Сложно | jeopardy | geografiya | 8–11 | hard |
| `geo-ru-continents-oceans-easy` | География: Материки и океаны — Легко | jeopardy | tabiiy_fanlar | 1–4 | easy |
| `geo-ru-countries-capitals-hard` | География: Страны и столицы — Сложно | tug_of_war | geografiya | 8–11 | hard |
| `geo-ru-flags-countries-medium` | География: Флаги и страны — Средне | tug_of_war | geografiya | 5–7 | medium |
| `geo-ru-landforms-rivers-medium` | География: Формы рельефа и реки — Средне | tug_of_war | geografiya | 5–7 | medium |
| `geo-ru-weather-seasons-easy` | География: Погода и времена года — Легко | match_pairs | tabiiy_fanlar | 1–4 | easy |
| `it-ru-coding-concepts-hard` | Информатика: Основы программирования — Сложно | tug_of_war | informatika | 8–11 | hard |
| `it-ru-computer-basics-medium` | Информатика: Устройство компьютера и интернет — Средне | tug_of_war | informatika | 5–7 | medium |
| `it-ru-computer-safety-easy` | Информатика: Безопасная работа за компьютером — Легко | true_false | informatika | 1–4 | easy |
| `it-ru-data-spreadsheets-hard` | Информатика: Данные и электронные таблицы — Сложно | match_pairs | informatika | 8–11 | hard |
| `it-ru-internet-safety-medium` | Информатика: Безопасность в интернете — Средне | tug_of_war | informatika | 5–7 | medium |
| `math-ru-add-subtract-easy` | Математика: Сложение и вычитание — Легко | tug_of_war | matematika | 1–4 | easy |
| `math-ru-algebra-basics-hard` | Математика: Основы алгебры — Сложно | jeopardy | algebra | 8–11 | hard |
| `math-ru-fractions-decimals-medium` | Математика: Обыкновенные и десятичные дроби — Средне | jeopardy | matematika | 5–7 | medium |
| `math-ru-multiply-divide-medium` | Математика: Умножение и деление — Средне | tug_of_war | matematika | 5–7 | medium |
| `math-ru-shapes-measurement-easy` | Математика: Фигуры и измерения — Легко | tug_of_war | matematika | 1–4 | easy |
| `math-ru-time-money-easy` | Математика: Время и деньги — Легко | tug_of_war | matematika | 1–4 | easy |
| `math-ru-word-problems-hard` | Математика: Текстовые задачи — Сложно | tug_of_war | algebra | 8–11 | hard |
| `ru-grammar-cases-a2` | Грамматика русского языка: Предложный и винительный падежи — Средне (A2) | true_false | rus_tili | 5–7 | medium, A2 |
| `ru-grammar-motion-verbs-b1` | Грамматика русского языка: Глаголы движения — Сложно (B1) | tug_of_war | rus_tili | 8–11 | hard, B1 |
| `ru-grammar-noun-gender-a1` | Грамматика русского языка: Род существительных — Легко (A1) | true_false | rus_tili | 1–4 | easy, A1 |
| `ru-grammar-participles-b2` | Грамматика русского языка: Причастия и деепричастия — Сложно (B2) | tug_of_war | rus_tili | 8–11 | hard, B2 |
| `ru-grammar-past-tense-a2` | Грамматика русского языка: Прошедшее время глаголов — Средне (A2) | tug_of_war | rus_tili | 5–7 | medium, A2 |
| `ru-grammar-plurals-a1` | Грамматика русского языка: Множественное число существительных — Легко (A1) | tug_of_war | rus_tili | 1–4 | easy, A1 |
| `ru-grammar-verb-aspect-b1` | Грамматика русского языка: Виды глагола — Сложно (B1) | tug_of_war | rus_tili | 8–11 | hard, B1 |
| `ru-vocab-animals-a1` | Лексика русского языка: Животные — Легко (A1) | tug_of_war | rus_tili | 1–4 | easy, A1 |
| `ru-vocab-colors-shapes-a1` | Лексика русского языка: Цвета и фигуры — Легко (A1) | match_pairs | rus_tili | 1–4 | easy, A1 |
| `ru-vocab-daily-routines-a2` | Лексика русского языка: Распорядок дня — Средне (A2) | match_pairs | rus_tili | 5–7 | medium, A2 |
| `ru-vocab-feelings-personality-b1` | Лексика русского языка: Чувства и черты характера — Сложно (B1) | match_pairs | rus_tili | 8–11 | hard, B1 |
| `ru-vocab-food-cooking-a2` | Лексика русского языка: Еда и кулинария — Средне (A2) | tug_of_war | rus_tili | 5–7 | medium, A2 |
| `ru-vocab-travel-places-b1` | Лексика русского языка: Путешествия и места — Сложно (B1) | tug_of_war | rus_tili | 8–11 | hard, B1 |
| `science-ru-forces-motion-hard` | Естественные науки: Силы и движение — Сложно | tug_of_war | fizika | 8–11 | hard |
| `science-ru-human-body-medium` | Естественные науки: Тело человека — Средне | tug_of_war | tabiiy_fanlar | 5–7 | medium |
| `science-ru-matter-energy-medium` | Естественные науки: Вещество и энергия — Средне | tug_of_war | tabiiy_fanlar | 5–7 | medium |
| `science-ru-plants-animals-easy` | Естественные науки: Растения и животные — Легко | true_false | tabiiy_fanlar | 1–4 | easy |
| `science-ru-space-solar-system-hard` | Естественные науки: Космос и Солнечная система — Сложно | jeopardy | astronomiya | 8–11 | hard |

## German (`de/`)

| `source` | Title | Game | Subject | Grades | Level |
|---|---|---|---|---|---|
| `de-grammar-artikel-plural-a1` | Deutsche Grammatik: Artikel und Plural — Leicht (A1) | tug_of_war | DE_LANG | 1–4 | easy, A1 |
| `de-grammar-koennen-a1` | Deutsche Grammatik: Modalverb „können“ — Leicht (A1) | true_false | DE_LANG | 1–4 | easy, A1 |
| `de-grammar-konjunktiv-2-b1` | Deutsche Grammatik: Konjunktiv II — Schwer (B1) | tug_of_war | DE_LANG | 8–11 | hard, B1 |
| `de-grammar-nebensaetze-b1` | Deutsche Grammatik: Nebensätze — Schwer (B1) | tug_of_war | DE_LANG | 8–11 | hard, B1 |
| `de-grammar-passiv-b2` | Deutsche Grammatik: Passiv — Schwer (B2) | tug_of_war | DE_LANG | 8–11 | hard, B2 |
| `de-grammar-perfekt-a2` | Deutsche Grammatik: Perfekt — Mittel (A2) | tug_of_war | DE_LANG | 5–7 | medium, A2 |
| `de-grammar-praesens-trennbare-verben-a2` | Deutsche Grammatik: Präsens und trennbare Verben — Mittel (A2) | true_false | DE_LANG | 5–7 | medium, A2 |
| `de-vocab-animals-a1` | Deutscher Wortschatz: Tiere — Leicht (A1) | tug_of_war | DE_LANG | 1–4 | easy, A1 |
| `de-vocab-colors-shapes-a1` | Deutscher Wortschatz: Farben und Formen — Leicht (A1) | match_pairs | DE_LANG | 1–4 | easy, A1 |
| `de-vocab-daily-routines-a2` | Deutscher Wortschatz: Tagesablauf — Mittel (A2) | match_pairs | DE_LANG | 5–7 | medium, A2 |
| `de-vocab-feelings-personality-b1` | Deutscher Wortschatz: Gefühle und Charakter — Schwer (B1) | match_pairs | DE_LANG | 8–11 | hard, B1 |
| `de-vocab-food-cooking-a2` | Deutscher Wortschatz: Essen und Kochen — Mittel (A2) | tug_of_war | DE_LANG | 5–7 | medium, A2 |
| `de-vocab-travel-places-b1` | Deutscher Wortschatz: Reisen und Orte — Schwer (B1) | tug_of_war | DE_LANG | 8–11 | hard, B1 |
| `geo-de-climate-biomes-hard` | Geografie: Klimazonen und Biome — Schwer | jeopardy | geografiya | 8–11 | hard |
| `geo-de-continents-oceans-easy` | Geografie: Kontinente und Ozeane — Leicht | jeopardy | tabiiy_fanlar | 1–4 | easy |
| `geo-de-countries-capitals-hard` | Geografie: Länder und Hauptstädte — Schwer | tug_of_war | geografiya | 8–11 | hard |
| `geo-de-flags-countries-medium` | Geografie: Flaggen und Länder — Mittel | tug_of_war | geografiya | 5–7 | medium |
| `geo-de-landforms-rivers-medium` | Geografie: Landschaftsformen und Flüsse — Mittel | tug_of_war | geografiya | 5–7 | medium |
| `geo-de-weather-seasons-easy` | Geografie: Wetter und Jahreszeiten — Leicht | match_pairs | tabiiy_fanlar | 1–4 | easy |
| `it-de-coding-concepts-hard` | Informatik: Grundlagen des Programmierens — Schwer | tug_of_war | informatika | 8–11 | hard |
| `it-de-computer-basics-medium` | Informatik: Hardware und Internet-Grundlagen — Mittel | tug_of_war | informatika | 5–7 | medium |
| `it-de-computer-safety-easy` | Informatik: Sicher am Computer — Leicht | true_false | informatika | 1–4 | easy |
| `it-de-data-spreadsheets-hard` | Informatik: Daten und Tabellenkalkulation — Schwer | match_pairs | informatika | 8–11 | hard |
| `it-de-internet-safety-medium` | Informatik: Sicherheit im Internet — Mittel | tug_of_war | informatika | 5–7 | medium |
| `math-de-add-subtract-easy` | Mathe: Addition und Subtraktion — Leicht | tug_of_war | matematika | 1–4 | easy |
| `math-de-algebra-basics-hard` | Mathe: Algebra-Grundlagen — Schwer | jeopardy | algebra | 8–11 | hard |
| `math-de-fractions-decimals-medium` | Mathe: Brüche und Dezimalzahlen — Mittel | jeopardy | matematika | 5–7 | medium |
| `math-de-multiply-divide-medium` | Mathe: Multiplikation und Division — Mittel | tug_of_war | matematika | 5–7 | medium |
| `math-de-shapes-measurement-easy` | Mathe: Formen und Messen — Leicht | tug_of_war | matematika | 1–4 | easy |
| `math-de-time-money-easy` | Mathe: Uhrzeit und Geld — Leicht | tug_of_war | matematika | 1–4 | easy |
| `math-de-word-problems-hard` | Mathe: Textaufgaben — Schwer | tug_of_war | algebra | 8–11 | hard |
| `science-de-forces-motion-hard` | Naturwissenschaften: Kräfte und Bewegung — Schwer | tug_of_war | fizika | 8–11 | hard |
| `science-de-human-body-medium` | Naturwissenschaften: Der menschliche Körper — Mittel | tug_of_war | tabiiy_fanlar | 5–7 | medium |
| `science-de-matter-energy-medium` | Naturwissenschaften: Stoffe und Energie — Mittel | tug_of_war | tabiiy_fanlar | 5–7 | medium |
| `science-de-plants-animals-easy` | Naturwissenschaften: Pflanzen und Tiere — Leicht | true_false | tabiiy_fanlar | 1–4 | easy |
| `science-de-space-solar-system-hard` | Naturwissenschaften: Weltall und Sonnensystem — Schwer | jeopardy | astronomiya | 8–11 | hard |

## Spanish (`es/`)

| `source` | Title | Game | Subject | Grades | Level |
|---|---|---|---|---|---|
| `es-grammar-articles-plurals-a1` | Gramática española: Artículos y plurales — Fácil (A1) | tug_of_war | ES_LANG | 1–4 | easy, A1 |
| `es-grammar-conditionals-b1` | Gramática española: Oraciones condicionales — Difícil (B1) | tug_of_war | ES_LANG | 8–11 | hard, B1 |
| `es-grammar-passive-voice-b2` | Gramática española: Voz pasiva — Difícil (B2) | tug_of_war | ES_LANG | 8–11 | hard, B2 |
| `es-grammar-perfect-vs-preterite-b1` | Gramática española: Pretérito perfecto e indefinido — Difícil (B1) | tug_of_war | ES_LANG | 8–11 | hard, B1 |
| `es-grammar-present-tense-a2` | Gramática española: Presente de indicativo — Medio (A2) | true_false | ES_LANG | 5–7 | medium, A2 |
| `es-grammar-preterite-a2` | Gramática española: Pretérito indefinido — Medio (A2) | tug_of_war | ES_LANG | 5–7 | medium, A2 |
| `es-grammar-ser-estar-a1` | Gramática española: Ser y estar — Fácil (A1) | true_false | ES_LANG | 1–4 | easy, A1 |
| `es-vocab-animals-a1` | Vocabulario de español: Animales — Fácil (A1) | tug_of_war | ES_LANG | 1–4 | easy, A1 |
| `es-vocab-colors-shapes-a1` | Vocabulario de español: Colores y formas — Fácil (A1) | match_pairs | ES_LANG | 1–4 | easy, A1 |
| `es-vocab-daily-routines-a2` | Vocabulario de español: La rutina diaria — Medio (A2) | match_pairs | ES_LANG | 5–7 | medium, A2 |
| `es-vocab-feelings-personality-b1` | Vocabulario de español: Sentimientos y personalidad — Difícil (B1) | match_pairs | ES_LANG | 8–11 | hard, B1 |
| `es-vocab-food-cooking-a2` | Vocabulario de español: Comida y cocina — Medio (A2) | tug_of_war | ES_LANG | 5–7 | medium, A2 |
| `es-vocab-travel-places-b1` | Vocabulario de español: Viajes y lugares — Difícil (B1) | tug_of_war | ES_LANG | 8–11 | hard, B1 |
| `geo-es-climate-biomes-hard` | Geografía: Zonas climáticas y biomas — Difícil | jeopardy | geografiya | 8–11 | hard |
| `geo-es-continents-oceans-easy` | Geografía: Continentes y océanos — Fácil | jeopardy | tabiiy_fanlar | 1–4 | easy |
| `geo-es-countries-capitals-hard` | Geografía: Países y capitales — Difícil | tug_of_war | geografiya | 8–11 | hard |
| `geo-es-flags-countries-medium` | Geografía: Banderas y países — Medio | tug_of_war | geografiya | 5–7 | medium |
| `geo-es-landforms-rivers-medium` | Geografía: Relieve y ríos — Medio | tug_of_war | geografiya | 5–7 | medium |
| `geo-es-weather-seasons-easy` | Geografía: El tiempo y las estaciones — Fácil | match_pairs | tabiiy_fanlar | 1–4 | easy |
| `it-es-coding-concepts-hard` | Informática: Conceptos de programación — Difícil | tug_of_war | informatika | 8–11 | hard |
| `it-es-computer-basics-medium` | Informática: Hardware e internet — Medio | tug_of_war | informatika | 5–7 | medium |
| `it-es-computer-safety-easy` | Informática: Usar el ordenador con seguridad — Fácil | true_false | informatika | 1–4 | easy |
| `it-es-data-spreadsheets-hard` | Informática: Datos y hojas de cálculo — Difícil | match_pairs | informatika | 8–11 | hard |
| `it-es-internet-safety-medium` | Informática: Seguridad en internet — Medio | tug_of_war | informatika | 5–7 | medium |
| `math-es-add-subtract-easy` | Matemáticas: Suma y resta — Fácil | tug_of_war | matematika | 1–4 | easy |
| `math-es-algebra-basics-hard` | Matemáticas: Álgebra básica — Difícil | jeopardy | algebra | 8–11 | hard |
| `math-es-fractions-decimals-medium` | Matemáticas: Fracciones y decimales — Medio | jeopardy | matematika | 5–7 | medium |
| `math-es-multiply-divide-medium` | Matemáticas: Multiplicación y división — Medio | tug_of_war | matematika | 5–7 | medium |
| `math-es-shapes-measurement-easy` | Matemáticas: Figuras y medidas — Fácil | tug_of_war | matematika | 1–4 | easy |
| `math-es-time-money-easy` | Matemáticas: La hora y el dinero — Fácil | tug_of_war | matematika | 1–4 | easy |
| `math-es-word-problems-hard` | Matemáticas: Problemas — Difícil | tug_of_war | algebra | 8–11 | hard |
| `science-es-forces-motion-hard` | Ciencias: Fuerzas y movimiento — Difícil | tug_of_war | fizika | 8–11 | hard |
| `science-es-human-body-medium` | Ciencias: El cuerpo humano — Medio | tug_of_war | tabiiy_fanlar | 5–7 | medium |
| `science-es-matter-energy-medium` | Ciencias: Materia y energía — Medio | tug_of_war | tabiiy_fanlar | 5–7 | medium |
| `science-es-plants-animals-easy` | Ciencias: Plantas y animales — Fácil | true_false | tabiiy_fanlar | 1–4 | easy |
| `science-es-space-solar-system-hard` | Ciencias: El espacio y el sistema solar — Difícil | jeopardy | astronomiya | 8–11 | hard |

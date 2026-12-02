<?php

/*
|--------------------------------------------------------------------------
| Topic generation languages
|--------------------------------------------------------------------------
|
| The single source of truth for the languages the topic-material generator
| can produce tasks in. This is intentionally decoupled from the app UI
| locales (config/localization.php): a teacher on any interface locale may
| generate tasks in any language listed here.
|
| - "native"  is shown in the language picker and on the saved view page.
| - "english" is the human-readable name handed to the model as the target
|   output language.
|
| The first five entries mirror the UI locales so the current locale is a
| valid default. Order defines display order in the picker.
|
*/

return [
    'uz' => ['native' => "O'zbek", 'english' => 'Uzbek'],
    'ru' => ['native' => 'Русский', 'english' => 'Russian'],
    'en' => ['native' => 'English', 'english' => 'English'],
    'de' => ['native' => 'Deutsch', 'english' => 'German'],
    'es' => ['native' => 'Español', 'english' => 'Spanish'],
    'fr' => ['native' => 'Français', 'english' => 'French'],
    'it' => ['native' => 'Italiano', 'english' => 'Italian'],
    'pt' => ['native' => 'Português', 'english' => 'Portuguese'],
    'tr' => ['native' => 'Türkçe', 'english' => 'Turkish'],
    'ar' => ['native' => 'العربية', 'english' => 'Arabic'],
    'zh' => ['native' => '中文', 'english' => 'Chinese'],
    'ja' => ['native' => '日本語', 'english' => 'Japanese'],
    'ko' => ['native' => '한국어', 'english' => 'Korean'],
    'hi' => ['native' => 'हिन्दी', 'english' => 'Hindi'],
    'kk' => ['native' => 'Қазақша', 'english' => 'Kazakh'],
    'ky' => ['native' => 'Кыргызча', 'english' => 'Kyrgyz'],
    'tg' => ['native' => 'Тоҷикӣ', 'english' => 'Tajik'],
    'tk' => ['native' => 'Türkmençe', 'english' => 'Turkmen'],
    'az' => ['native' => 'Azərbaycan', 'english' => 'Azerbaijani'],
    'uk' => ['native' => 'Українська', 'english' => 'Ukrainian'],
    'pl' => ['native' => 'Polski', 'english' => 'Polish'],
    'nl' => ['native' => 'Nederlands', 'english' => 'Dutch'],
    'sv' => ['native' => 'Svenska', 'english' => 'Swedish'],
    'fa' => ['native' => 'فارسی', 'english' => 'Persian'],
    'id' => ['native' => 'Bahasa Indonesia', 'english' => 'Indonesian'],
    'ms' => ['native' => 'Bahasa Melayu', 'english' => 'Malay'],
    'vi' => ['native' => 'Tiếng Việt', 'english' => 'Vietnamese'],
    'th' => ['native' => 'ไทย', 'english' => 'Thai'],
    'he' => ['native' => 'עברית', 'english' => 'Hebrew'],
    'el' => ['native' => 'Ελληνικά', 'english' => 'Greek'],
];

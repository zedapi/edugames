<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use App\Support\Localization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

it('ships every enabled locale dictionary to the tug of war play page', function (): void {
    $html = $this->get('/uz/games/tug-of-war/biology')
        ->assertOk()
        ->getContent();

    expect($html)->toContain('window.__TUG_I18N__');

    preg_match('/window\.__TUG_I18N__ = (\{.*?\});/s', $html, $matches);

    expect($matches)->toHaveKey(1);

    $shipped = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);

    expect(array_keys($shipped))
        ->toEqualCanonicalizing(Localization::enabledLocales());

    $reference = array_keys(trans('tug_of_war', [], 'en'));

    foreach ($shipped as $locale => $dictionary) {
        expect(array_keys($dictionary))
            ->toEqualCanonicalizing($reference, "locale [{$locale}] dictionary drifted");
    }
});

it('keeps the countdown dictionary keyed so the browser reads it as an object', function (): void {
    $countdown = trans('tug_of_war', [], 'uz')['countdown'];

    expect(json_decode(json_encode($countdown, JSON_THROW_ON_ERROR), true))
        ->toHaveKeys(['1', '2', '3', 'go']);
});

/**
 * @return array<string, mixed>
 */
function tugPageJson(string $html, string $pattern): array
{
    preg_match($pattern, $html, $matches);

    return json_decode((string) ($matches[1] ?? 'null'), true, 512, JSON_THROW_ON_ERROR) ?? [];
}

/**
 * @return array<string, array<string, mixed>>
 */
function tugDemoDictionaries(string $html): array
{
    return tugPageJson($html, '/window\.__TUG_DEMO_I18N__ = (\{.*\});$/m');
}

it('gives a subject demo the questions and home of the language it opened in, and no other', function (string $locale): void {
    $html = (string) $this->get('/'.$locale.'/games/tug-of-war/chemistry')->assertOk()->getContent();

    preg_match('/^\s*questionsUrl: (".*"),$/m', $html, $matches);

    expect(json_decode((string) ($matches[1] ?? 'null'), false, 512, JSON_THROW_ON_ERROR))
        ->toBe('http://localhost/'.$locale.'/games/tug-of-war/chemistry/questions')
        ->and($html)->not->toContain('localeUrls');
})->with(['uz', 'ru']);

it('gives the maths demo and a user set no page texts and no question language', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TUG_OF_WAR, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);
    Auth::logout();

    $maths = (string) $this->get('/uz/games/tug-of-war/math')->assertOk()->getContent();
    $own = (string) $this->get('/uz/games/tug-of-war/'.$set->uuid)->assertOk()->getContent();

    expect($maths)->toContain('mode: "math"')
        ->not->toContain('questionLang')
        ->and($own)->toContain('mode: "quiz"')
        ->not->toContain('questionLang')
        ->not->toContain('__TUG_DEMO_I18N__');

    $dictionaries = tugDemoDictionaries($maths);

    expect(array_keys($dictionaries))->toEqualCanonicalizing(['uz', 'ru', 'en', 'de', 'es']);

    foreach ($dictionaries as $dictionary) {
        expect($dictionary)->toHaveKey('demoAboutTitle')->not->toHaveKey('page');
    }
});

it('says on a subject demo only that the flag picks the interface language', function (string $locale, string $label): void {
    $subject = (string) $this->get('/'.$locale.'/games/tug-of-war/chemistry')->assertOk()->getContent();
    $maths = (string) $this->get('/'.$locale.'/games/tug-of-war/math')->assertOk()->getContent();
    $heading = trans('tug_of_war.interfaceLanguage', [], $locale);
    $name = config('localization.enabled.'.$locale.'.native');

    expect($heading.': '.$name)->toBe($label)
        ->and($subject)->toContain('aria-label="'.e($label).'" title="'.e($label).'"')
        ->toContain('id="langMenuTitle" aria-hidden="true">'.e($heading).'</span>')
        ->and($maths)->toContain('aria-label="'.e($name).'" title="'.e($name).'"')
        ->not->toContain('id="langMenuTitle"');
})->with([
    ['uz', "Interfeys tili: O'zbekcha"],
    ['ru', 'Язык интерфейса: Русский'],
    ['en', 'Interface language: English'],
    ['de', 'Sprache der Oberfläche: Deutsch'],
    ['es', 'Idioma de la interfaz: Español'],
]);

it('gives a subject demo the texts its page prints in the other languages', function (string $locale, array $texts): void {
    $html = (string) $this->get('/'.($locale === 'uz' ? 'ru' : 'uz').'/games/tug-of-war/chemistry')->assertOk()->getContent();
    $page = tugDemoDictionaries($html)[$locale]['page'];
    $gate = $page['guestGate'];

    expect([
        $page['title'],
        $page['heading'],
        $page['imageUnavailable'],
        $page['audio']['default']['label'],
        $page['audio']['default']['description'],
        $page['audio']['energy']['label'],
        $page['audio']['energy']['description'],
        $page['background']['title'],
        $page['background']['options'],
        $page['background']['groups'],
        $page['background']['motion'],
        $page['background']['motionSystem'],
        $gate['copy']['soft']['title'],
        $gate['copy']['soft']['body'],
        $gate['copy']['hard']['title'],
        $gate['copy']['hard']['body'],
        $gate['copy']['unbound']['title'],
        $gate['copy']['unbound']['body'],
        $gate['copy']['resets'],
        $gate['copy']['actions']['dismiss'],
        $gate['actions']['google'],
        $gate['actions']['register'],
        $gate['actions']['login'],
    ])->toBe($texts)
        ->and($page)->not->toHaveKey('brandUrl')
        ->and($gate['urls'])->toBe([
            'google' => 'http://localhost/'.$locale.'/games/continue/google',
            'register' => 'http://localhost/'.$locale.'/games/continue/register',
            'login' => 'http://localhost/'.$locale.'/games/continue/login',
        ]);

    $served = (string) $this->get('/'.$locale.'/games/tug-of-war/chemistry')->assertOk()->getContent();

    expect($served)->toContain('<title id="pageTitle">'.$texts[0].'</title>')
        ->toContain('<h1 class="sr-only">'.$texts[1].'</h1>')
        ->toMatch('#<a href="[^"]*/'.$locale.'/games" class="game-play-topbar__brand"#');
})->with([
    'uz' => ['uz', [
        'Arqon tortish: Kimyo - EduGames.uz', 'Kimyo', 'Rasm mavjud emas',
        'Andijon polkasi', "Dars uchun an'anaviy fon kuyi.", 'Ritm', 'Faol raundlar uchun ritmik kuy.',
        'Fon', ['plain' => 'Oddiy', 'classroom' => 'Sinfxona', 'meadow' => 'Yashil maydon', 'ocean' => 'Dengiz osti', 'space' => 'Kosmos', 'forest' => "O'rmon", 'tulips' => "Tog' va lolalar", 'samarkand' => 'Samarqand', 'courtyard' => "O'zbek hovlisi", 'khiva' => 'Xiva oqshomi', 'peacock' => "Tovus bog'i", 'steppe' => "Dasht va o'tov", 'canyon' => 'Katta kanyon', 'tea' => 'Choy tepaliklari'], ['general' => 'Umumiy', 'national' => 'Milliy'], 'Fon harakati', "Qurilmangizda harakat o'chirilgan",
        "Akkaunt bilan ko'proq o'yin bepul", "Akkaunt kunlik chekni olib tashlaydi va reyting natijangiz shu brauzerga emas, akkauntga bog'lanadi.",
        "Bugungi bepul o'yinlar tugadi", "Akkaunt kunlik chekni olib tashlaydi va reyting natijangiz shu brauzerga emas, akkauntga bog'lanadi.",
        "Mehmon o'yini uchun cookie kerak", "Bu brauzer hisobga oladigan hech narsa saqlamayapti, shuning uchun mehmon raundlarini kuzatib bo'lmaydi. Akkaunt bilan kunlik chek bo'lmaydi.",
        "Bepul o'yinlar soat :time da yangilanadi.", "Mehmon sifatida o'ynashda davom etish",
        'Google bilan davom etish', 'Akkaunt yaratish', 'Akkauntim bor',
    ]],
    'ru' => ['ru', [
        'Перетягивание каната: Химия - EduGames.uz', 'Химия', 'Изображение недоступно',
        'Андижан полькаси', 'Традиционная фоновая мелодия для урока.', 'Ритм', 'Ритмичная дорожка для активных раундов.',
        'Фон', ['plain' => 'Обычный', 'classroom' => 'Класс', 'meadow' => 'Зелёный луг', 'ocean' => 'Подводный мир', 'space' => 'Космос', 'forest' => 'Лес', 'tulips' => 'Горы и тюльпаны', 'samarkand' => 'Самарканд', 'courtyard' => 'Узбекский дворик', 'khiva' => 'Вечер в Хиве', 'peacock' => 'Сад с павлином', 'steppe' => 'Степь и юрта', 'canyon' => 'Большой каньон', 'tea' => 'Чайные холмы'], ['general' => 'Общие', 'national' => 'Национальные'], 'Движение фона', 'На вашем устройстве движение отключено',
        'С аккаунтом бесплатных игр больше', 'Аккаунт снимает дневной лимит, а ваш результат в таблице закрепляется за аккаунтом, а не за этим браузером.',
        'Бесплатные игры на сегодня закончились', 'Аккаунт снимает дневной лимит, а ваш результат в таблице закрепляется за аккаунтом, а не за этим браузером.',
        'Для гостевой игры нужны cookie', 'Этот браузер не сохраняет ничего, что можно учесть, поэтому гостевые раунды не отслеживаются. С аккаунтом дневного лимита нет.',
        'Бесплатные игры обновятся в :time.', 'Продолжить как гость',
        'Продолжить с Google', 'Создать аккаунт', 'У меня уже есть аккаунт',
    ]],
    'en' => ['en', [
        'Tug of War: Chemistry - EduGames.uz', 'Chemistry', 'Image unavailable',
        'Andijon Polkasi', 'Traditional classroom background melody.', 'Rhythm', 'Faster rhythmic track for active rounds.',
        'Background', ['plain' => 'Plain', 'classroom' => 'Classroom', 'meadow' => 'Green meadow', 'ocean' => 'Under the sea', 'space' => 'Space', 'forest' => 'Forest', 'tulips' => 'Mountains and tulips', 'samarkand' => 'Samarkand', 'courtyard' => 'Uzbek courtyard', 'khiva' => 'Khiva evening', 'peacock' => 'Peacock garden', 'steppe' => 'Steppe and yurt', 'canyon' => 'Grand Canyon', 'tea' => 'Tea hills'], ['general' => 'General', 'national' => 'National'], 'Moving background', 'Motion is turned off on this device',
        'More games are free with an account', 'An account lifts the daily limit, and your leaderboard score follows the account instead of this browser.',
        "Today's free games are used up", 'An account lifts the daily limit, and your leaderboard score follows the account instead of this browser.',
        'Playing as a guest needs cookies', 'This browser stores nothing we can count, so guest rounds cannot be tracked. An account plays without a daily limit on any device.',
        'Free games renew at :time.', 'Keep playing as a guest',
        'Continue with Google', 'Create an account', 'I already have an account',
    ]],
    'de' => ['de', [
        'Tauziehen: Chemie - EduGames.uz', 'Chemie', 'Bild nicht verfügbar',
        'Andijon Polkasi', 'Traditionelle Hintergrundmelodie für den Unterricht.', 'Rhythmus', 'Rhythmischer Track für aktive Runden.',
        'Hintergrund', ['plain' => 'Schlicht', 'classroom' => 'Klassenzimmer', 'meadow' => 'Grüne Wiese', 'ocean' => 'Unterwasserwelt', 'space' => 'Weltraum', 'forest' => 'Wald', 'tulips' => 'Berge und Tulpen', 'samarkand' => 'Samarkand', 'courtyard' => 'Usbekischer Innenhof', 'khiva' => 'Abend in Chiwa', 'peacock' => 'Pfauengarten', 'steppe' => 'Steppe und Jurte', 'canyon' => 'Grand Canyon', 'tea' => 'Teehügel'], ['general' => 'Allgemein', 'national' => 'National'], 'Bewegter Hintergrund', 'Auf diesem Gerät ist Bewegung ausgeschaltet',
        'Mit einem Konto sind mehr Spiele kostenlos', 'Ein Konto hebt das Tageslimit auf, und Ihr Ergebnis in der Rangliste gehört dann zum Konto statt zu diesem Browser.',
        'Die kostenlosen Spiele für heute sind aufgebraucht', 'Ein Konto hebt das Tageslimit auf, und Ihr Ergebnis in der Rangliste gehört dann zum Konto statt zu diesem Browser.',
        'Für das Gastspiel sind Cookies nötig', 'Dieser Browser speichert nichts, was sich zählen lässt, daher lassen sich Gastrunden nicht erfassen. Mit einem Konto gibt es kein Tageslimit.',
        'Die kostenlosen Spiele erneuern sich um :time Uhr.', 'Als Gast weiterspielen',
        'Mit Google fortfahren', 'Konto erstellen', 'Ich habe bereits ein Konto',
    ]],
    'es' => ['es', [
        'Tira y afloja: Química - EduGames.uz', 'Química', 'Imagen no disponible',
        'Andijon polkasi', 'Melodía tradicional de fondo para clase.', 'Ritmo', 'Pista rítmica para rondas activas.',
        'Fondo', ['plain' => 'Sencillo', 'classroom' => 'Aula', 'meadow' => 'Prado verde', 'ocean' => 'Mundo submarino', 'space' => 'Espacio', 'forest' => 'Bosque', 'tulips' => 'Montañas y tulipanes', 'samarkand' => 'Samarcanda', 'courtyard' => 'Patio uzbeko', 'khiva' => 'Atardecer en Jiva', 'peacock' => 'Jardín del pavo real', 'steppe' => 'Estepa y yurta', 'canyon' => 'Gran Cañón', 'tea' => 'Colinas de té'], ['general' => 'Generales', 'national' => 'Nacionales'], 'Fondo en movimiento', 'El movimiento está desactivado en este dispositivo',
        'Con una cuenta hay más juegos gratuitos', 'Una cuenta quita el límite diario y tu resultado en la tabla queda ligado a la cuenta en lugar de a este navegador.',
        'Los juegos gratuitos de hoy se han agotado', 'Una cuenta quita el límite diario y tu resultado en la tabla queda ligado a la cuenta en lugar de a este navegador.',
        'Para jugar como invitado hacen falta cookies', 'Este navegador no guarda nada que se pueda contar, así que las rondas de invitado no se registran. Con una cuenta no hay límite diario.',
        'Los juegos gratuitos se renuevan a las :time.', 'Seguir jugando como invitado',
        'Continuar con Google', 'Crear una cuenta', 'Ya tengo una cuenta',
    ]],
]);

it('prints a guest window whose texts and links the page can replace', function (): void {
    Cache::flush();
    keepBrowserSession($this);
    guestQuotaConfig();

    foreach ([1, 2, 3] as $attempt) {
        guestQuotaStartArcadeRound($this)->assertOk();
    }

    $html = (string) $this->withHeader('User-Agent', 'Pest Test Browser')
        ->get('/ru/games/tug-of-war/chemistry')
        ->assertOk()
        ->getContent();
    $gate = tugDemoDictionaries($html)['ru']['page']['guestGate'];

    $window = (string) strstr($html, 'data-guest-gate ');

    foreach (['copy', 'state'] as $name) {
        preg_match('/data-'.$name.'="([^"]*)"/', $window, $matches);
        $printed[$name] = json_decode(html_entity_decode((string) ($matches[1] ?? ''), ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
    }

    expect($printed['copy'])->toBe($gate['copy'])
        ->and($printed['state']['blocked'])->toBeTrue()
        ->and($gate['urls'])->toBe([
            'google' => $printed['state']['google_url'],
            'register' => $printed['state']['register_url'],
            'login' => $printed['state']['login_url'],
        ])
        ->and($html)->toContain('<span data-guest-gate-google-label>Продолжить с Google</span>')
        ->toContain('<span data-guest-gate-register-label>Создать аккаунт</span>')
        ->toContain('<span data-guest-gate-login-label>У меня уже есть аккаунт</span>')
        ->toContain('<span data-guest-gate-dismiss-label>Продолжить как гость</span>');
});

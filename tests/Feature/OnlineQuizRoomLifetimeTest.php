<?php

use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function roomLifetimeReportFixture(User $owner, string $status): OnlineQuizSubject
{
    $subject = OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => 'Lifetime subject',
        'slug' => 'lifetime-subject-'.Str::random(8),
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'is_active' => true,
    ]);
    $now = now();

    DB::table('online_quiz_rooms')->insert([
        'room_pin' => '246810',
        'subject_id' => $subject->getKey(),
        'subject_name' => $subject->name,
        'host_user_id' => $owner->getKey(),
        'host_name' => 'Teacher',
        'status' => $status,
        'total_questions' => 5,
        'settings_snapshot' => '{}',
        'started_at' => $now->copy()->subMinutes(40),
        'ended_at' => $now->copy()->subMinutes(5),
        'created_at' => $now->copy()->subMinutes(40),
        'updated_at' => $now->copy()->subMinutes(5),
    ]);

    return $subject;
}

it('labels each room end reason in the reader locale on the reports page', function (string $status, string $label): void {
    $owner = User::factory()->create();
    $subject = roomLifetimeReportFixture($owner, $status);

    $this->actingAs($owner)
        ->get('/uz/games/online-quiz/subjects/'.$subject->getKey().'/reports')
        ->assertOk()
        ->assertSee('PIN 246810')
        ->assertSee($label);
})->with([
    'never started in time' => ['lobby_ttl', "O'z vaqtida boshlanmadi"],
    'host idle' => ['idle_timeout', "Boshlovchi faol bo'lmadi"],
    'three-hour cap' => ['hard_cap', 'Vaqt chegarasiga yetdi'],
    'legacy two-hour TTL' => ['room_ttl', 'Xona vaqti tugadi'],
    'replaced by a new room in another tab' => ['superseded', 'Boshlovchi boshqa xona ochdi'],
    'replaced by a new room in the same tab' => ['host_switched_room', 'Boshlovchi boshqa xona ochdi'],
]);

it('labels both ways a host replaces a room the same way and keeps the ru status column in one gender', function (): void {
    expect(Lang::get('online-quiz.manage.reports_status_host_switched_room', [], 'ru'))->toBe('Ведущий открыл другую комнату')
        ->and(Lang::get('online-quiz.manage.reports_status_lobby_ttl', [], 'ru'))->toBe('Не начато вовремя');

    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        expect(Lang::has('online-quiz.manage.reports_status_superseded', $locale, false))->toBeFalse($locale);
    }
});

it('carries the host expiry warnings in all five locales with their placeholders', function (): void {
    $placeholders = [
        'room_expiry_idle' => [':minutes'],
        'room_expiry_hard_cap' => [':minutes', ':hours'],
        'room_expiry_hard_cap_unknown' => [':minutes'],
        'room_expiry_lobby' => [':minutes'],
        'room_expiry_lobby_empty' => [':minutes'],
        'room_expiry_title' => [],
        'room_expiry_title_idle' => [],
        'room_expiry_title_lobby' => [],
        'room_keep_open' => [],
        'room_keep_open_failed' => [],
        'room_keep_open_done' => [],
    ];

    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        foreach ($placeholders as $key => $required) {
            expect(Lang::has('online-quiz.js.'.$key, $locale, false))->toBeTrue($locale.':'.$key);
            foreach ($required as $placeholder) {
                expect(Lang::get('online-quiz.js.'.$key, [], $locale))->toContain($placeholder);
            }
        }
        expect(Lang::get('online-quiz.js.room_expiry_idle', [], $locale))
            ->toContain(Lang::get('online-quiz.js.room_keep_open', [], $locale));
    }

    expect(Lang::get('online-quiz.js.room_expiry_idle', [], 'uz'))
        ->toBe("Siz anchadan beri harakat qilmadingiz. «Ochiq qoldirish» tugmasini bosing yoki o'yinni davom ettiring, aks holda u :minutes daqiqadan so'ng avtomatik yakunlanadi. Natijalar saqlanadi.")
        ->and(Lang::get('online-quiz.js.room_expiry_hard_cap', [], 'uz'))
        ->toBe("Xonalar ochilganidan :hours soat o'tgach yopiladi: bu o'yin :minutes daqiqadan so'ng avtomatik yakunlanadi. Natijalar saqlanadi.")
        ->and(Lang::get('online-quiz.js.room_expiry_lobby', [], 'uz'))
        ->toBe("O'yin hali boshlanmadi. Uni :minutes daqiqa ichida boshlang, aks holda xona avtomatik yopiladi.")
        ->and(Lang::get('online-quiz.js.room_expiry_title', [], 'uz'))->toBe('Vaqt chegarasi')
        ->and(Lang::get('online-quiz.js.room_keep_open', [], 'uz'))->toBe('Ochiq qoldirish')
        ->and(Lang::get('online-quiz.js.room_keep_open_failed', [], 'uz'))->toBe("Xonani ochiq qoldirib bo'lmadi. Qayta urinib ko'ring.")
        ->and(Lang::get('online-quiz.js.room_expiry_hard_cap', [], 'ru'))
        ->toBe('Комнаты закрываются через :hours ч после открытия: эта игра автоматически завершится через :minutes мин. Результаты сохранятся.')
        ->and(Lang::get('online-quiz.js.room_expiry_hard_cap_unknown', [], 'uz'))
        ->toBe("Xona vaqt chegarasiga yetmoqda: o'yin :minutes daqiqadan so'ng avtomatik yakunlanadi. Natijalar saqlanadi.")
        ->and(Lang::get('online-quiz.js.room_expiry_lobby_empty', [], 'uz'))
        ->toBe("Hali hech kim qo'shilmadi. PIN kod yoki QR kodni ulashing: o'yin :minutes daqiqa ichida boshlanmasa, xona avtomatik yopiladi.")
        ->and(Lang::get('online-quiz.js.room_expiry_lobby_empty', [], 'ru'))
        ->toBe('Пока никто не присоединился. Поделитесь PIN-кодом или QR-кодом: если игра не начнётся в течение :minutes мин., комната автоматически закроется.')
        ->and(Lang::get('online-quiz.js.room_expiry_title_idle', [], 'uz'))->toBe("Faollik yo'q")
        ->and(Lang::get('online-quiz.js.room_expiry_title_lobby', [], 'uz'))->toBe("O'yin boshlanmagan")
        ->and(Lang::get('online-quiz.js.room_keep_open_done', [], 'uz'))->toBe('Xona ochiq qoldirildi.');

    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        expect(Lang::get('online-quiz.js.room_expiry_title_idle', [], $locale))
            ->not->toBe(Lang::get('online-quiz.js.room_expiry_title', [], $locale))
            ->and(Lang::get('online-quiz.js.room_expiry_title_lobby', [], $locale))
            ->not->toBe(Lang::get('online-quiz.js.room_expiry_title', [], $locale));
    }
});

it('explains an automatic room end on the final screen in all five locales', function (): void {
    $keys = [
        'room_end_reason_lobby_ttl', 'room_end_reason_idle_timeout', 'room_end_reason_hard_cap',
        'room_end_reason_hard_cap_unknown', 'room_end_reason_new_room_host', 'room_closed',
        'room_end_reason_host_gone', 'room_end_reason_all_players_left',
    ];

    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        foreach ($keys as $key) {
            expect(Lang::has('online-quiz.js.'.$key, $locale, false))->toBeTrue($locale.':'.$key);
        }
        expect(Lang::get('online-quiz.js.room_end_reason_hard_cap', [], $locale))->toContain(':hours')
            ->and(Lang::get('online-quiz.js.room_end_reason_hard_cap_unknown', [], $locale))->not->toContain(':hours');
    }

    expect(Lang::get('online-quiz.js.room_end_reason_lobby_ttl', [], 'uz'))->toBe("O'yin o'z vaqtida boshlanmagani uchun xona avtomatik yopildi.")
        ->and(Lang::get('online-quiz.js.room_end_reason_idle_timeout', [], 'uz'))->toBe("Boshlovchi faol bo'lmagani uchun o'yin avtomatik yakunlandi. Natijalar saqlandi.")
        ->and(Lang::get('online-quiz.js.room_end_reason_hard_cap', [], 'uz'))->toBe("Xonalar ochilganidan :hours soat o'tgach yopilgani uchun o'yin avtomatik yakunlandi. Natijalar saqlandi.")
        ->and(Lang::get('online-quiz.js.room_end_reason_hard_cap_unknown', [], 'uz'))->toBe("Xona vaqt chegarasiga yetgani uchun o'yin avtomatik yakunlandi. Natijalar saqlandi.")
        ->and(Lang::get('online-quiz.js.room_end_reason_new_room_host', [], 'uz'))->toBe('Siz yangi xona ochdingiz, shuning uchun bu xona yopildi.')
        ->and(Lang::get('online-quiz.js.room_closed', [], 'uz'))->toBe('Boshlovchi yangi xona ochdi, shuning uchun bu sessiya yakunlandi.')
        ->and(Lang::get('online-quiz.js.room_end_reason_host_gone', [], 'uz'))->toBe("Boshlovchi chiqib ketdi yoki aloqasi uzildi, shuning uchun o'yin yakunlandi. Natijalar saqlandi.")
        ->and(Lang::get('online-quiz.js.room_end_reason_all_players_left', [], 'uz'))->toBe("Barcha o'yinchilar chiqib ketgani uchun o'yin yakunlandi. Natijalar saqlandi.")
        ->and(Lang::get('online-quiz.js.room_end_reason_hard_cap', ['hours' => 3], 'ru'))->toBe('Игра завершилась автоматически: комнаты закрываются через 3 ч после открытия. Результаты сохранены.')
        ->and(Lang::get('online-quiz.js.room_end_reason_host_gone', [], 'ru'))->toBe('Ведущий вышел или потерял соединение, поэтому игра завершилась. Результаты сохранены.');
});

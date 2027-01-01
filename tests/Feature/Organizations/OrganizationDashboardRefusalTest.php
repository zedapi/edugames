<?php

use App\Exceptions\Organizations\SeatConflictException;
use App\Models\User;
use App\Services\Organizations\SeatService;
use App\Support\RecentAuthentication;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    config()->set('organizations.enabled', true);
});

it('says why a waiting place could not be opened at once', function (): void {
    $school = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($school, 6);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($school, $teacher, ['seat_status' => 'pending_personal_expiry', 'held_seat_user_id' => $teacher->getKey()]);
    $school->forceFill(['status' => 'suspended'])->save();

    $this->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])->actingAs($teacher)
        ->from('/uz/dashboard')->followingRedirects()
        ->post('/uz/organizations/seat/activate', ['member' => $member->getKey()])
        ->assertOk()
        ->assertSee(__('organization.teacher.reserved_action'))
        ->assertSeeInOrder(['role="alert"', __('organization.errors.licence_inactive')], false);
});

it('reads a refused place out and tells a teacher whom to ask', function (string $locale, string $words): void {
    config()->set('profile.country_prompt.enabled', false);
    $school = OrganizationTestSupport::organization();
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($school, $teacher, ['seat_status' => 'pending_personal_expiry', 'held_seat_user_id' => $teacher->getKey()]);

    $html = html_entity_decode((string) $this->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])->actingAs($teacher)
        ->from('/'.$locale.'/dashboard')->followingRedirects()
        ->post('/'.$locale.'/organizations/seat/activate', ['member' => $member->getKey()])
        ->assertOk()->getContent(), ENT_QUOTES);
    preg_match('/<div role="alert"(.*?)class=.*?<\/svg>\s*<span[^>]*>(.*?)<\/span>/s', $html, $alert);

    expect($alert[1])->toContain('tabindex="-1"')
        ->toContain('x-data x-init="$nextTick(() => $el.focus())"')
        ->and($alert[2])->toBe($words)
        ->and((string) $this->get('/'.$locale.'/dashboard')->getContent())->not->toContain('<div role="alert" tabindex="-1"');
})->with([
    ['uz', 'Litsenziya faol emas. Maktabingiz administratoriga murojaat qiling.'],
    ['ru', 'Лицензия неактивна. Обратитесь к администратору вашей школы.'],
    ['en', "The licence is not active. Contact your school's administrator."],
    ['de', 'Die Lizenz ist nicht aktiv. Wenden Sie sich an die Administration Ihrer Schule.'],
    ['es', 'La licencia no está activa. Póngase en contacto con el administrador de su escuela.'],
]);

it('leaves the focus to the question for the country that lies over a refused place', function (): void {
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member(OrganizationTestSupport::organization(), $teacher, ['seat_status' => 'pending_personal_expiry', 'held_seat_user_id' => $teacher->getKey()]);

    $this->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])->actingAs($teacher)
        ->from('/uz/dashboard')->followingRedirects()
        ->post('/uz/organizations/seat/activate', ['member' => $member->getKey()])
        ->assertOk()
        ->assertViewHas('dashboardCountryPrompt.open', true)
        ->assertSee('Litsenziya faol emas.')
        ->assertDontSee('$el.focus()', false);
});

it('sends to the administrator only a person who is not one, and only for the licence and its places', function (string $reason, string $role, bool $sent): void {
    $person = User::factory()->create();
    $member = OrganizationTestSupport::member(OrganizationTestSupport::organization(), $person, ['role' => $role, 'seat_status' => 'pending_personal_expiry', 'held_seat_user_id' => $person->getKey()]);
    $this->partialMock(SeatService::class, fn ($seats) => $seats->shouldReceive('activate')->once()->andThrow(SeatConflictException::of($reason)));

    $page = $this->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])->actingAs($person)
        ->from('/uz/dashboard')->followingRedirects()
        ->post('/uz/organizations/seat/activate', ['member' => $member->getKey()])
        ->assertOk()
        ->assertSee(__('organization.errors.'.$reason));

    $sent ? $page->assertSee('Maktabingiz administratoriga murojaat qiling.') : $page->assertDontSee('Maktabingiz administratoriga murojaat qiling.');
})->with([
    'no licence' => ['licence_inactive', 'teacher', true],
    'no free place' => ['no_free_seat', 'teacher', true],
    'own plan renews' => ['provider_renewing', 'teacher', false],
    'an administrator' => ['licence_inactive', 'admin', false],
]);

it('brings a refused join code back to its field', function (string $case, string $code, string $message, bool $wrong): void {
    $teacher = User::factory()->create();
    $join = fn () => $this->actingAs($teacher)->from('/uz/dashboard')->post('/uz/organizations/join', ['join_code' => $code]);

    for ($try = 0; $try < ($case === 'address' ? 5 : ($case === 'person' ? 20 : 0)); $try++) {
        $this->withServerVariables(['REMOTE_ADDR' => $case === 'person' ? '10.0.0.'.$try : '10.0.0.1']);
        $join();
    }

    $this->withServerVariables(['REMOTE_ADDR' => $case === 'person' ? '10.0.1.1' : '10.0.0.1']);
    $join()->assertRedirect('/uz/dashboard');
    $html = html_entity_decode((string) $this->get('/uz/dashboard')->assertOk()->getContent(), ENT_QUOTES);
    preg_match('/<input id="dashboard-join-code".*?\/>/s', $html, $field);
    preg_match('/<p id="dashboard-join-code-error".*?<\/p>/s', $html, $error);

    expect($field[0])->toContain('value="'.$code.'"')
        ->toContain('autofocus')
        ->toContain('aria-describedby="dashboard-join-code-error"')
        ->and(str_contains($field[0], 'aria-invalid="true"'))->toBe($wrong)
        ->and($error[0])->toContain($message)
        ->and(str_contains($error[0], 'x-show'))->toBe($wrong)
        ->and(substr_count($html, $message))->toBe(1);

    expect((string) $this->get('/uz/dashboard')->getContent())->not->toContain('dashboard-join-code-error');
})->with([
    'wrong code' => ['code', 'wrong234', "Bu kod noto'g'ri.", true],
    'too short' => ['short', 'abc', 'kamida 6', true],
    'too many from the address' => ['address', 'WRONG234', "1 daqiqadan keyin qayta urinib ko'ring.", false],
    'too many from the person' => ['person', 'WRONG234', "60 daqiqadan keyin qayta urinib ko'ring.", false],
]);

it('keeps no more of a join code after too many attempts than its field takes', function (mixed $code, ?string $kept): void {
    $this->actingAs(User::factory()->create());

    for ($try = 0; $try < 20; $try++) {
        $this->post('/uz/organizations/join', ['join_code' => 'abc']);
    }

    $this->from('/uz/dashboard')->post('/uz/organizations/join', ['join_code' => $code])
        ->assertRedirect('/uz/dashboard')
        ->assertSessionHas('join_code_wait', true)
        ->assertSessionHasErrors('join_code');

    expect(session()->getOldInput('join_code'))->toBe($kept);
})->with([
    'as long as the field takes' => ['WRONG2345678', 'WRONG2345678'],
    'one character longer' => ['WRONG23456789', null],
    'a list' => [['WRONG234'], null],
]);

it('names the field of a join code that is too short', function (string $locale, string $words): void {
    $this->actingAs(User::factory()->create())->from('/'.$locale.'/dashboard')
        ->post('/'.$locale.'/organizations/join', ['join_code' => 'abc'])
        ->assertSessionHasErrors(['join_code' => $words]);
})->with([
    ['uz', "Qo'shilish kodi kamida 6 ta belgidan iborat bo'lishi kerak."],
    ['ru', 'Поле Код присоединения должно содержать не менее 6 символов.'],
    ['en', 'The Join code field must be at least 6 characters.'],
    ['de', 'Das Feld Beitrittscode muss mindestens 6 Zeichen enthalten.'],
    ['es', 'El campo Código de acceso debe tener al menos 6 caracteres.'],
]);

<?php

use App\Filament\Resources\Announcements\AnnouncementResource;
use App\Filament\Resources\Announcements\Pages\CreateAnnouncement;
use App\Filament\Resources\Announcements\Pages\EditAnnouncement;
use App\Models\Announcement;
use App\Models\AnnouncementDismissal;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function announcementRequestHeaders(): array
{
    return [
        'User-Agent' => 'Pest Test Browser',
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
        'X-Requested-With' => 'XMLHttpRequest',
        'Origin' => config('app.url'),
        'Referer' => config('app.url').'/uz/dashboard',
    ];
}

function createAnnouncement(array $attributes = []): Announcement
{
    return Announcement::query()->create([
        'type' => 'warning',
        'title' => ['uz' => 'Publik oferta yangilandi', 'ru' => 'Публичная оферта обновлена'],
        'body' => ['uz' => 'Tanishib chiqishingiz mumkin.'],
        'link_url' => '/uz/legal/offer',
        'link_label' => ['uz' => 'Ko\'rish'],
        'is_active' => true,
        'is_dismissible' => true,
        ...$attributes,
    ]);
}

it('renders an active announcement on the dashboard', function () {
    $user = User::factory()->create(['locale' => 'uz']);
    createAnnouncement();

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertSee('Publik oferta yangilandi')
        ->assertSee('Tanishib chiqishingiz mumkin.')
        ->assertSee('/uz/legal/offer', false)
        ->assertSee(__('dashboard.announcement_dismiss'));
});

/**
 * The banner renders `linkUrl` as a bare href, so an authority form that survives the allow-check
 * reaches the reader as a live off-origin link on an authenticated page. A row stored before the
 * check refused these forms is the input, which is why the model is written directly.
 */
it('drops an announcement link the browser would resolve against another origin', function (string $link): void {
    $user = User::factory()->create(['locale' => 'uz']);
    createAnnouncement(['link_url' => $link]);

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertSee('Publik oferta yangilandi')
        ->assertDontSee('evil.example', false);
})->with([
    'backslash authority' => '/\\evil.example/p',
    'tab before the slash authority' => "/\t/evil.example/p",
]);

it('renders the announcement in the viewer locale and falls back to the default locale', function () {
    $user = User::factory()->create(['locale' => 'ru']);
    createAnnouncement();

    $this->actingAs($user)
        ->get('/ru/dashboard')
        ->assertOk()
        ->assertSee('Публичная оферта обновлена')
        ->assertSee('Tanishib chiqishingiz mumkin.');
});

it('hides an announcement outside its scheduled window', function () {
    $user = User::factory()->create(['locale' => 'uz']);
    createAnnouncement(['starts_at' => now()->addDay()]);
    createAnnouncement([
        'title' => ['uz' => 'Muddati tugagan e\'lon'],
        'ends_at' => now()->subMinute(),
    ]);

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertDontSee('Publik oferta yangilandi')
        ->assertDontSee('Muddati tugagan e\'lon');
});

it('hides an inactive announcement', function () {
    $user = User::factory()->create(['locale' => 'uz']);
    createAnnouncement(['is_active' => false]);

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertDontSee('Publik oferta yangilandi');
});

it('never shows an announcement again once the user dismissed it', function () {
    $user = User::factory()->create(['locale' => 'uz']);
    $announcement = createAnnouncement();

    $this->actingAs($user)
        ->withHeaders(announcementRequestHeaders())
        ->post('/api/v1/me/announcements/'.$announcement->getKey().'/dismiss')
        ->assertOk()
        ->assertJsonPath('code', 'announcement_dismissed');

    expect(AnnouncementDismissal::query()->count())->toBe(1);

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertDontSee('Publik oferta yangilandi');
});

it('keeps the dismissal idempotent and scoped to the acting user', function () {
    $user = User::factory()->create(['locale' => 'uz']);
    $other = User::factory()->create(['locale' => 'uz']);
    $announcement = createAnnouncement();

    foreach (range(1, 2) as $ignored) {
        $this->actingAs($user)
            ->withHeaders(announcementRequestHeaders())
            ->post('/api/v1/me/announcements/'.$announcement->getKey().'/dismiss')
            ->assertOk();
    }

    expect(AnnouncementDismissal::query()->where('user_id', $user->getKey())->count())->toBe(1);

    $this->actingAs($other)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertSee('Publik oferta yangilandi');
});

it('rejects dismissing an announcement that is not dismissible', function () {
    $user = User::factory()->create(['locale' => 'uz']);
    $announcement = createAnnouncement(['is_dismissible' => false]);

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertSee('Publik oferta yangilandi')
        ->assertDontSee(__('dashboard.announcement_dismiss'));

    $this->actingAs($user)
        ->withHeaders(announcementRequestHeaders())
        ->post('/api/v1/me/announcements/'.$announcement->getKey().'/dismiss')
        ->assertStatus(403)
        ->assertJsonPath('code', 'announcement_not_dismissible');

    expect(AnnouncementDismissal::query()->count())->toBe(0);
});

it('requires authentication to dismiss an announcement', function () {
    $announcement = createAnnouncement();

    $this->withHeaders(announcementRequestHeaders())
        ->post('/api/v1/me/announcements/'.$announcement->getKey().'/dismiss')
        ->assertStatus(401);

    expect(AnnouncementDismissal::query()->count())->toBe(0);
});

it('renders the admin announcement pages for a superadmin only', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->admin()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $announcement = createAnnouncement();

    $this->actingAs($superadmin, 'admin')
        ->get('/admin/announcements')
        ->assertOk()
        ->assertSee('Publik oferta yangilandi', false);

    $this->actingAs($superadmin, 'admin')
        ->get('/admin/announcements/'.$announcement->getKey().'/edit')
        ->assertOk()
        ->assertSee(__('admin.announcements.is_dismissible'), false)
        ->assertSee(__('admin.translation.action'), false)
        ->assertSee('Publik oferta yangilandi', false);

    $this->actingAs(User::factory()->admin()->create(), 'admin')
        ->get('/admin/announcements')
        ->assertForbidden();
});

it('saves locale-keyed form state through the Filament create page', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->admin()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($superadmin, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(CreateAnnouncement::class)
        ->fillForm([
            'translations' => [
                'uz' => ['title' => 'Yangi e\'lon', 'body' => 'Qisqa matn', 'link_label' => 'Ko\'rish'],
                'en' => ['title' => 'New announcement', 'body' => '', 'link_label' => ''],
            ],
            'type' => 'danger',
            'link_url' => '/uz/pricing',
            'is_active' => true,
            'is_dismissible' => false,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $announcement = Announcement::query()->latest('id')->firstOrFail();

    expect($announcement->type)->toBe('danger')
        ->and($announcement->is_dismissible)->toBeFalse()
        ->and($announcement->title)->toBe(['uz' => 'Yangi e\'lon', 'en' => 'New announcement'])
        ->and($announcement->body)->toBe(['uz' => 'Qisqa matn'])
        ->and($announcement->link_label)->toBe(['uz' => 'Ko\'rish'])
        ->and($announcement->created_by)->toBe($superadmin->getKey());
});

it('keeps every locale when the Filament edit page is saved untouched', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->admin()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($superadmin, 'admin');
    Filament::setCurrentPanel('admin');

    $announcement = createAnnouncement();

    Livewire::test(EditAnnouncement::class, ['record' => $announcement->getKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = $announcement->fresh();

    expect($fresh->title)->toBe(['uz' => 'Publik oferta yangilandi', 'ru' => 'Публичная оферта обновлена'])
        ->and($fresh->body)->toBe(['uz' => 'Tanishib chiqishingiz mumkin.'])
        ->and($fresh->link_label)->toBe(['uz' => 'Ko\'rish'])
        ->and($fresh->link_url)->toBe('/uz/legal/offer');
});

it('round-trips locale-keyed announcement form state', function () {
    $announcement = createAnnouncement();

    $filled = AnnouncementResource::formTranslations($announcement);

    expect($filled['uz']['title'])->toBe('Publik oferta yangilandi')
        ->and($filled['ru']['title'])->toBe('Публичная оферта обновлена')
        ->and($filled['en']['title'])->toBe('')
        ->and($filled['uz']['body'])->toBe('Tanishib chiqishingiz mumkin.');

    $filled['en']['title'] = 'Public offer updated';
    $filled['de']['title'] = '   ';

    $normalized = AnnouncementResource::normalizeFormData([
        'translations' => $filled,
        'type' => 'nonsense',
        'link_url' => '  /uz/legal/offer  ',
    ]);

    expect($normalized)->not->toHaveKey('translations')
        ->and($normalized['type'])->toBe('info')
        ->and($normalized['link_url'])->toBe('/uz/legal/offer')
        ->and($normalized['title'])->toBe([
            'uz' => 'Publik oferta yangilandi',
            'ru' => 'Публичная оферта обновлена',
            'en' => 'Public offer updated',
        ])
        ->and($normalized['body'])->toBe(['uz' => 'Tanishib chiqishingiz mumkin.']);
});

it('restricts announcement management to superadmins', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));

    $staff = User::factory()->admin()->create();
    $member = User::factory()->create();
    $announcement = createAnnouncement();

    expect(Gate::forUser($superadmin)->allows('create', Announcement::class))->toBeTrue()
        ->and(Gate::forUser($superadmin)->allows('update', $announcement))->toBeTrue()
        ->and(Gate::forUser($staff)->allows('viewAny', Announcement::class))->toBeFalse()
        ->and(Gate::forUser($staff)->allows('update', $announcement))->toBeFalse()
        ->and(Gate::forUser($member)->allows('viewAny', Announcement::class))->toBeFalse();
});

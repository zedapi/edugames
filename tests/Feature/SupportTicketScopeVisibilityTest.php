<?php

use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\SupportTicketService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('broadcasting.default', 'null');
    $this->seed(RolesAndPermissionsSeeder::class);
});

it('shows a staff member their own ticket on the default support list', function () {
    $staff = User::factory()->admin()->create();
    $customer = User::factory()->create();
    $service = app(SupportTicketService::class);

    $ownTicket = $service->createTicket($staff, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Xodimning shaxsiy murojaati',
        'message' => 'Shaxsiy hisobim boyicha savol.',
        'attachments' => [],
    ]);

    $service->createTicket($customer, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Mijoz murojaati',
        'message' => 'Mijozdan kelgan savol.',
        'attachments' => [],
    ]);

    expect(SupportTicket::query()->where('assigned_admin_id', $staff->getKey())->count())->toBe(0);

    $response = $this->actingAs($staff)->get('/uz/support')->assertOk();

    expect($response->viewData('tickets')->pluck('id')->all())
        ->toContain($ownTicket->getKey());

    $response->assertSee($ownTicket->number, false);
});

it('keeps every scope tab on the page when one of them is empty', function () {
    $staff = User::factory()->admin()->create();
    $service = app(SupportTicketService::class);

    $service->createTicket($staff, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Xodimning shaxsiy murojaati',
        'message' => 'Shaxsiy hisobim boyicha savol.',
        'attachments' => [],
    ]);

    $response = $this->actingAs($staff)->get('/uz/support?scope=assigned')->assertOk();

    expect($response->viewData('scopeCounts'))->toMatchArray(['assigned' => 0, 'mine' => 1, 'all' => 1]);

    $response->assertSee(__('support.tabs.all'), false);
    $response->assertSee(__('support.tabs.mine'), false);
    $response->assertSee(__('support.tabs.assigned'), false);
});

it('keeps the support queue out of the account support list', function () {
    $staff = User::factory()->admin()->create();
    $stranger = User::factory()->create();
    $service = app(SupportTicketService::class);

    $ownTicket = $service->createTicket($staff, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Xodimning shaxsiy murojaati',
        'message' => 'Shaxsiy hisobim boyicha savol.',
        'attachments' => [],
    ]);

    $assignedTicket = $service->createTicket($stranger, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Biriktirilgan murojaat',
        'message' => 'Bu murojaat xodimga biriktirilgan.',
        'attachments' => [],
    ]);

    $strangerTicket = $service->createTicket($stranger, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Begona murojaat',
        'message' => 'Bu murojaat hech kimga biriktirilmagan.',
        'attachments' => [],
    ]);

    $rival = User::factory()->admin()->create();
    $rivalTicket = $service->createTicket($stranger, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Raqibga biriktirilgan murojaat',
        'message' => 'Bu murojaat boshqa xodimga biriktirilgan.',
        'attachments' => [],
    ]);

    $service->assignTo($staff, $assignedTicket, $staff);
    // A rival assignment is what separates `assigned_admin_id = me` from `is not null`;
    // without it the scope query cannot be told from one that returns the whole queue.
    $service->assignTo($rival, $rivalTicket, $rival);

    expect($staff->can('viewAny', SupportTicket::class))->toBeTrue();

    $response = $this->actingAs($staff)->get('/uz/support')->assertOk();
    $listed = $response->viewData('tickets')->pluck('id')->all();

    expect($listed)->toContain($ownTicket->getKey())
        ->and($listed)->toContain($assignedTicket->getKey())
        ->and($listed)->not->toContain($strangerTicket->getKey())
        ->and($listed)->not->toContain($rivalTicket->getKey())
        ->and($response->viewData('scopeCounts')['all'])->toBe(2)
        ->and($response->viewData('scopeCounts')['assigned'])->toBe(1)
        // The notification bell repeats every staff ticket subject in the app shell,
        // so the paginator, not the rendered page, is where absence is provable.
        ->and($response->viewData('tickets')->total())->toBe(2);

    // The ticket number appears only in the list markup, never in a thread notification,
    // so it is the one channel that can show the queue leaking onto the rendered page.
    $response->assertDontSee($strangerTicket->number, false);
    $response->assertDontSee($rivalTicket->number, false);
});

it('keeps a support scope a user may not use out of reach', function () {
    $customer = User::factory()->create();
    $other = User::factory()->create();
    $service = app(SupportTicketService::class);

    $service->createTicket($other, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Boshqa foydalanuvchi murojaati',
        'message' => 'Bu murojaat boshqa odamniki.',
        'attachments' => [],
    ]);

    $response = $this->actingAs($customer)->get('/uz/support?scope=all')->assertOk();

    expect($response->viewData('scope'))->toBe('mine')
        ->and($response->viewData('tickets')->total())->toBe(0);
});

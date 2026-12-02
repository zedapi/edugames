<?php

use App\Filament\Resources\SupportCannedReplies\Pages\ManageSupportCannedReplies;
use App\Models\SupportCannedReply;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\SupportTicketService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->requester = User::factory()->create();
    $this->staff = User::factory()->create();
    $this->staff->givePermissionTo([
        config('admin.permissions.admin_access'),
        config('admin.permissions.support_reply'),
    ]);
    $this->viewer = User::factory()->create();
    $this->viewer->givePermissionTo([
        config('admin.permissions.admin_access'),
        config('admin.permissions.support_view'),
    ]);

    $this->ticket = app(SupportTicketService::class)->createTicket($this->requester, [
        'category' => SupportTicket::CATEGORY_ACCOUNT,
        'subject' => 'Where is my game',
        'message' => 'I cannot find the game I made.',
        'attachments' => [],
    ]);

    SupportCannedReply::query()->create(['title' => 'Mening oyinlarim', 'body' => "CANNED-BODY-ACTIVE first line\nsecond line", 'is_active' => true]);
    SupportCannedReply::query()->create(['title' => 'Eski javob', 'body' => 'CANNED-BODY-INACTIVE', 'is_active' => false]);
});

function supportTicketPath(SupportTicket $ticket): string
{
    return '/uz/support/'.$ticket->public_id;
}

it('gives a support.reply holder the active quick replies and the picker button', function (): void {
    $this->actingAs($this->staff)->get(supportTicketPath($this->ticket))
        ->assertOk()
        ->assertSee(__('support.canned_replies.open'))
        ->assertSee('Mening oyinlarim')
        ->assertSee('CANNED-BODY-ACTIVE', false)
        ->assertDontSee('CANNED-BODY-INACTIVE', false)
        ->assertDontSee('Eski javob');
});

it('never sends quick replies to the ticket requester, who may reply but is not staff', function (): void {
    expect($this->requester->can('reply', $this->ticket))->toBeTrue();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $html = $this->actingAs($this->requester)->get(supportTicketPath($this->ticket))->assertOk()->getContent();
    $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
    DB::disableQueryLog();

    $json = $this->actingAs($this->requester)->getJson(supportTicketPath($this->ticket).'/messages')->assertOk()->getContent();

    expect($html)->not->toContain('Mening oyinlarim')
        ->not->toContain('CANNED-BODY-ACTIVE')
        ->not->toContain(e(__('support.canned_replies.open')))
        ->not->toContain('x-ref="cannedToggle"')
        ->and($json)->not->toContain('CANNED-BODY')
        ->and($queries)->not->toContain('support_canned_replies');
});

it('holds every quick reply ability to support.reply', function (): void {
    $reply = SupportCannedReply::query()->firstOrFail();

    foreach (['viewAny', 'create', 'deleteAny'] as $ability) {
        expect($this->staff->can($ability, SupportCannedReply::class))->toBeTrue($ability)
            ->and($this->viewer->can($ability, SupportCannedReply::class))->toBeFalse($ability)
            ->and($this->requester->can($ability, SupportCannedReply::class))->toBeFalse($ability);
    }

    foreach (['view', 'update', 'delete'] as $ability) {
        expect($this->staff->can($ability, $reply))->toBeTrue($ability)
            ->and($this->viewer->can($ability, $reply))->toBeFalse($ability);
    }
});

it('opens the admin list only to a support.reply holder', function (): void {
    $this->actingAs($this->staff, 'admin')->get('/admin/support-canned-replies')->assertOk()->assertSee('Mening oyinlarim');
    $this->actingAs($this->viewer, 'admin')->get('/admin/support-canned-replies')->assertForbidden();
});

it('creates a quick reply from the admin panel and records its author', function (): void {
    $this->actingAs($this->staff, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(ManageSupportCannedReplies::class)
        ->callAction('create', ['title' => 'Tolov', 'body' => 'Tolov haqida javob', 'is_active' => true])
        ->assertHasNoActionErrors();

    expect(SupportCannedReply::query()->where('title', 'Tolov')->value('created_by_id'))->toBe($this->staff->getKey());
});

it('rejects an over-long quick reply', function (): void {
    $this->actingAs($this->staff, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(ManageSupportCannedReplies::class)
        ->callAction('create', ['title' => str_repeat('a', SupportCannedReply::TITLE_MAX_LENGTH + 1), 'body' => str_repeat('b', SupportCannedReply::BODY_MAX_LENGTH + 1)])
        ->assertHasActionErrors(['title' => 'max', 'body' => 'max']);
});

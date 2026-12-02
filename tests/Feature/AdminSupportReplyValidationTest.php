<?php

use App\Filament\Resources\SupportTickets\Pages\ListSupportTickets;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($this->admin, 'admin');
    Filament::setCurrentPanel('admin');

    $this->ticket = SupportTicket::query()->create([
        'public_id' => 'sup-reply-guard-001',
        'user_id' => User::factory()->create()->getKey(),
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Reply guard',
        'status' => SupportTicket::STATUS_NEW,
        'locale' => 'uz',
        'last_message_at' => now(),
    ]);
});

it('shows an inline error on the reply form instead of failing silently on an empty reply', function (): void {
    Livewire::test(ListSupportTickets::class)
        ->callAction(TestAction::make('reply')->table($this->ticket), ['message' => ''])
        ->assertHasActionErrors(['message' => 'required']);

    expect(SupportMessage::query()->where('ticket_id', $this->ticket->getKey())->count())->toBe(0);
});

it('still accepts a staff reply that carries a message', function (): void {
    Livewire::test(ListSupportTickets::class)
        ->callAction(TestAction::make('reply')->table($this->ticket), ['message' => 'Muammo hal qilindi.'])
        ->assertHasNoActionErrors();

    expect(SupportMessage::query()->where('ticket_id', $this->ticket->getKey())->count())->toBe(1);
});

it('opens a ticket on the public host rather than the panel host', function (): void {
    config(['app.public_url' => 'https://edugames.test']);

    Livewire::test(ListSupportTickets::class)
        ->assertActionHasUrl(TestAction::make('open')->table($this->ticket), 'https://edugames.test/uz/support/sup-reply-guard-001');
});

it('hides the staff reply actions from a panel user who may read but not answer support', function (): void {
    $reader = User::factory()->create();
    $reader->givePermissionTo([
        config('admin.permissions.admin_access'),
        config('admin.permissions.support_view'),
    ]);
    $ownTicket = SupportTicket::query()->create([
        'public_id' => 'sup-reply-guard-002',
        'user_id' => $reader->getKey(),
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Own ticket',
        'status' => SupportTicket::STATUS_NEW,
        'locale' => 'uz',
        'last_message_at' => now(),
    ]);

    expect($reader->can('reply', $ownTicket))->toBeTrue();

    $this->actingAs($reader->fresh(), 'admin');

    Livewire::test(ListSupportTickets::class)
        ->assertActionHidden(TestAction::make('reply')->table($ownTicket));

    $reader->givePermissionTo(config('admin.permissions.support_reply'));
    $this->actingAs($reader->fresh(), 'admin');

    Livewire::test(ListSupportTickets::class)
        ->assertActionVisible(TestAction::make('reply')->table($ownTicket));
});

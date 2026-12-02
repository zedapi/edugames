<?php

use App\Filament\Resources\ContactMessages\Pages\ListContactMessages;
use App\Models\ContactMessage;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->message = ContactMessage::create([
        'uuid' => (string) Str::uuid(),
        'name' => 'Malika Karimova',
        'email' => 'sender@example.com',
        'message' => 'Salom, savolim bor edi.',
        'locale' => 'uz',
    ]);

    $this->viewer = User::factory()->create();
    $this->viewer->givePermissionTo([
        config('admin.permissions.admin_access'),
        config('admin.permissions.support_view'),
    ]);

    $this->replier = User::factory()->create();
    $this->replier->givePermissionTo([
        config('admin.permissions.admin_access'),
        config('admin.permissions.support_reply'),
    ]);

    $this->bystander = User::factory()->create();
    $this->bystander->givePermissionTo(config('admin.permissions.admin_access'));

    $this->operator = User::factory()->create();
    $this->operator->assignRole(config('admin.roles.operator'));
});

it('opens the list and the message to a support.view holder', function (): void {
    $this->actingAs($this->viewer, 'admin')
        ->get('/admin/contact-messages')
        ->assertOk()
        ->assertSee('Malika Karimova');

    $this->actingAs($this->viewer, 'admin')
        ->get('/admin/contact-messages/'.$this->message->getKey())
        ->assertOk()
        ->assertSee('Salom, savolim bor edi.');
});

it('refuses the list and the message to a panel user without a support permission', function (): void {
    expect($this->bystander->hasAdminAccess())->toBeTrue();

    $this->actingAs($this->bystander, 'admin')
        ->get('/admin/contact-messages')
        ->assertForbidden();

    $this->actingAs($this->bystander, 'admin')
        ->get('/admin/contact-messages/'.$this->message->getKey())
        ->assertForbidden();
});

it('never grants bulk deletion to support staff and renders no bulk delete action', function (): void {
    expect($this->operator->can('deleteAny', ContactMessage::class))->toBeFalse()
        ->and($this->replier->can('deleteAny', ContactMessage::class))->toBeFalse();

    $this->actingAs($this->operator, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(ListContactMessages::class)
        ->assertCanSeeTableRecords([$this->message])
        ->assertTableBulkActionDoesNotExist('delete');
});

it('holds markHandled to support.reply', function (): void {
    Filament::setCurrentPanel('admin');

    expect($this->viewer->can('update', $this->message))->toBeFalse();

    $this->actingAs($this->viewer, 'admin');

    Livewire::test(ListContactMessages::class)
        ->assertActionHidden(TestAction::make('markHandled')->table($this->message))
        ->mountAction(TestAction::make('markHandled')->table($this->message))
        ->assertActionNotMounted()
        ->callMountedAction();

    expect($this->message->fresh()->handled_at)->toBeNull();

    $this->actingAs($this->replier, 'admin');

    Livewire::test(ListContactMessages::class)
        ->callAction(TestAction::make('markHandled')->table($this->message));

    $handled = $this->message->fresh();

    expect($handled->handled_at)->not->toBeNull()
        ->and($handled->handled_by_id)->toBe($this->replier->id);
});

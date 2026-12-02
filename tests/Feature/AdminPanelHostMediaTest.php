<?php

use App\Models\MediaAsset;
use App\Models\Profile;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\SupportTicketService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

const MEDIA_PANEL_HOST = 'admin.edugames.test';

beforeEach(function (): void {
    config()->set('broadcasting.default', 'null');
    $this->seed(RolesAndPermissionsSeeder::class);
});

function hostMediaPanelAdmin(): User
{
    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    return $admin;
}

function hostMediaSignedIntoPanelOnly(User $admin): void
{
    test()->actingAs($admin, 'admin');
    auth()->shouldUse('web');
}

function hostMediaTicketAttachmentUrl(): string
{
    Storage::fake('local');

    $ticket = app(SupportTicketService::class)->createTicket(User::factory()->create(), [
        'category' => SupportTicket::CATEGORY_ACCOUNT,
        'subject' => 'Akkaunt muammosi',
        'message' => 'Ilova bilan murojaat.',
        'attachments' => [UploadedFile::fake()->create('evidence.txt', 1, 'text/plain')],
    ]);

    $attachment = $ticket->messages()->firstOrFail()->attachments()->firstOrFail();

    return app(SupportTicketService::class)->presentAttachment($attachment)['url'];
}

function hostMediaAvatarOf(User $user): MediaAsset
{
    Storage::disk('local')->put('avatars/'.$user->getKey().'/avatar.webp', 'avatar');

    $asset = MediaAsset::query()->create([
        'user_id' => $user->getKey(),
        'disk' => 'local',
        'path' => 'avatars/'.$user->getKey().'/avatar.webp',
        'original_name' => 'avatar.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 6,
        'kind' => 'avatar',
    ]);

    Profile::query()->create([
        'user_id' => $user->getKey(),
        'avatar_media_id' => $asset->getKey(),
        'display_name' => $user->name,
        'locale' => 'uz',
    ]);

    return $asset;
}

it('serves a ticket attachment to a panel admin on the panel hostname', function (): void {
    config(['admin.panel.domain' => MEDIA_PANEL_HOST]);
    $url = hostMediaTicketAttachmentUrl();

    hostMediaSignedIntoPanelOnly(hostMediaPanelAdmin());

    $this->get('http://'.MEDIA_PANEL_HOST.$url)
        ->assertOk();
});

it('serves a ticket attachment to a panel admin on a single-host layout', function (): void {
    config(['admin.panel.domain' => null]);
    $url = hostMediaTicketAttachmentUrl();

    hostMediaSignedIntoPanelOnly(hostMediaPanelAdmin());

    $this->get($url)
        ->assertOk();
});

it('serves a user avatar to a panel admin on the panel hostname', function (): void {
    config(['admin.panel.domain' => MEDIA_PANEL_HOST]);
    Storage::fake('local');
    $user = User::factory()->create();
    $asset = hostMediaAvatarOf($user);

    hostMediaSignedIntoPanelOnly(hostMediaPanelAdmin());

    $this->get('http://'.MEDIA_PANEL_HOST.route('admin.users.avatar', ['user' => $user, 'mediaAsset' => $asset], false))
        ->assertOk();
});

it('keeps the admin avatar route closed to a signed-in account without user access', function (): void {
    Storage::fake('local');
    $user = User::factory()->create();
    $asset = hostMediaAvatarOf($user);

    $this->actingAs(User::factory()->create())
        ->get(route('admin.users.avatar', ['user' => $user, 'mediaAsset' => $asset], false))
        ->assertForbidden();
});

it('sends a guest on the panel hostname to the panel login, not the public one', function (): void {
    config([
        'admin.panel.domain' => MEDIA_PANEL_HOST,
        'admin.panel.path' => '',
        'admin.panel.id' => 'not-a-registered-panel',
        'app.url' => 'https://edugames.test',
        'app.public_url' => 'https://edugames.test',
    ]);
    $url = hostMediaTicketAttachmentUrl();

    $this->get('http://'.MEDIA_PANEL_HOST.$url)
        ->assertRedirect('https://'.MEDIA_PANEL_HOST.'/login');
});

it('keeps sending a guest on the app hostname to the public login', function (): void {
    config(['admin.panel.domain' => MEDIA_PANEL_HOST]);
    $url = hostMediaTicketAttachmentUrl();

    $this->get($url)->assertRedirect('/uz/login');
});

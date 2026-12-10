<?php

use App\Models\ReadingPassage;
use App\Models\User;
use App\Services\Reading\ReadingPassageText;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
});

function readingAdmin(): User
{
    $admin = User::factory()->admin()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    return $admin->fresh();
}

function adminPassage(array $overrides = []): ReadingPassage
{
    $body = "Bir kuni kichkina quyon ormonga chiqdi va do'stlarini qidirdi.";

    return ReadingPassage::query()->create(array_merge([
        'public_id' => (string) Str::uuid(),
        'title' => 'Quyon',
        'language' => 'uz',
        'body' => $body,
        'word_count' => ReadingPassageText::wordCount($body),
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
    ], $overrides));
}

it('lists the passages for an administrator and refuses an account without the content permission', function (): void {
    adminPassage();

    $this->actingAs(readingAdmin(), 'admin')->get('/admin/reading-passages')->assertOk();

    $withoutPermission = User::factory()->admin()->create();
    $withoutPermission->syncRoles([]);

    $this->actingAs($withoutPermission->fresh(), 'admin')->get('/admin/reading-passages')->assertForbidden();
});

it('refuses the passages list for a signed-in reader on the web guard', function (): void {
    $this->actingAs(User::factory()->create())->get('/admin/reading-passages')->assertRedirect();
});

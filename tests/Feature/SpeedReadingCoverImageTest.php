<?php

use App\Models\MediaAsset;
use App\Models\Plan;
use App\Models\ReadingPassage;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ReadingPassageEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
    $this->seed(PlansSeeder::class);
    Storage::fake('local');
});

function coverTeacher(): User
{
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $now = now();

    Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonths((int) $plan->duration_months)->endOfDay(),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth()->endOfDay(),
    ]);

    return $user;
}

function coverPassagePayload(array $overrides = []): array
{
    return array_merge([
        'title' => 'Kuzgi bog',
        'language' => 'uz',
        'grade_label' => '3-sinf',
        'body' => "Kuzda bog sarg'ayadi va daraxtlar barglarini to'kadi. Bolalar bog ichida yurib, tushgan barglarni yig'ishadi.",
        'visibility' => 'private',
    ], $overrides);
}

function cdnRefusesTheCover(): void
{
    $uuid = (string) Str::uuid();
    $accepted = ['data' => [
        'uuid' => $uuid,
        'type' => 'image',
        'status' => 'processing',
        'visibility' => 'public',
        'scan_status' => 'pending',
        'detected_mime_type' => 'image/webp',
        'preview_url' => null,
        'variants' => [],
        'width' => 640,
        'height' => 480,
        'created_at' => '2026-12-10T10:00:00Z',
        'unavailable_reason' => null,
    ]];

    $blocked = $accepted;
    $blocked['data']['status'] = 'failed';
    $blocked['data']['scan_status'] = 'clean';
    $blocked['data']['unavailable_reason'] = 'blocked';

    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.fail_open', false);
    config()->set('edugames.media.cdn.base_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    config()->set('edugames.media.cdn.poll_ready_attempts', 4);
    config()->set('edugames.media.cdn.poll_ready_sleep_ms', 10);

    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response($accepted, 201),
        'https://cdn.test/api/v1/media/*' => Http::sequence()->push($blocked, 200)->whenEmpty(Http::response($blocked, 200)),
    ]);
}

it('stores one cover with the passage and serves it to a reader who may open it', function (): void {
    $owner = coverTeacher();

    $this->actingAs($owner)->post('/uz/games/speed-reading', coverPassagePayload([
        'visibility' => 'public',
        'cover_image' => UploadedFile::fake()->image('muqova.png', 640, 480),
    ]))->assertSessionHasNoErrors();

    $passage = ReadingPassage::query()->firstOrFail();
    expect($passage->cover_media_id)->not->toBeNull();
    expect(MediaAsset::query()->whereKey($passage->cover_media_id)->firstOrFail()->kind)
        ->toBe(\App\Services\Reading\ReadingPassageService::COVER_IMAGE_KIND);

    $this->get('/uz/games/speed-reading/'.$passage->public_id.'/cover-image')
        ->assertOk()
        ->assertHeader('Cache-Control', 'immutable, max-age=86400, public');
});

it('keeps a private passage cover away from a guest and from another account', function (): void {
    $owner = coverTeacher();
    $stranger = coverTeacher();

    $this->actingAs($owner)->post('/uz/games/speed-reading', coverPassagePayload([
        'cover_image' => UploadedFile::fake()->image('muqova.png', 640, 480),
    ]))->assertSessionHasNoErrors();

    $passage = ReadingPassage::query()->firstOrFail();
    $url = '/uz/games/speed-reading/'.$passage->public_id.'/cover-image';

    $this->actingAs($owner)->get($url)->assertOk();
    $this->actingAs($stranger)->get($url)->assertNotFound();

    $this->post('/logout');
    $this->get($url)->assertNotFound();
});

it('replaces one cover with another and keeps no reference to the old asset', function (): void {
    $owner = coverTeacher();

    $this->actingAs($owner)->post('/uz/games/speed-reading', coverPassagePayload([
        'cover_image' => UploadedFile::fake()->image('birinchi.png', 640, 480),
    ]))->assertSessionHasNoErrors();

    $passage = ReadingPassage::query()->firstOrFail();
    $first = (int) $passage->cover_media_id;

    $this->actingAs($owner)->put('/uz/games/speed-reading/'.$passage->public_id, ReadingPassageEdit::opened($passage, coverPassagePayload([
        'cover_image' => UploadedFile::fake()->image('ikkinchi.png', 640, 480),
    ])))->assertSessionHasNoErrors();

    $second = (int) $passage->fresh()->cover_media_id;

    expect($second)->not->toBe($first);
    expect(MediaAsset::withTrashed()->whereKey($first)->exists())->toBeFalse();
});

it('removes the cover when the teacher asks for it', function (): void {
    $owner = coverTeacher();

    $this->actingAs($owner)->post('/uz/games/speed-reading', coverPassagePayload([
        'cover_image' => UploadedFile::fake()->image('muqova.png', 640, 480),
    ]))->assertSessionHasNoErrors();

    $passage = ReadingPassage::query()->firstOrFail();

    $this->actingAs($owner)->put('/uz/games/speed-reading/'.$passage->public_id, ReadingPassageEdit::opened($passage, coverPassagePayload([
        'remove_cover_image' => '1',
    ])))->assertSessionHasNoErrors();

    expect($passage->fresh()->cover_media_id)->toBeNull();
    $this->actingAs($owner)->get('/uz/games/speed-reading/'.$passage->public_id.'/cover-image')->assertNotFound();
});

it('names the field instead of answering 500 when the CDN refuses the cover', function (): void {
    cdnRefusesTheCover();
    $owner = coverTeacher();

    $this->actingAs($owner)
        ->post('/uz/games/speed-reading', coverPassagePayload([
            'cover_image' => UploadedFile::fake()->image('muqova.png', 640, 480),
        ]))
        ->assertStatus(302)
        ->assertSessionHasErrors('cover_image');

    expect(ReadingPassage::query()->count())->toBe(0);
});

it('lets the owner delete a passage and keeps it away from every reader afterwards', function (): void {
    $owner = coverTeacher();
    $stranger = coverTeacher();

    $this->actingAs($owner)->post('/uz/games/speed-reading', coverPassagePayload(['visibility' => 'public']))
        ->assertSessionHasNoErrors();
    $passage = ReadingPassage::query()->firstOrFail();

    $this->actingAs($stranger)->delete('/uz/games/speed-reading/'.$passage->public_id)->assertNotFound();
    expect(ReadingPassage::query()->whereKey($passage->getKey())->exists())->toBeTrue();

    $this->actingAs($owner)->delete('/uz/games/speed-reading/'.$passage->public_id)
        ->assertRedirect(route('games.speed-reading.hub', ['locale' => 'uz']));

    expect(ReadingPassage::query()->whereKey($passage->getKey())->exists())->toBeFalse();
    $this->actingAs($owner)->get('/uz/games/speed-reading/'.$passage->public_id)->assertNotFound();
});

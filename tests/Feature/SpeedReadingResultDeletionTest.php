<?php

use App\Jobs\DeleteSpeechRecording;
use App\Models\ReadingPassage;
use App\Models\ReadingProbe;
use App\Models\ReadingProbeTranscript;
use App\Models\User;
use App\Services\Auth\AdminImpersonationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    $this->withHeaders(trustedBrowserContextHeaders());
    config(['speech.key' => 'test-key', 'speech.records_url' => 'http://speech.test/v1/records']);
});

function savedReading(User $reader, ?string $requestId = null, ?ReadingPassage $passage = null): ReadingProbe
{
    $passage ??= ReadingPassage::query()->create([
        'public_id' => (string) Str::uuid(),
        'title' => 'Quyon',
        'language' => 'uz',
        'body' => 'Bir kuni kichkina quyon',
        'word_count' => 4,
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
    ]);

    return ReadingProbe::query()->create([
        'public_id' => (string) Str::uuid(),
        'reading_passage_id' => $passage->getKey(),
        'user_id' => $reader->getKey(),
        'reader_name' => 'Ali',
        'words_read' => 4,
        'errors_count' => 0,
        'correct_count' => 4,
        'elapsed_seconds' => 10,
        'wcpm' => 24,
        'accuracy' => 100,
        'marks' => [],
        'marking_mode' => $requestId === null ? 'tap' : 'read_aloud',
        'speech_request_id' => $requestId,
        'started_at' => now()->subMinute(),
        'submitted_at' => now(),
    ]);
}

function queuedReadingRecordings(): array
{
    return Queue::pushed(DeleteSpeechRecording::class)->map(fn (DeleteSpeechRecording $job): string => $job->requestId)->all();
}

it('deletes one own result with its transcript and recording and keeps the others', function (): void {
    $reader = User::factory()->create();
    $probe = savedReading($reader, str_repeat('a', 32));
    $kept = savedReading($reader, str_repeat('b', 32));

    foreach ([$probe, $kept] as $saved) {
        ReadingProbeTranscript::query()->create(['reading_probe_id' => $saved->getKey(), 'text' => 'matn']);
    }

    $this->actingAs($reader)
        ->delete('/uz/games/speed-reading/history/'.$probe->public_id)
        ->assertRedirect('/uz/games/speed-reading/history')
        ->assertSessionHas('status', "O'qish natijasi o'chirildi.");

    expect(ReadingProbe::query()->pluck('id')->all())->toBe([$kept->getKey()])
        ->and(ReadingProbeTranscript::query()->pluck('reading_probe_id')->all())->toBe([$kept->getKey()])
        ->and(queuedReadingRecordings())->toBe([str_repeat('a', 32)]);
});

it('deletes a result whose passage was deleted', function (): void {
    $reader = User::factory()->create();
    $probe = savedReading($reader);
    $probe->passage()->firstOrFail()->delete();

    $this->actingAs($reader)
        ->delete('/uz/games/speed-reading/history/'.$probe->public_id)
        ->assertRedirect('/uz/games/speed-reading/history');

    expect(ReadingProbe::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('answers not found for the result of another account', function (): void {
    [$reader, $other] = User::factory()->count(2)->create()->all();
    $probe = savedReading($reader, str_repeat('a', 32));

    $this->actingAs($other)
        ->delete('/uz/games/speed-reading/history/'.$probe->public_id)
        ->assertNotFound();

    expect(ReadingProbe::query()->count())->toBe(1);
    Queue::assertNothingPushed();
});

it('keeps a result from the author of the passage it was read from', function (): void {
    [$reader, $author] = User::factory()->count(2)->create()->all();
    $probe = savedReading($reader);
    $probe->passage()->firstOrFail()->forceFill(['user_id' => $author->getKey()])->save();

    $this->actingAs($author)
        ->delete('/uz/games/speed-reading/history/'.$probe->public_id)
        ->assertNotFound();

    expect(ReadingProbe::query()->count())->toBe(1);
});

it('sends a guest to sign in instead of deleting', function (): void {
    $probe = savedReading(User::factory()->create());

    $this->delete('/uz/games/speed-reading/history/'.$probe->public_id)->assertRedirect('/uz/login');

    expect(ReadingProbe::query()->count())->toBe(1);
});

it('blocks the deletion while an administrator is acting as the reader', function (): void {
    [$admin, $reader] = User::factory()->count(2)->create()->all();
    $probe = savedReading($reader);

    $this->actingAs($reader)
        ->withSession([AdminImpersonationService::SESSION_IMPERSONATOR_ID => $admin->getKey()])
        ->delete('/uz/games/speed-reading/history/'.$probe->public_id)
        ->assertSessionHas('impersonation_blocked');

    expect(ReadingProbe::query()->count())->toBe(1);
});

it('queues no recording deletion while the recording service is not configured', function (string $setting): void {
    config([$setting => '']);
    $reader = User::factory()->create();
    $probe = savedReading($reader, str_repeat('a', 32));

    $this->actingAs($reader)->delete('/uz/games/speed-reading/history/'.$probe->public_id)->assertRedirect();

    expect(ReadingProbe::query()->count())->toBe(0);
    Queue::assertNothingPushed();
})->with(['speech.key', 'speech.records_url']);

it('offers the deletion beside each row in both history layouts', function (): void {
    $reader = User::factory()->create();
    $probe = savedReading($reader);
    $probe->passage()->firstOrFail()->delete();

    $page = $this->actingAs($reader)->get('/en/games/speed-reading/history')->assertOk()->getContent();
    $page = str_replace('\\/', '/', $page);

    expect(substr_count($page, '/en/games/speed-reading/history/'.$probe->public_id))->toBe(2)
        ->and($page)->toContain('Delete this reading?');
});

it('returns to the page of the deleted result while that page still has results', function (): void {
    $reader = User::factory()->create();
    $passage = savedReading($reader)->passage()->firstOrFail();

    foreach (range(1, 21) as $minute) {
        savedReading($reader, null, $passage)->forceFill(['submitted_at' => now()->subMinutes($minute)])->save();
    }

    $oldest = ReadingProbe::query()->orderBy('submitted_at')->pluck('public_id');

    $this->actingAs($reader)
        ->delete('/uz/games/speed-reading/history/'.$oldest[0].'?page=2')
        ->assertRedirect('/uz/games/speed-reading/history?page=2');

    $this->delete('/uz/games/speed-reading/history/'.$oldest[1].'?page=2')
        ->assertRedirect('/uz/games/speed-reading/history');
});

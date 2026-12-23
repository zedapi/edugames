<?php

use App\Jobs\DeleteSpeechRecording;
use App\Models\User;
use App\Services\Profile\AccountDeletionService;
use App\Services\Profile\AccountErasureService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

const RECORDING_KEY = 'sk_speech_00000000_test-secret-value';

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->seed(PlansSeeder::class);

    config([
        'speech.key' => RECORDING_KEY,
        'speech.records_url' => 'http://speech.test/v1/records',
        'edugames.account_deletion.enabled' => false,
        'edugames.account_deletion.fingerprint_secret' => 'account-fingerprint-test-secret',
        'edugames.account_deletion.fingerprint_key_version' => 1,
    ]);
});

function recordedPassage(User $owner, string $visibility): int
{
    return (int) DB::table('reading_passages')->insertGetId([
        'public_id' => (string) Str::uuid(),
        'user_id' => $owner->getKey(),
        'title' => $visibility,
        'language' => 'uz',
        'body' => 'matn',
        'visibility' => $visibility,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function recordedProbe(User $reader, int $passageId, ?string $requestId): void
{
    DB::table('reading_probes')->insert([
        'public_id' => (string) Str::uuid(),
        'reading_passage_id' => $passageId,
        'user_id' => $reader->getKey(),
        'words_read' => 1,
        'errors_count' => 0,
        'correct_count' => 1,
        'elapsed_seconds' => 1,
        'wcpm' => 60,
        'accuracy' => 100,
        'marks' => '[]',
        'speech_request_id' => $requestId,
        'started_at' => now(),
        'submitted_at' => now(),
    ]);
}

function queuedRecordingIds(): array
{
    return Queue::pushed(DeleteSpeechRecording::class)->map(fn (DeleteSpeechRecording $job): string => $job->requestId)->sort()->values()->all();
}

it('queues one delete per recording of the closed reader and none of another reader', function (): void {
    Queue::fake();
    [$teacher, $pupil] = User::factory()->count(2)->create()->all();
    $passage = recordedPassage($teacher, 'public');
    $mine = str_repeat('a', 32);
    recordedProbe($pupil, $passage, $mine);
    recordedProbe($pupil, $passage, $mine);
    recordedProbe($pupil, $passage, null);
    recordedProbe($teacher, $passage, str_repeat('b', 32));

    app(AccountDeletionService::class)->delete($pupil);

    expect(queuedRecordingIds())->toBe([$mine]);
});

it('waits for the erasure while the restore window is open', function (): void {
    Queue::fake();
    config(['edugames.account_deletion.enabled' => true, 'edugames.account_deletion.window_days' => 30, 'edugames.account_deletion.effective_from' => null]);
    $reader = User::factory()->create();
    recordedProbe($reader, recordedPassage($reader, 'private'), str_repeat('c', 32));

    app(AccountDeletionService::class)->delete($reader);

    expect(queuedRecordingIds())->toBe([]);

    $this->travel(31)->days();
    app(AccountErasureService::class)->erase(User::onlyTrashed()->whereKey($reader->getKey())->firstOrFail());

    expect(queuedRecordingIds())->toBe([str_repeat('c', 32)])
        ->and(DB::table('reading_probes')->count())->toBe(0);
});

it('queues nothing without a configured key or address', function (string $setting): void {
    Queue::fake();
    config([$setting => '']);
    $reader = User::factory()->create();
    recordedProbe($reader, recordedPassage($reader, 'private'), str_repeat('d', 32));

    app(AccountDeletionService::class)->delete($reader);

    Queue::assertNothingPushed();
})->with(['speech.key', 'speech.records_url']);

it('closes the account when the service refuses the delete', function (): void {
    config(['queue.default' => 'sync']);
    Http::fake(['speech.test/*' => Http::response('', 500)]);
    $reader = User::factory()->create();
    recordedProbe($reader, recordedPassage($reader, 'private'), str_repeat('e', 32));

    app(AccountDeletionService::class)->delete($reader);

    expect(User::query()->find($reader->getKey()))->toBeNull();
    Http::assertSentCount(1);
});

it('sends an authenticated delete for the recording and accepts only 204', function (): void {
    Http::fake(['speech.test/*' => Http::response('', 204)]);
    $id = str_repeat('f', 32);

    (new DeleteSpeechRecording($id))->handle();

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
        && $request->url() === 'http://speech.test/v1/records/'.$id
        && $request->header('Authorization') === ['Bearer '.RECORDING_KEY]);
});

it('treats every other answer as a failure to retry', function (int $status): void {
    Http::fake(['speech.test/*' => Http::response('', $status)]);

    expect(fn () => (new DeleteSpeechRecording(str_repeat('f', 32)))->handle())
        ->toThrow(fn (RuntimeException $refusal) => expect($refusal->getCode())->toBe($status));
})->with([200, 404, 401, 500]);

it('logs the final failure without the key and retries a bounded number of times', function (): void {
    Log::spy();
    $job = new DeleteSpeechRecording(str_repeat('f', 32));

    $job->failed(new RuntimeException('speech_record_delete_refused', 404));

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $event, array $context): bool => $event === 'speech.record_delete_failed'
        && $context === ['request_id' => str_repeat('f', 32), 'reason' => RuntimeException::class, 'status' => 404]
        && ! str_contains(json_encode($context), RECORDING_KEY));

    expect($job->tries)->toBe(6)->and($job->backoff)->toHaveCount(5);
});

<?php

use App\Models\SavedItem;
use App\Models\User;
use App\Support\LegacyTopicTasksSqlImporter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('keeps imported topic tasks private below ten tasks and preserves user visibility on rerun', function (): void {
    User::factory()->create([
        'id' => 9,
        'email' => 'topic@example.com',
        'username' => 'topicowner',
    ]);

    $path = storage_path('framework/testing/legacy-topic-tasks-'.Str::uuid().'.sql');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, <<<'SQL'
INSERT INTO `topic_tasks` (`id`, `user_id`, `payload`, `created_at`, `updated_at`) VALUES
('topic-1', 9, '{"topicUz":"Kasrlar","tasks":[
{"type":"short_answer","content":{"questionText":"1?","correctAnswer":"1"}},
{"type":"short_answer","content":{"questionText":"2?","correctAnswer":"2"}},
{"type":"short_answer","content":{"questionText":"3?","correctAnswer":"3"}},
{"type":"short_answer","content":{"questionText":"4?","correctAnswer":"4"}},
{"type":"short_answer","content":{"questionText":"5?","correctAnswer":"5"}},
{"type":"short_answer","content":{"questionText":"6?","correctAnswer":"6"}},
{"type":"short_answer","content":{"questionText":"7?","correctAnswer":"7"}},
{"type":"short_answer","content":{"questionText":"8?","correctAnswer":"8"}},
{"type":"short_answer","content":{"questionText":"9?","correctAnswer":"9"}}
]}', '2026-01-01 00:00:00', '2026-01-01 00:00:00');
SQL);

    $importer = new LegacyTopicTasksSqlImporter(
        $path,
        CarbonImmutable::parse('2026-07-05 12:00:00', 'Asia/Tashkent'),
    );

    $report = $importer->apply();
    $item = SavedItem::query()->firstOrFail();

    expect($report['topics']['imported'])->toBe(1)
        ->and($item->visibility)->toBe(SavedItem::VISIBILITY_PRIVATE);

    $item->forceFill(['visibility' => SavedItem::VISIBILITY_PUBLIC])->save();

    $importer->apply();

    expect($item->fresh()->visibility)->toBe(SavedItem::VISIBILITY_PUBLIC);

    File::delete($path);
});

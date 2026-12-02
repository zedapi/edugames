<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Support\LegacyTicketsSqlImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('imports legacy tickets into a single tickets content set grouped by topic', function (): void {
    User::factory()->create([
        'id' => 5,
        'email' => 'tickets@example.com',
        'username' => 'tickets_user',
        'locale' => 'uz',
    ]);

    $path = storage_path('framework/testing/legacy-tickets-'.Str::uuid().'.sql');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, <<<'SQL'
INSERT INTO `ticket_topics` (`id`, `user_id`, `name`, `slug`, `created_at`, `updated_at`) VALUES
(2, 5, 'Algebra 7-sinf', 'algebra', '2026-04-07 19:32:31', '2026-04-07 19:32:31');
INSERT INTO `tickets` (`id`, `user_id`, `topic`, `ticket_number`, `created_at`) VALUES
(11, 5, 'algebra', 1, '2026-04-07 19:32:31'),
(12, 5, 'algebra', 2, '2026-04-07 19:40:00');
INSERT INTO `ticket_questions` (`id`, `ticket_id`, `question_number`, `question`, `answer`) VALUES
(21, 11, 1, '2+2?', '4'),
(22, 11, 2, '3+3?', '6'),
(23, 12, 1, '5+5?', '10');
SQL);

    $this->artisan('legacy:import-tickets', ['source' => $path])
        ->expectsOutputToContain('PREVIEW')
        ->assertSuccessful();

    $this->artisan('legacy:import-tickets', ['source' => $path, '--apply' => true])
        ->expectsConfirmation('Apply the legacy tickets import?', 'yes')
        ->expectsOutputToContain('APPLIED')
        ->assertSuccessful();

    $set = ContentSet::query()->with('items')->first();

    expect($set)->not->toBeNull()
        ->and($set?->title)->toBe('Algebra 7-sinf')
        ->and(data_get($set?->config, 'game_key'))->toBe('tickets')
        ->and($set?->items_count)->toBe(3)
        ->and($set?->items->pluck('answer_payload.ticket')->all())->toBe([1, 1, 2])
        ->and($set?->items->pluck('answer_payload.answer')->all())->toBe(['4', '6', '10']);

    File::delete($path);
});

it('imports only missing ticket sets without replacing existing sets', function (): void {
    User::factory()->create([
        'id' => 5,
        'email' => 'tickets-delta@example.com',
        'username' => 'tickets_delta',
        'locale' => 'uz',
    ]);

    $path = storage_path('framework/testing/legacy-tickets-delta-'.Str::uuid().'.sql');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, <<<'SQL'
INSERT INTO `ticket_topics` (`id`, `user_id`, `name`, `slug`, `created_at`, `updated_at`) VALUES
(2, 5, 'Algebra 7-sinf', 'algebra', '2026-04-07 19:32:31', '2026-04-07 19:32:31');
INSERT INTO `tickets` (`id`, `user_id`, `topic`, `ticket_number`, `created_at`) VALUES
(11, 5, 'algebra', 1, '2026-04-07 19:32:31');
INSERT INTO `ticket_questions` (`id`, `ticket_id`, `question_number`, `question`, `answer`) VALUES
(21, 11, 1, '2+2?', '4');
SQL);

    $importer = LegacyTicketsSqlImporter::make($path);
    $importer->apply();

    $set = ContentSet::query()->firstOrFail();
    $set->forceFill(['title' => 'Current tickets'])->save();
    $set->items()->delete();

    $report = $importer->applyMissing();

    expect($report['sets']['existing'])->toBe(1)
        ->and($report['sets']['inserted'])->toBe(0)
        ->and(ContentSet::query()->whereKey($set->getKey())->value('title'))->toBe('Current tickets')
        ->and($set->items()->count())->toBe(0);

    File::delete($path);
});

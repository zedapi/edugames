<?php

use App\Models\ContentSet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * A ticket group with no `ticket_topics` row keys its public_id off the first `tickets.id`.
 * The two legacy tables number independently and their ranges overlap, so both groups below
 * resolve to legacy id 11. Sharing one prefix made `firstOrNew` find the other owner's set,
 * overwrite it and hard-delete its items — silently, with the preview still reporting two sets.
 */
it('keeps two ticket groups that share a legacy id in separate content sets', function (): void {
    User::factory()->create(['id' => 5, 'email' => 'a@example.com', 'username' => 'owner_a', 'locale' => 'uz']);
    User::factory()->create(['id' => 35, 'email' => 'b@example.com', 'username' => 'owner_b', 'locale' => 'uz']);

    $path = storage_path('framework/testing/legacy-tickets-collision-'.Str::uuid().'.sql');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, <<<'SQL'
INSERT INTO `ticket_topics` (`id`, `user_id`, `name`, `slug`, `created_at`, `updated_at`) VALUES
(11, 5, 'Feelings', 'feelings', '2026-04-07 19:32:31', '2026-04-07 19:32:31');
INSERT INTO `tickets` (`id`, `user_id`, `topic`, `ticket_number`, `created_at`) VALUES
(11, 35, 'tarix', 1, '2026-04-07 19:32:31'),
(90, 5, 'feelings', 1, '2026-04-07 19:40:00');
INSERT INTO `ticket_questions` (`id`, `ticket_id`, `question_number`, `question`, `answer`) VALUES
(21, 11, 1, 'Amir Temur?', '1336'),
(22, 90, 1, 'Happy?', 'Xursand');
SQL);

    $this->artisan('legacy:import-tickets', ['source' => $path, '--apply' => true])
        ->expectsConfirmation('Apply the legacy tickets import?', 'yes')
        ->assertSuccessful();

    $sets = ContentSet::query()->with('items')->orderBy('owner_id')->get();

    expect($sets)->toHaveCount(2);

    $byOwner = $sets->keyBy('owner_id');

    expect($byOwner[5]->title)->toBe('Feelings')
        ->and($byOwner[5]->items->pluck('prompt')->all())->toBe(['Happy?'])
        ->and($byOwner[35]->items->pluck('prompt')->all())->toBe(['Amir Temur?'])
        ->and($byOwner[5]->public_id)->not->toBe($byOwner[35]->public_id);

    File::delete($path);
});

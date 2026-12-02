<?php

use App\Models\User;
use App\Support\LegacyTugContentSqlImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    User::factory()->create([
        'id' => 5,
        'name' => 'Owner Five',
        'username' => 'owner-five',
        'email' => 'owner-five@example.com',
        'locale' => 'uz',
        'is_verified' => true,
    ]);

    User::factory()->create([
        'id' => 6,
        'name' => 'Owner Six',
        'username' => 'owner-six',
        'email' => 'owner-six@example.com',
        'locale' => 'ru',
        'is_verified' => true,
    ]);

    $this->legacyContentSqlPath = storage_path('framework/testing/legacy-content-'.Str::uuid().'.sql');

    File::ensureDirectoryExists(dirname($this->legacyContentSqlPath));
    File::copy(base_path('tests/Fixtures/legacy-content/edugames.sql'), $this->legacyContentSqlPath);
});

afterEach(function (): void {
    File::delete($this->legacyContentSqlPath);
});

it('previews importable tug of war subjects and questions without writes', function (): void {
    $importer = LegacyTugContentSqlImporter::make($this->legacyContentSqlPath);

    $report = $importer->preview();

    expect($report['subjects']['total'])->toBe(4)
        ->and($report['subjects']['importable'])->toBe(1)
        ->and($report['subjects']['missing_owner'])->toBe(1)
        ->and($report['subjects']['without_questions'])->toBe(1)
        ->and($report['subjects']['without_valid_questions'])->toBe(1)
        ->and($report['questions']['total'])->toBe(5)
        ->and($report['questions']['importable'])->toBe(2)
        ->and($report['questions']['orphaned'])->toBe(1)
        ->and($report['questions']['invalid'])->toBe(1)
        ->and(DB::table('content_sets')->count())->toBe(0)
        ->and(DB::table('content_items')->count())->toBe(0);
});

it('imports tug of war content sets with option1 as the only correct answer and stays idempotent', function (): void {
    $importer = LegacyTugContentSqlImporter::make($this->legacyContentSqlPath);

    $first = $importer->apply();
    $second = $importer->apply();

    $set = DB::table('content_sets')->first();
    $item = DB::table('content_items')->orderBy('sort_order')->first();
    $options = DB::table('content_item_options')
        ->where('item_id', $item->id)
        ->orderBy('sort_order')
        ->get();

    expect($first['subjects']['imported'])->toBe(1)
        ->and($second['subjects']['imported'])->toBe(1)
        ->and(DB::table('content_sets')->count())->toBe(1)
        ->and(DB::table('content_items')->count())->toBe(2)
        ->and(DB::table('content_item_options')->count())->toBe(8)
        ->and((int) $set->owner_id)->toBe(5)
        ->and((string) $set->visibility)->toBe('private')
        ->and((string) $set->status)->toBe('published')
        ->and((int) $set->items_count)->toBe(2)
        ->and(json_decode((string) $set->config, true, 512, JSON_THROW_ON_ERROR)['subject_fallback'])->toBe('other')
        ->and((string) $item->type)->toBe('test')
        ->and(json_decode((string) $item->answer_payload, true, 512, JSON_THROW_ON_ERROR)['correct_option'])->toBe(0)
        ->and($options->count())->toBe(4)
        ->and((bool) $options[0]->is_correct)->toBeTrue()
        ->and((bool) $options[1]->is_correct)->toBeFalse();
});

it('imports only missing tug content without replacing existing sets', function (): void {
    $importer = LegacyTugContentSqlImporter::make($this->legacyContentSqlPath);
    $importer->apply();

    $setId = DB::table('content_sets')->value('id');
    DB::table('content_sets')->where('id', $setId)->update(['title' => 'Current title']);
    DB::table('content_items')->where('set_id', $setId)->delete();

    $report = $importer->applyMissing();

    expect($report['subjects']['existing'])->toBe(1)
        ->and($report['subjects']['inserted'])->toBe(0)
        ->and(DB::table('content_sets')->where('id', $setId)->value('title'))->toBe('Current title')
        ->and(DB::table('content_items')->where('set_id', $setId)->count())->toBe(0);
});

it('requires confirmation before applying the tug content import command', function (): void {
    $this->artisan('legacy:import-tug-content', [
        'source' => $this->legacyContentSqlPath,
        '--apply' => true,
    ])
        ->expectsOutputToContain('PREVIEW')
        ->expectsConfirmation('Apply the legacy tug-of-war content import?', 'no')
        ->expectsOutputToContain('Cancelled.')
        ->assertFailed();

    expect(DB::table('content_sets')->count())->toBe(0);

    $this->artisan('legacy:import-tug-content', [
        'source' => $this->legacyContentSqlPath,
        '--apply' => true,
    ])
        ->expectsOutputToContain('PREVIEW')
        ->expectsConfirmation('Apply the legacy tug-of-war content import?', 'yes')
        ->expectsOutputToContain('APPLIED')
        ->assertSuccessful();

    expect(DB::table('content_sets')->count())->toBe(1)
        ->and(DB::table('content_items')->count())->toBe(2);
});

it('previews tug content through the full legacy orchestrator', function (): void {
    $this->artisan('legacy:migrate-all', [
        '--source' => $this->legacyContentSqlPath,
        '--only' => ['tug-content'],
    ])
        ->expectsOutputToContain('PREVIEW')
        ->assertSuccessful();

    expect(DB::table('content_sets')->count())->toBe(0)
        ->and(DB::table('content_items')->count())->toBe(0);
});

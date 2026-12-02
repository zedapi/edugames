<?php

use App\Models\BarabanRoster;
use App\Models\User;
use App\Support\LegacyBarabanRosterSqlImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('imports only missing baraban rosters without replacing existing students', function (): void {
    User::factory()->create(['id' => 5, 'email' => 'baraban@example.com', 'username' => 'baraban_user']);

    $path = storage_path('framework/testing/legacy-baraban-'.Str::uuid().'.sql');
    File::put($path, <<<'SQL'
INSERT INTO `wheel_rosters` (`id`, `user_id`, `class_name`, `students_json`, `created_at`, `updated_at`) VALUES
(1, 5, '5-A', '[{"name":"Ali"},{"name":"Vali"}]', '2026-01-10 10:00:00', '2026-01-10 10:00:00');
SQL);

    try {
        $importer = LegacyBarabanRosterSqlImporter::make($path);
        $importer->apply();

        $roster = BarabanRoster::query()->firstOrFail();
        $roster->students()->delete();

        $report = $importer->applyMissing();

        expect($report['rosters']['existing'])->toBe(1)
            ->and($report['rosters']['inserted'])->toBe(0)
            ->and($roster->students()->count())->toBe(0);
    } finally {
        File::delete($path);
    }
});

<?php

use App\Models\LegacyRedirect;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('repoints only the stored legacy arqon row that still targets the catalogue', function (): void {
    $arqon = LegacyRedirect::query()->create(['legacy_path' => '/game/arqon', 'target_path' => '/uz/games/tug-of-war', 'status_code' => 301, 'source' => 'game']);
    $catalogue = LegacyRedirect::query()->create(['legacy_path' => '/game/tug-of-war', 'target_path' => '/uz/games/tug-of-war', 'status_code' => 301, 'source' => 'game']);

    (require database_path('migrations/2026_10_09_190000_point_legacy_arqon_at_math_tug_of_war.php'))->up();

    expect($arqon->fresh()->target_path)->toBe('/uz/games/tug-of-war/math')
        ->and($catalogue->fresh()->target_path)->toBe('/uz/games/tug-of-war');
});

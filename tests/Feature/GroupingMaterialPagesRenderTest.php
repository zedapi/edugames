<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

it('renders the pages the grouping material specs open', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    Vite::useHotFile(storage_path('framework/testing/no-vite-hot'));

    $directory = (string) getenv('GROUPING_MATERIAL_OUT');
    $owner = User::factory()->create(['name' => 'Harness Teacher']);
    $origin = rtrim(url('/'), '/').'/';
    $keep = function (string $name, string $html) use ($directory, $origin): void {
        if ($directory !== '') {
            file_put_contents($directory.'/'.$name.'.html', str_replace([$origin, str_replace('/', '\/', $origin), str_replace('/', '\\\\\/', $origin)], ['/', '\/', '\\\\\/'], $html));
        }
    };

    $upload = $this->actingAs($owner)->post('/uz/games/questions/image/upload', [
        'image' => UploadedFile::fake()->image('hovli.png', 800, 600),
    ])->assertOk()->json('data.media_uuid');

    foreach ($directory === '' ? ['uz'] : ['uz', 'ru', 'de', 'en', 'es'] as $locale) {
        $uploaded = $locale === 'uz' ? ['temp_background_uuid' => $upload] : [];
        $set = GameSetFactory::create($owner, GameContentService::GAME_GROUPING, [
            'title' => 'Hayvonlar qayerda yashaydi',
            'language' => $locale,
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
            'ground' => 'ocean',
            'groups' => [
                ['key' => 'wild', 'name' => 'Yovvoyi hayvonlar', 'color' => 'amber', 'picture' => 'savanna'],
                ['key' => 'domestic', 'name' => 'Uy hayvonlari', 'color' => 'emerald', ...$uploaded],
                ['key' => 'sea', 'name' => 'Suvda yashaydigan hayvonlar', 'color' => 'blue'],
            ],
            'questions' => array_map(static fn (int $i): array => [
                'group_key' => ['wild', 'domestic', 'sea'][$i % 3], 'type' => 'text', 'text' => 'Karta '.$i,
            ], range(1, 10)),
        ]);

        $create = $this->actingAs($owner)->get('/'.$locale.'/games/create?game=grouping')->assertOk();
        $edit = $this->actingAs($owner)->get('/'.$locale.'/games/'.$set->uuid.'/edit')->assertOk();

        expect(substr_count($create->getContent(), 'name="ground"'))->toBe(15);

        $keep('create.'.$locale, $create->getContent());
        $keep('edit.'.$locale, $edit->getContent());
    }

    $set = ContentSet::query()->firstOrFail();
    $keep('play-teacher', $this->get('/uz/games/grouping/'.$set->uuid)->assertOk()->getContent());

    $set->forceFill(['config' => [...$set->config, 'ground' => 'forgotten']])->save();
    $keep('play-unknown', $this->get('/uz/games/grouping/'.$set->uuid)->assertOk()->getContent());

    $set->forceFill(['config' => Illuminate\Support\Arr::except($set->config, 'ground')])->save();
    $keep('play-free', $this->get('/uz/games/grouping/'.$set->uuid)->assertOk()->getContent());
});

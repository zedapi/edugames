<?php

use App\Models\District;
use App\Models\Region;
use App\Models\Village;
use Database\Seeders\UzbekistanRegionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('imports the full region, district and village hierarchy', function (): void {
    $this->seed(UzbekistanRegionsSeeder::class);

    expect(Region::query()->count())->toBe(14)
        ->and(District::query()->count())->toBe(210)
        ->and(Village::query()->count())->toBe(2641)
        ->and(District::query()->whereNotIn('region_id', Region::query()->select('id'))->count())->toBe(0)
        ->and(Village::query()->whereNotIn('district_id', District::query()->select('id'))->count())->toBe(0);

    $tashkent = Region::query()->where('soato_id', 1726)->firstOrFail();

    expect($tashkent->name_uz)->toBe('Toshkent shahri')
        ->and($tashkent->name_oz)->toBe('Тошкент шаҳри')
        ->and($tashkent->name_ru)->toBe('город Ташкент')
        ->and($tashkent->districts()->active()->count())->toBe(12);
});

it('stays idempotent and preserves ids across repeated seeding', function (): void {
    $this->seed(UzbekistanRegionsSeeder::class);

    $district = District::query()->where('soato_id', 1726262)->firstOrFail();
    $villageIds = Village::query()->orderBy('soato_id')->pluck('id', 'soato_id');

    $this->seed(UzbekistanRegionsSeeder::class);

    expect(Region::query()->count())->toBe(14)
        ->and(District::query()->count())->toBe(210)
        ->and(Village::query()->count())->toBe(2641)
        ->and(District::query()->where('soato_id', 1726262)->value('id'))->toBe($district->id)
        ->and(Village::query()->orderBy('soato_id')->pluck('id', 'soato_id')->all())->toBe($villageIds->all());
});

it('keeps the non-district grouping row inactive', function (): void {
    $this->seed(UzbekistanRegionsSeeder::class);

    District::query()->where('soato_id', 1726260260)->update(['is_active' => true]);

    $this->seed(UzbekistanRegionsSeeder::class);

    expect(District::query()->where('soato_id', 1726260260)->value('is_active'))->toBeFalsy()
        ->and(District::query()->active()->count())->toBe(209);
});

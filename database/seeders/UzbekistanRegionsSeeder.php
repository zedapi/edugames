<?php

namespace Database\Seeders;

use App\Models\District;
use App\Models\Region;
use App\Models\Village;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class UzbekistanRegionsSeeder extends Seeder
{
    private const DATA_DIRECTORY = 'data/uzbekistan';

    private const CHUNK_SIZE = 500;

    private const NON_DISTRICT_SOATO_CODES = [1726260260];

    private Carbon $timestamp;

    public function run(): void
    {
        $this->timestamp = now();

        $regions = $this->read('regions');
        $districts = $this->read('districts');
        $villages = $this->read('villages');

        DB::transaction(function () use ($regions, $districts, $villages): void {
            $this->upsert(Region::class, array_map(
                fn (array $row): array => $this->attributes($row),
                $regions,
            ));

            $regionIds = $this->resolveIds(Region::query()->pluck('id', 'soato_id')->all(), $regions);

            $this->upsert(District::class, array_map(
                fn (array $row): array => $this->attributes($row, [
                    'region_id' => $regionIds[(int) $row['region_id']],
                    'is_active' => ! in_array((int) $row['soato_id'], self::NON_DISTRICT_SOATO_CODES, true),
                ]),
                $districts,
            ));

            District::query()
                ->whereIn('soato_id', self::NON_DISTRICT_SOATO_CODES)
                ->update(['is_active' => false]);

            $districtIds = $this->resolveIds(District::query()->pluck('id', 'soato_id')->all(), $districts);

            $this->upsert(Village::class, array_map(
                fn (array $row): array => $this->attributes($row, [
                    'district_id' => $districtIds[(int) $row['district_id']],
                ]),
                $villages,
            ));
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function read(string $name): array
    {
        $path = database_path(self::DATA_DIRECTORY."/{$name}.json");

        if (! is_file($path)) {
            throw new RuntimeException("Missing Uzbekistan reference data file: {$path}");
        }

        $rows = json_decode((string) file_get_contents($path), true);

        if (! is_array($rows) || $rows === []) {
            throw new RuntimeException("Uzbekistan reference data file is empty or invalid: {$path}");
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function attributes(array $row, array $extra = []): array
    {
        $nameRu = trim((string) ($row['name_ru'] ?? ''));

        return array_merge([
            'soato_id' => (int) $row['soato_id'],
            'name_uz' => trim((string) $row['name_uz']),
            'name_oz' => trim((string) $row['name_oz']),
            'name_ru' => $nameRu !== '' ? $nameRu : null,
            'is_active' => true,
            'created_at' => $this->timestamp,
            'updated_at' => $this->timestamp,
        ], $extra);
    }

    /**
     * @param  class-string<Region|District|Village>  $model
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function upsert(string $model, array $rows): void
    {
        foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
            $model::query()->upsert($chunk, ['soato_id'], ['name_uz', 'name_oz', 'name_ru', 'updated_at']);
        }
    }

    /**
     * @param  array<int|string, int>  $idsBySoato
     * @param  array<int, array<string, mixed>>  $source
     * @return array<int, int>
     */
    private function resolveIds(array $idsBySoato, array $source): array
    {
        $resolved = [];

        foreach ($source as $row) {
            $soato = (int) $row['soato_id'];

            if (! isset($idsBySoato[$soato])) {
                throw new RuntimeException("Uzbekistan reference data was not persisted for SOATO code {$soato}.");
            }

            $resolved[(int) $row['id']] = (int) $idsBySoato[$soato];
        }

        return $resolved;
    }
}

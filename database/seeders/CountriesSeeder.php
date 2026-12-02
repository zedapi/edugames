<?php

namespace Database\Seeders;

use App\Models\Country;
use Illuminate\Database\Seeder;
use ResourceBundle;

class CountriesSeeder extends Seeder
{
    public function run(): void
    {
        $bundle = ResourceBundle::create('en', 'ICUDATA-region');
        $countries = $bundle?->get('Countries');

        if (! $countries instanceof ResourceBundle) {
            return;
        }

        $now = now();
        $rows = [];

        foreach ($countries as $code => $name) {
            $code = strtoupper((string) $code);
            $name = trim((string) $name);

            if (! preg_match('/^[A-Z]{2}$/', $code) || $name === '') {
                continue;
            }

            $rows[] = [
                'code' => $code,
                'name' => $name,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 250) as $chunk) {
            Country::query()->upsert($chunk, ['code'], ['name', 'updated_at']);
        }
    }
}

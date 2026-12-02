<?php

namespace Database\Seeders;

use App\Models\AppSetting;
use Illuminate\Database\Seeder;

class AppSettingsSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->settings() as $setting) {
            AppSetting::query()->updateOrCreate(
                [
                    'group' => $setting['group'],
                    'key' => $setting['key'],
                ],
                [
                    'type' => $setting['type'],
                    'value' => $setting['value'],
                    'updated_by_id' => null,
                ],
            );
        }
    }

    /**
     * @return array<int, array{group: string, key: string, type: string, value: mixed}>
     */
    private function settings(): array
    {
        return [
            [
                'group' => 'devices',
                'key' => 'expire_on_close',
                'type' => 'bool',
                'value' => false,
            ],
            [
                'group' => 'devices',
                'key' => 'session_lifetime',
                'type' => 'int',
                'value' => 120,
            ],
            [
                'group' => 'security',
                'key' => 'free_games_security_enabled',
                'type' => 'bool',
                'value' => false,
            ],
            [
                'group' => 'security',
                'key' => 'frontend_enabled',
                'type' => 'bool',
                'value' => true,
            ],
            [
                'group' => 'security',
                'key' => 'tug_of_war_security_enabled',
                'type' => 'bool',
                'value' => false,
            ],
            [
                'group' => 'social',
                'key' => 'facebook_url',
                'type' => 'string',
                'value' => 'https://www.facebook.com/norinjonboltaboev1',
            ],
            [
                'group' => 'social',
                'key' => 'instagram_url',
                'type' => 'string',
                'value' => 'https://instagram.com/norinjon_boltaboev',
            ],
            [
                'group' => 'social',
                'key' => 'telegram_url',
                'type' => 'string',
                'value' => 'https://t.me/edugamesuz',
            ],
            [
                'group' => 'social',
                'key' => 'x_url',
                'type' => 'string',
                'value' => 'https://x.com/edugamesuz',
            ],
            [
                'group' => 'social',
                'key' => 'youtube_url',
                'type' => 'string',
                'value' => 'https://www.youtube.com/@norinjonboltaboev7874',
            ],
        ];
    }
}

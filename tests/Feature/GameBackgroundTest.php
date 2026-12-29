<?php

namespace Tests\Feature;

use App\Support\GameBackground;
use App\Support\MediaAsset;
use Tests\TestCase;

class GameBackgroundTest extends TestCase
{
    public function test_known_identifiers_resolve_to_themselves(): void
    {
        $this->assertSame('plain', GameBackground::resolve('plain'));
        $this->assertSame('classroom', GameBackground::resolve('classroom'));
        $this->assertSame('ocean', GameBackground::resolve('ocean'));
        $this->assertSame('tea', GameBackground::resolve('tea'));
    }

    public function test_unknown_identifier_falls_back_to_the_default(): void
    {
        // A background identifier arriving from storage or a query string is
        // untrusted. It must degrade to the safe default rather than reaching
        // the page, so it can never render attacker-controlled CSS.
        $this->assertSame('meadow', GameBackground::resolve('"; } body { display: none } /*'));
        $this->assertSame('meadow', GameBackground::resolve('url(https://evil.example/x.png)'));
        $this->assertSame('meadow', GameBackground::resolve('classroom" onload="alert(1)'));
        $this->assertSame('meadow', GameBackground::resolve('OCEAN'));
        foreach (['sky', 'mint', 'sunrise', 'lavender', 'slate'] as $removed) {
            $this->assertSame('meadow', GameBackground::resolve($removed));
        }

        $this->assertSame('meadow', GameBackground::resolve(''));
        $this->assertSame('meadow', GameBackground::resolve(null));
    }

    public function test_default_is_always_a_known_option(): void
    {
        $this->assertSame('meadow', GameBackground::default());
        $this->assertArrayHasKey(GameBackground::default(), GameBackground::options());
    }

    public function test_every_identifier_is_a_safe_css_token(): void
    {
        // Defence in depth: identifiers are only ever set as an attribute value
        // matched by a static CSS selector, but keeping them to a safe charset
        // means they could never break out of a selector even if that changed.
        foreach (GameBackground::ids() as $id) {
            $this->assertMatchesRegularExpression('/^[a-z0-9_-]+$/', $id);
        }
    }

    public function test_the_groups_cover_every_identifier_once_in_order(): void
    {
        $this->assertSame(['general', 'national'], array_keys(GameBackground::groups()));
        $this->assertSame(
            ['meadow', 'ocean', 'space', 'forest', 'tulips', 'classroom', 'plain'],
            GameBackground::groups()['general'],
        );
        $this->assertSame(
            ['samarkand', 'courtyard', 'khiva', 'peacock', 'steppe', 'canyon', 'tea'],
            GameBackground::groups()['national'],
        );
        $this->assertSame(GameBackground::ids(), array_merge(...array_values(GameBackground::groups())));
    }

    public function test_every_scene_has_its_pictures_ground_and_files(): void
    {
        $scenes = GameBackground::scenes();

        $this->assertSame(array_values(array_diff(GameBackground::ids(), ['plain', 'classroom'])), array_keys($scenes));

        foreach ($scenes as $id => $addresses) {
            $option = GameBackground::options()[$id];

            $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $option['ground']);

            foreach (['wide', 'tall', 'thumb'] as $picture) {
                $this->assertNotSame($option[$picture], MediaAsset::resolve($option[$picture]));
                $this->assertFileExists(public_path('assets/'.MediaAsset::resolve($option[$picture])));
            }

            $this->assertStringEndsWith(MediaAsset::resolve($option['wide']), $addresses['wide']);
            $this->assertStringEndsWith(MediaAsset::resolve($option['tall']), $addresses['tall']);
        }

        $this->assertFileExists(public_path('assets/'.MediaAsset::resolve(GameBackground::options()['classroom']['thumb'])));
    }

    public function test_every_identifier_and_group_is_named_in_every_language(): void
    {
        foreach (['uz', 'ru', 'en', 'de', 'es'] as $locale) {
            $keys = ['title', 'motion', 'motion_system'];

            foreach (array_keys(GameBackground::groups()) as $group) {
                $keys[] = 'groups.'.$group;
            }

            foreach (GameBackground::ids() as $id) {
                $keys[] = 'options.'.$id;
            }

            foreach ($keys as $key) {
                $name = trans('game_background.'.$key, [], $locale);

                $this->assertNotSame('game_background.'.$key, $name, $locale.' '.$key);
                $this->assertNotSame('', trim((string) $name), $locale.' '.$key);
            }
        }
    }
}

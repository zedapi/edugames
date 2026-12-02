<?php

namespace Tests\Feature;

use App\Support\GameBackground;
use Tests\TestCase;

class GameBackgroundTest extends TestCase
{
    public function test_known_identifiers_resolve_to_themselves(): void
    {
        $this->assertSame('plain', GameBackground::resolve('plain'));
        $this->assertSame('classroom', GameBackground::resolve('classroom'));
        $this->assertSame('sky', GameBackground::resolve('sky'));
    }

    public function test_unknown_identifier_falls_back_to_plain(): void
    {
        // A background identifier arriving from storage or a query string is
        // untrusted. It must degrade to the safe default rather than reaching
        // the page, so it can never render attacker-controlled CSS.
        $this->assertSame('plain', GameBackground::resolve('"; } body { display: none } /*'));
        $this->assertSame('plain', GameBackground::resolve('url(https://evil.example/x.png)'));
        $this->assertSame('plain', GameBackground::resolve('classroom" onload="alert(1)'));
        $this->assertSame('plain', GameBackground::resolve('SKY'));
        $this->assertSame('plain', GameBackground::resolve(''));
        $this->assertSame('plain', GameBackground::resolve(null));
    }

    public function test_default_is_always_a_known_option(): void
    {
        $this->assertSame('plain', GameBackground::default());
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
}

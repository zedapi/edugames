<?php

namespace App\Support;

final class Json
{
    /**
     * Encoding flags for a payload embedded in an inline <script> block.
     *
     * Blade's `@json($value, $options)` REPLACES Laravel's default
     * JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT with whatever is passed
     * (Illuminate\View\Compilers\Concerns\CompilesJson::compileJson), so a payload that
     * only asked for readable unicode lost its `<` escaping — and a user-authored value
     * containing `</script>` closed the tag and turned the rest of the page into markup.
     */
    public const SCRIPT = JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_HEX_TAG
        | JSON_HEX_APOS
        | JSON_HEX_AMP
        | JSON_HEX_QUOT;
}

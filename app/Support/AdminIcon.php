<?php

namespace App\Support;

use Filament\Support\Enums\IconSize;
use Illuminate\Support\HtmlString;
use Illuminate\View\ComponentAttributeBag;

use function Filament\Support\generate_icon_html;

class AdminIcon
{
    public static function label(string $icon, string $label): HtmlString
    {
        $iconHtml = generate_icon_html(
            $icon,
            attributes: new ComponentAttributeBag(['class' => 'admin-icon-label__icon']),
            size: IconSize::Small,
        )?->toHtml() ?? '';

        return new HtmlString(
            '<span class="admin-icon-label">'
            .$iconHtml
            .'<span>'.e($label).'</span>'
            .'</span>',
        );
    }
}

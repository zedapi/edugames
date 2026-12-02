@php
    $legalLinkClass = 'font-medium text-brand-500 underline decoration-brand-300 underline-offset-2 hover:text-brand-600 dark:text-brand-400';
    $legalLink = fn (string $path, string $label): string => '<a href="'.e(\App\Support\Localization::path($path))
        .'" target="_blank" rel="noopener noreferrer" x-on:click.stop class="'.$legalLinkClass.'">'.e($label).'</a>';
@endphp

{!! __($textKey, [
    'offer' => $legalLink('/public-offer', __('auth.offer')),
    'terms' => $legalLink('/terms', __('auth.terms')),
    'privacy' => $legalLink('/privacy', __('auth.privacy')),
]) !!}

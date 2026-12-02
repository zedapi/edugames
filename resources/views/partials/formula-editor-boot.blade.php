{{-- Localized labels for the shared AsciiMath formula editor (resources/js/lib/formula-editor.js).
     Include once in any builder screen that renders <x-games.fx-button/> triggers. --}}
@php
    $fxEditorLabels = [
        'title' => __('formula.title'),
        'field' => __('formula.field'),
        'label' => __('formula.label'),
        'help' => __('formula.help'),
        'preview' => __('formula.preview'),
        'insert' => __('formula.insert'),
        'cancel' => __('formula.cancel'),
        'inline' => __('formula.inline'),
        'placeholder' => __('formula.placeholder'),
    ];
@endphp
<script @if(! empty($cspNonce)) nonce="{{ $cspNonce }}" @endif>
    window.__FX_I18N__ = {!! \Illuminate\Support\Js::from($fxEditorLabels) !!};
</script>

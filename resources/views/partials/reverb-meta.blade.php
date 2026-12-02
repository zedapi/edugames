@php
    $reverb = config('broadcasting.connections.reverb');
    $reverbKey = trim((string) ($reverb['key'] ?? ''));
    $reverbOptions = $reverb['client'] ?? [];
@endphp

@if ($reverbKey !== '')
    <meta name="reverb-key" content="{{ $reverbKey }}">
    <meta name="reverb-host" content="{{ trim((string) ($reverbOptions['host'] ?? '')) }}">
    <meta name="reverb-port" content="{{ (int) ($reverbOptions['port'] ?? 0) }}">
    <meta name="reverb-scheme" content="{{ trim((string) ($reverbOptions['scheme'] ?? '')) }}">
    <meta name="reverb-path" content="{{ trim((string) ($reverbOptions['path'] ?? '')) }}">
@endif

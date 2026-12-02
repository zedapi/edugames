@php
    $toasts = [];

    if (session('status')) {
        $statusAction = session('status_action');
        $toasts[] = [
            'type' => 'success',
            'message' => session('status'),
            'action' => is_array($statusAction) ? \Illuminate\Support\Arr::only($statusAction, ['label', 'url']) : null,
        ];
    }

    if (session('success')) {
        $toasts[] = ['type' => 'success', 'message' => session('success')];
    }

    if (session('warning')) {
        $toasts[] = ['type' => 'warning', 'message' => session('warning')];
    }

    if (session('error') && empty($creationLimit) && empty($errorShownInline)) {
        $errorAction = session('error_action');
        $toasts[] = [
            'type' => 'danger',
            'message' => session('error'),
            'action' => is_array($errorAction) ? \Illuminate\Support\Arr::only($errorAction, ['label', 'url']) : null,
        ];
    }

    if (session('info')) {
        $toasts[] = ['type' => 'primary', 'message' => session('info')];
    }

    if ($errors->any() && empty($builderErrorSummary)) {
        $toasts[] = ['type' => 'danger', 'message' => $errors->all()];
    }
@endphp

@if ($toasts)
    <span
        class="hidden"
        x-data
        x-init="@foreach ($toasts as $toast) $store.toasts.push({ type: @js($toast['type']), message: @js(is_array($toast['message']) ? implode(PHP_EOL, $toast['message']) : $toast['message']), action: @js($toast['action'] ?? null) }); @endforeach"
    ></span>
@endif

@if (session('clear_draft'))
    <script nonce="{{ $cspNonce }}">
        (function () {
            try { localStorage.removeItem(@js(session('clear_draft'))); } catch (_) {}
        })();
    </script>
@endif

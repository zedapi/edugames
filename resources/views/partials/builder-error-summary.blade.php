@if ($errors->any())
    @php
        $summaryMessages = $errors->getMessages();
        $summaryKeys = array_map('strval', array_keys($summaryMessages));

        if (($errorOrder ?? null) instanceof \Closure) {
            usort($summaryKeys, fn (string $left, string $right): int => $errorOrder($left) <=> $errorOrder($right));
        }
    @endphp
    <div
        data-builder-summary
        role="alert"
        tabindex="-1"
        class="flex items-start gap-3 rounded-2xl border border-error-200 bg-error-50 px-4 py-3 text-sm text-error-800 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-100"
    >
        <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0 text-error-600 dark:text-error-300" aria-hidden="true" />
        <div class="min-w-0">
            <p class="font-semibold">{{ __('games.builder.server_errors_title') }}</p>
            <ul class="mt-2 list-disc space-y-1 ps-5">
                @foreach ($summaryKeys as $summaryKey)
                    @foreach ($summaryMessages[$summaryKey] as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                @endforeach
            </ul>
        </div>
    </div>
@endif

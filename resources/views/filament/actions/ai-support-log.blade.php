<div class="ai-support-log">
    @forelse ($attempts as $attempt)
        <section class="ai-support-log__attempt">
            <div class="ai-support-log__row">
                <strong>#{{ $attempt['id'] }}</strong>
                <span>{{ $attempt['created_at'] }}</span>
                <span>{{ __('support.ai.log.purpose') }}: {{ $attempt['purpose'] }}</span>
                <span>{{ __('support.ai.log.status') }}: {{ $attempt['status'] }}</span>
                @if ($attempt['reason'])
                    <span class="ai-support-log__danger">{{ __('support.ai.log.reason') }}: {{ $attempt['reason'] }}</span>
                @endif
            </div>
            <div class="ai-support-log__muted">
                {{ __('support.ai.log.intent') }}: {{ $attempt['intent'] ?? '-' }} · {{ __('support.ai.log.action_field') }}: {{ $attempt['action'] ?? '-' }} · {{ __('support.ai.log.risk') }}: {{ $attempt['risk'] ?? '-' }}
            </div>
            @if ($attempt['diagnostics'] !== [])
                <div class="ai-support-log__muted">
                    {{ __('support.ai.log.diagnostics') }}:
                    @foreach ($attempt['diagnostics'] as $key => $value)
                        <span>{{ $key }}={{ $value ?? 'null' }}</span>
                    @endforeach
                </div>
            @endif

            @foreach ($attempt['runs'] as $run)
                <div class="ai-support-log__run">
                    <div class="ai-support-log__row ai-support-log__muted">
                        <span>{{ $run['model'] }}</span>
                        <span>HTTP {{ $run['http_status'] ?? '-' }}</span>
                        <span>{{ __('support.ai.log.stop') }}: {{ $run['stop_reason'] ?? '-' }}</span>
                        @if ($run['error_code'])
                            <span class="ai-support-log__danger">{{ $run['error_code'] }}</span>
                        @endif
                        <span>{{ $run['latency_ms'] ?? '-' }} ms</span>
                        <span>{{ __('support.ai.log.tokens') }}: {{ $run['input_tokens'] }} / {{ $run['cached_tokens'] }} / {{ $run['output_tokens'] }}</span>
                        <span>${{ $run['cost_usd'] }}</span>
                    </div>
                    @if ($run['output'] !== null)
                        <pre class="ai-support-log__code"><code>{{ $run['output'] }}</code></pre>
                    @endif
                </div>
            @endforeach
        </section>
    @empty
        <p class="ai-support-log__muted">{{ __('support.ai.log.empty') }}</p>
    @endforelse
</div>

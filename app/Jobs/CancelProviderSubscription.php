<?php

namespace App\Jobs;

use App\Models\PaymentEvent;
use App\Models\Subscription;
use App\Services\Billing\PaymentEventRecorder;
use App\Services\Billing\ProviderCancellationService;
use App\Services\Billing\Providers\LemonSqueezyClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class CancelProviderSubscription implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public int $uniqueFor = 86400;

    /** @var array<int, int> */
    public array $backoff = [300, 1800, 7200, 21600];

    public function __construct(
        public readonly int $subscriptionId,
    ) {}

    public function uniqueId(): string
    {
        return 'provider-cancellation:'.$this->subscriptionId;
    }

    public function handle(ProviderCancellationService $cancellations): void
    {
        $row = $cancellations->pending(Subscription::query()->whereKey($this->subscriptionId))->first();

        if ($row === null) {
            return;
        }

        if (! $cancellations->cancel($row)) {
            throw new RuntimeException('provider_cancellation_failed');
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error(PaymentEvent::PROVIDER_CANCEL_FAILED, [
            'subscription_id' => $this->subscriptionId,
        ]);

        app(PaymentEventRecorder::class)->record(
            PaymentEvent::PROVIDER_CANCEL_FAILED,
            PaymentEvent::SEVERITY_ERROR,
            providerCode: LemonSqueezyClient::PROVIDER_CODE,
            subscription: Subscription::query()->find($this->subscriptionId),
        );

        app(ProviderCancellationService::class)->postponeRetry($this->subscriptionId);

        SendProviderCancellationAlertJob::dispatch($this->subscriptionId);
    }
}

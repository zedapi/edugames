@extends('layouts.app')

@section('content')
    <div class="dashboard-page">
        @include('pages.pricing.partials.pricing-card', [
            'facts' => $facts,
            'activePlanCode' => $activePlanCode,
            'checkoutModal' => $checkoutModal ?? false,
        ])
    </div>

    @if ($checkoutModal ?? false)
        <x-billing.checkout-modal :plan="$checkoutPlanCode ?? null" :auto-open="$checkoutAutoOpen ?? false" />
    @endif
@endsection

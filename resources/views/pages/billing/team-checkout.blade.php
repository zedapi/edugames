@extends('layouts.app')

@php
    use App\Support\Localization;
    use App\Support\Money;

    $isInvoice = $channel === 'invoice';
    $action = Localization::path($isInvoice ? '/checkout/team/invoice' : '/checkout/team');
    $userCountryId = auth()->user()?->loadMissing('profile')?->profile?->country_id;
    $countryId = (int) old('country_id', $organization?->country_id ?? $userCountryId ?? 0);
    $usesReference = in_array($countryId, $referenceCountryIds, true);
    $regionField = $usesReference ? 'region_id' : 'region_label';
    $districtField = $usesReference ? 'district_id' : 'district_label';
    $selectedProvider = (string) old('payment_method', $defaultProvider);

    $invoiceFields = [
        ['legal_name', 'text', 255, true],
        ['tin', 'text', 16, true],
        ['oked', 'text', 16, false],
        ['vat_code', 'text', 16, false],
        ['bank_name', 'text', 160, true],
        ['bank_mfo', 'text', 8, true],
        ['bank_account', 'text', 32, true],
        ['legal_address', 'text', 255, true],
        ['director_name', 'text', 160, true],
        ['billing_email', 'email', 255, true],
        ['billing_phone', 'tel', 32, true],
    ];

    $errorAnchors = [
        'name' => 'org-name',
        'type' => 'org-type',
        'region_id' => 'org-region',
        'region_label' => 'org-region',
        'district_id' => 'org-district',
        'district_label' => 'org-district',
        'contact_phone' => 'org-phone',
        'job_title' => 'org-job',
        'student_count' => 'org-students',
        'vat_registered' => 'org-vat-registered',
        'payment_method' => 'org-payment-method',
    ];

    if ($nextPeriodStartsAt !== null) {
        $errorAnchors['seats'] = 'org-seats';
    }

    foreach ($invoiceFields as [$invoiceField]) {
        $errorAnchors[$invoiceField] = 'org-'.$invoiceField;
    }

    $formState = [
        'countryId' => $countryId ?: null,
        'regionId' => (int) old('region_id', $organization?->region_id ?? 0) ?: null,
        'districtId' => (int) old('district_id', $organization?->district_id ?? 0) ?: null,
        'referenceCountryIds' => $referenceCountryIds,
        'geoUrl' => url('/api/v1/geo/regions'),
        'anchors' => $errorAnchors,
        'errors' => $errors->getMessages(),
        'messages' => ['error' => __('common.internal_error')],
    ];
@endphp

@push('head')
    @vite('resources/js/pages/team-checkout.js')
@endpush

@section('content')
    <div class="dashboard-page">
        <section class="overflow-hidden rounded-[10px] border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
            <div class="border-b border-gray-100 px-5 py-5 dark:border-gray-800 sm:px-6">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="users" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('organization.checkout.title') }}</h1>
                        </div>
                    </div>
                    @if ($purchaseRefusal === null)
                    <p class="dashboard-page-subtitle">{{ __('organization.checkout.organization_description') }}</p>
                    @endif
                </div>
            </div>

            <div class="px-5 py-6 sm:px-6"@if ($purchaseRefusal === null) x-data="organizationForm(@js($formState))"@endif>
                @if ($purchaseRefusal === null)
                <div id="org-error-summary" x-ref="errorSummary" role="alert" tabindex="-1"
                    class="mb-5 items-start gap-3 rounded-2xl border border-error-200 bg-error-50 p-4 text-sm text-error-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-error-500/40 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-200 @if ($errors->any()) flex @else hidden @endif"
                    :class="{ flex: hasErrors, hidden: ! hasErrors }">
                    <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                    <div class="min-w-0">
                        <p class="font-semibold">{{ __('organization.checkout.fix_errors') }}</p>

                        @if ($errors->any())
                            <ul class="mt-1.5 space-y-1" x-show="! alpineActive">
                                @foreach ($errors->getMessages() as $field => $messages)
                                    @foreach ($messages as $message)
                                        <li>
                                            @isset($errorAnchors[$field])
                                                <a href="#{{ $errorAnchors[$field] }}" class="underline underline-offset-2 hover:no-underline">{{ $message }}</a>
                                            @else
                                                {{ $message }}
                                            @endisset
                                        </li>
                                    @endforeach
                                @endforeach
                            </ul>
                        @endif

                        <ul class="mt-1.5 space-y-1" x-show="alpineActive" style="display: none">
                            <template x-for="item in errorItems" :key="item.key">
                                <li>
                                    <a x-show="item.anchor" :href="'#' + item.anchor" @click.prevent="focusAnchor(item.anchor)"
                                        class="underline underline-offset-2 hover:no-underline" x-text="item.message"></a>
                                    <span x-show="! item.anchor" x-text="item.message"></span>
                                </li>
                            </template>
                        </ul>
                    </div>
                </div>
                @endif

                @if ($purchaseRefusal === null)
                <div class="mb-5 flex flex-wrap items-center gap-2 rounded-2xl border border-gray-200 bg-gray-50/60 px-4 py-3 text-sm dark:border-gray-800 dark:bg-white/[0.03]"@if ($nextPeriodStartsAt !== null) id="org-seats" tabindex="-1"@endif>
                    <x-menu.icon name="layout-grid" class="h-4 w-4 shrink-0 text-brand-600 dark:text-brand-300" aria-hidden="true" />
                    <span class="font-semibold text-gray-900 dark:text-white">
                        {{ __('organization.checkout.summary', [
                            'seats' => $quote['seats'],
                            'unit' => Money::nonBreaking(Money::formatLocalized((int) $quote['unit_price_minor'])),
                            'total' => Money::nonBreaking(Money::formatLocalized((int) $quote['total_gross_minor'])),
                        ]) }}
                    </span>
                </div>
                @endif

                @if ($purchaseRefusal !== null)
                    <div role="status" class="mb-5 flex items-start gap-3 rounded-2xl border border-warning-200 bg-warning-50 p-4 text-sm text-warning-700 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200" data-purchase-refused>
                        <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                        <span class="min-w-0">{{ $purchaseRefusal }}</span>
                    </div>

                    <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                        @if (! $isInvoice && $enquiryHelps)
                            <a href="{{ Localization::path('/organizations/enquiry') }}" class="inline-flex min-h-11 items-center justify-center text-sm font-semibold text-brand-600 underline-offset-2 hover:underline dark:text-brand-300">
                                {{ __('organization.pricing.invoice_enquiry') }}
                            </a>
                        @endif
                        <a href="{{ Localization::path('/dashboard/organization/billing') }}?organization={{ $organization?->uuid }}"
                            class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-6 text-sm font-semibold text-white shadow-theme-sm transition hover:bg-brand-600 sm:ml-auto sm:w-auto">
                            <x-menu.icon name="credit-card" class="h-4 w-4" aria-hidden="true" />
                            {{ __('organization.checkout.open_billing') }}
                        </a>
                    </div>
                @elseif ($nextPeriodStartsAt !== null)
                    <p class="mb-5 flex items-start gap-2 text-sm text-gray-600 dark:text-gray-300" data-next-period>
                        <x-menu.icon name="calendar" class="mt-0.5 h-4 w-4 shrink-0 text-brand-600 dark:text-brand-300" aria-hidden="true" />
                        <span class="min-w-0">
                            {{ __('organization.checkout.next_period_note', ['date' => $nextPeriodStartsAt->format('d.m.Y')]) }}
                            @if ($raisedFrom !== null)
                                <span data-seats-raised>{{ __('organization.checkout.seats_raised', ['chosen' => $raisedFrom, 'seats' => (int) $quote['seats']]) }}</span>
                            @endif
                            <a href="{{ Localization::path('/dashboard/organization/billing') }}?organization={{ $organization?->uuid }}" class="font-semibold text-brand-600 underline underline-offset-2 hover:no-underline dark:text-brand-300">{{ __('organization.checkout.seats_change') }}</a>
                        </span>
                    </p>
                @endif

                @if ($purchaseRefusal === null)
                <form method="POST" action="{{ $action }}" class="space-y-6"
                    @submit.prevent="submit"
                    @input="clearFieldError($event.target.name)">
                    @csrf
                    <input type="hidden" name="seats" value="{{ (int) $quote['seats'] }}" />
                    @if ($organization)
                        <input type="hidden" name="organization" value="{{ $organization->uuid }}" />
                    @endif

                    <fieldset class="space-y-4">
                        <legend class="text-base font-semibold text-gray-900 dark:text-white">{{ __('organization.checkout.organization_heading') }}</legend>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <div class="min-w-0">
                                <label for="org-name" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.checkout.name') }}<span class="text-error-500">*</span></label>
                                <input id="org-name" name="name" type="text" required maxlength="160"
                                    value="{{ old('name', $organization?->name) }}"
                                    aria-describedby="org-name-error"
                                    @error('name') aria-invalid="true" @enderror
                                    :aria-invalid="fieldError('name') ? 'true' : 'false'"
                                    class="h-11 w-full rounded-xl border bg-white px-3 text-base text-gray-900 lg:text-sm focus:ring-2 dark:bg-white/[0.03] dark:text-white @error('name') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                    :class="fieldClass('name')" />
                                <p id="org-name-error" aria-live="polite"
                                    class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error('name') flex @else hidden @enderror"
                                    :class="fieldErrorClass('name')">
                                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span x-text="fieldError('name')">{{ $errors->first('name') }}</span>
                                </p>
                            </div>

                            <div class="min-w-0">
                                <label for="org-type" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.checkout.type') }}<span class="text-error-500">*</span></label>
                                <select id="org-type" name="type" required
                                    aria-describedby="org-type-error"
                                    @error('type') aria-invalid="true" @enderror
                                    :aria-invalid="fieldError('type') ? 'true' : 'false'"
                                    class="h-11 w-full rounded-xl border bg-white px-3 text-base text-gray-900 lg:text-sm focus:ring-2 dark:bg-white/[0.03] dark:text-white @error('type') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                    :class="fieldClass('type')">
                                    @foreach ($organizationTypes as $type)
                                        <option value="{{ $type }}" @selected(old('type', $organization?->type) === $type)>{{ __('organization.types.'.$type) }}</option>
                                    @endforeach
                                </select>
                                <p id="org-type-error" aria-live="polite"
                                    class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error('type') flex @else hidden @enderror"
                                    :class="fieldErrorClass('type')">
                                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span x-text="fieldError('type')">{{ $errors->first('type') }}</span>
                                </p>
                            </div>

                            <div class="min-w-0">
                                <label for="org-region" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.checkout.region') }}<span class="text-error-500">*</span></label>

                                @if ($usesReference)
                                    <select id="org-region" name="region_id" x-model.number="regionId" x-on:change="onRegionChange()"
                                        aria-describedby="org-region-error"
                                        @error('region_id') aria-invalid="true" @enderror
                                        :aria-invalid="fieldError('region_id') ? 'true' : 'false'"
                                        class="h-11 w-full rounded-xl border bg-white px-3 text-base text-gray-900 lg:text-sm focus:ring-2 dark:bg-white/[0.03] dark:text-white @error('region_id') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                        :class="fieldClass('region_id')">
                                        <option value="">{{ __('organization.checkout.region_placeholder') }}</option>
                                        <template x-for="region in regions" :key="region.id">
                                            <option :value="region.id" x-text="region.name"></option>
                                        </template>
                                    </select>
                                @else
                                    <input id="org-region" name="region_label" type="text" maxlength="120"
                                        value="{{ old('region_label', $organization?->region_label) }}"
                                        aria-describedby="org-region-error"
                                        @error('region_label') aria-invalid="true" @enderror
                                        :aria-invalid="fieldError('region_label') ? 'true' : 'false'"
                                        class="h-11 w-full rounded-xl border bg-white px-3 text-base text-gray-900 lg:text-sm focus:ring-2 dark:bg-white/[0.03] dark:text-white @error('region_label') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                        :class="fieldClass('region_label')" />
                                @endif

                                <p id="org-region-error" aria-live="polite"
                                    class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error($regionField) flex @else hidden @enderror"
                                    :class="fieldErrorClass('{{ $regionField }}')">
                                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span x-text="fieldError('{{ $regionField }}')">{{ $errors->first($regionField) }}</span>
                                </p>
                            </div>

                            <div class="min-w-0">
                                <label for="org-district" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.checkout.district') }}<span class="text-error-500">*</span></label>

                                @if ($usesReference)
                                    <select id="org-district" name="district_id" x-model.number="districtId" :disabled="! regionId || loadingDistricts"
                                        aria-describedby="org-district-error"
                                        @error('district_id') aria-invalid="true" @enderror
                                        :aria-invalid="fieldError('district_id') ? 'true' : 'false'"
                                        class="h-11 w-full rounded-xl border bg-white px-3 text-base text-gray-900 lg:text-sm focus:ring-2 disabled:opacity-50 dark:bg-white/[0.03] dark:text-white @error('district_id') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                        :class="fieldClass('district_id')">
                                        <option value="">{{ __('organization.checkout.district_placeholder') }}</option>
                                        <template x-for="district in districts" :key="district.id">
                                            <option :value="district.id" x-text="district.name"></option>
                                        </template>
                                    </select>
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400" x-show="regionId && ! loadingDistricts && districts.length === 0" style="display: none">
                                        {{ __('organization.checkout.district_empty') }}
                                    </p>
                                @else
                                    <input id="org-district" name="district_label" type="text" maxlength="120"
                                        value="{{ old('district_label', $organization?->district_label) }}"
                                        aria-describedby="org-district-error"
                                        @error('district_label') aria-invalid="true" @enderror
                                        :aria-invalid="fieldError('district_label') ? 'true' : 'false'"
                                        class="h-11 w-full rounded-xl border bg-white px-3 text-base text-gray-900 lg:text-sm focus:ring-2 dark:bg-white/[0.03] dark:text-white @error('district_label') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                        :class="fieldClass('district_label')" />
                                @endif

                                <p id="org-district-error" aria-live="polite"
                                    class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error($districtField) flex @else hidden @enderror"
                                    :class="fieldErrorClass('{{ $districtField }}')">
                                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span x-text="fieldError('{{ $districtField }}')">{{ $errors->first($districtField) }}</span>
                                </p>
                            </div>

                            <div class="min-w-0">
                                <label for="org-phone" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.checkout.phone') }}<span class="text-error-500">*</span></label>
                                <input id="org-phone" name="contact_phone" type="tel" required maxlength="32"
                                    value="{{ old('contact_phone', $organization?->contact_phone) }}"
                                    aria-describedby="org-phone-error"
                                    @error('contact_phone') aria-invalid="true" @enderror
                                    :aria-invalid="fieldError('contact_phone') ? 'true' : 'false'"
                                    class="h-11 w-full rounded-xl border bg-white px-3 text-base text-gray-900 lg:text-sm focus:ring-2 dark:bg-white/[0.03] dark:text-white @error('contact_phone') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                    :class="fieldClass('contact_phone')" />
                                <p id="org-phone-error" aria-live="polite"
                                    class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error('contact_phone') flex @else hidden @enderror"
                                    :class="fieldErrorClass('contact_phone')">
                                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span x-text="fieldError('contact_phone')">{{ $errors->first('contact_phone') }}</span>
                                </p>
                            </div>

                            <div class="min-w-0">
                                <label for="org-job" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.checkout.job_title') }}</label>
                                <input id="org-job" name="job_title" type="text" maxlength="120" value="{{ old('job_title') }}"
                                    aria-describedby="org-job-error"
                                    @error('job_title') aria-invalid="true" @enderror
                                    :aria-invalid="fieldError('job_title') ? 'true' : 'false'"
                                    class="h-11 w-full rounded-xl border bg-white px-3 text-base text-gray-900 lg:text-sm focus:ring-2 dark:bg-white/[0.03] dark:text-white @error('job_title') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                    :class="fieldClass('job_title')" />
                                <p id="org-job-error" aria-live="polite"
                                    class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error('job_title') flex @else hidden @enderror"
                                    :class="fieldErrorClass('job_title')">
                                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span x-text="fieldError('job_title')">{{ $errors->first('job_title') }}</span>
                                </p>
                            </div>

                            <div class="min-w-0 sm:col-span-2">
                                <label for="org-students" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.checkout.student_count') }}</label>
                                <input id="org-students" name="student_count" type="number" min="0" value="{{ old('student_count', $organization?->student_count) }}"
                                    aria-describedby="org-students-error org-students-hint"
                                    @error('student_count') aria-invalid="true" @enderror
                                    :aria-invalid="fieldError('student_count') ? 'true' : 'false'"
                                    class="h-11 w-full rounded-xl border bg-white px-3 text-base text-gray-900 lg:text-sm focus:ring-2 dark:bg-white/[0.03] dark:text-white @error('student_count') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                    :class="fieldClass('student_count')" />
                                <p id="org-students-error" aria-live="polite"
                                    class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error('student_count') flex @else hidden @enderror"
                                    :class="fieldErrorClass('student_count')">
                                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span x-text="fieldError('student_count')">{{ $errors->first('student_count') }}</span>
                                </p>
                                <p id="org-students-hint" class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('organization.checkout.student_count_hint') }}</p>
                            </div>
                        </div>

                        <input type="hidden" name="country_id" value="{{ $countryId ?: '' }}" :value="countryId ?? ''" />
                    </fieldset>

                    @if ($isInvoice)
                        <fieldset class="space-y-4 border-t border-gray-100 pt-6 dark:border-gray-800">
                            <legend class="text-base font-semibold text-gray-900 dark:text-white">{{ __('organization.checkout.billing_heading') }}</legend>
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('organization.checkout.billing_description') }}</p>

                            <div class="grid gap-4 sm:grid-cols-2">
                                @foreach ($invoiceFields as [$field, $inputType, $max, $required])
                                    <div>
                                        <label for="org-{{ $field }}" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.checkout.'.$field) }}@if ($required)<span class="text-error-500">*</span>@endif</label>
                                        <input id="org-{{ $field }}" name="{{ $field }}" type="{{ $inputType }}" maxlength="{{ $max }}" @if ($required) required @endif
                                            value="{{ old($field) }}"
                                            aria-describedby="org-{{ $field }}-error"
                                            @error($field) aria-invalid="true" @enderror
                                            :aria-invalid="fieldError('{{ $field }}') ? 'true' : 'false'"
                                            class="h-11 w-full rounded-xl border bg-white px-3 text-base text-gray-900 lg:text-sm focus:ring-2 dark:bg-white/[0.03] dark:text-white @error($field) border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                            :class="fieldClass('{{ $field }}')" />
                                        <p id="org-{{ $field }}-error" aria-live="polite"
                                            class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error($field) flex @else hidden @enderror"
                                            :class="fieldErrorClass('{{ $field }}')">
                                            <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                            <span x-text="fieldError('{{ $field }}')">{{ $errors->first($field) }}</span>
                                        </p>
                                    </div>
                                @endforeach

                                <div class="min-w-0 sm:col-span-2">
                                    <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                                        <input id="org-vat-registered" type="checkbox" name="vat_registered" value="1" @checked(old('vat_registered'))
                                            aria-describedby="org-vat-registered-error"
                                            @error('vat_registered') aria-invalid="true" @enderror
                                            :aria-invalid="fieldError('vat_registered') ? 'true' : 'false'"
                                            class="h-4 w-4 rounded border-gray-300 text-brand-500 focus:ring-brand-500 dark:border-gray-700" />
                                        {{ __('organization.checkout.vat_registered') }}
                                    </label>
                                    <p id="org-vat-registered-error" aria-live="polite"
                                        class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error('vat_registered') flex @else hidden @enderror"
                                        :class="fieldErrorClass('vat_registered')">
                                        <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                        <span x-text="fieldError('vat_registered')">{{ $errors->first('vat_registered') }}</span>
                                    </p>
                                </div>
                            </div>

                            <dl class="rounded-2xl border border-gray-200 bg-gray-50/60 p-4 text-sm dark:border-gray-800 dark:bg-white/[0.03]">
                                <div class="flex items-center justify-between py-1">
                                    <dt class="text-gray-600 dark:text-gray-300">{{ __('organization.checkout.net') }}</dt>
                                    <dd class="font-semibold text-gray-900 dark:text-white">{{ Money::nonBreaking(Money::formatLocalized((int) $quote['net_minor'])) }}</dd>
                                </div>
                                <div class="flex items-center justify-between py-1">
                                    <dt class="text-gray-600 dark:text-gray-300">{{ __('organization.checkout.vat', ['rate' => intdiv((int) $quote['vat_rate_bp'], 100)]) }}</dt>
                                    <dd class="font-semibold text-gray-900 dark:text-white">{{ Money::nonBreaking(Money::formatLocalized((int) $quote['vat_minor'])) }}</dd>
                                </div>
                                <div class="mt-1 flex items-center justify-between border-t border-gray-200 pt-2 dark:border-gray-800">
                                    <dt class="font-semibold text-gray-900 dark:text-white">{{ __('organization.checkout.gross') }}</dt>
                                    <dd class="text-base font-bold text-gray-950 dark:text-white">{{ Money::nonBreaking(Money::formatLocalized((int) $quote['total_gross_minor'])) }}</dd>
                                </div>
                            </dl>
                        </fieldset>
                    @else
                        <fieldset class="space-y-3 border-t border-gray-100 pt-6 dark:border-gray-800">
                            <legend class="text-base font-semibold text-gray-900 dark:text-white">{{ __('organization.checkout.provider') }}<span class="text-error-500">*</span></legend>

                            <div id="org-payment-method" tabindex="-1" class="grid gap-3 focus:outline-none sm:grid-cols-2">
                                @foreach ($providerOptions as $code => $provider)
                                    <label class="flex cursor-pointer items-start gap-3 rounded-2xl border bg-white p-4 transition hover:border-brand-300 dark:bg-white/[0.03] @error('payment_method') border-error-300 dark:border-error-500/50 @else border-gray-200 dark:border-gray-800 @enderror"
                                        :class="{ 'border-error-300': fieldError('payment_method'), 'dark:border-error-500/50': fieldError('payment_method'), 'border-gray-200': ! fieldError('payment_method'), 'dark:border-gray-800': ! fieldError('payment_method') }">
                                        <input type="radio" name="payment_method" value="{{ $code }}" @checked($selectedProvider === $code) required
                                            aria-describedby="org-payment-method-error"
                                            @error('payment_method') aria-invalid="true" @enderror
                                            :aria-invalid="fieldError('payment_method') ? 'true' : 'false'"
                                            class="mt-1 h-4 w-4 border-gray-300 text-brand-500 focus:ring-brand-500 dark:border-gray-700" />
                                        <span class="min-w-0">
                                            <span class="block text-sm font-semibold text-gray-900 dark:text-white">{{ $provider['title'] }}</span>
                                            <span class="mt-0.5 block text-xs text-gray-500 dark:text-gray-400">{{ $provider['description'] }}</span>
                                        </span>
                                    </label>
                                @endforeach
                            </div>

                            @if ($providerOptions === [])
                                <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('organization.checkout.no_provider') }}</p>
                            @endif

                            <p id="org-payment-method-error" aria-live="polite"
                                class="items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error('payment_method') flex @else hidden @enderror"
                                :class="fieldErrorClass('payment_method')">
                                <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                <span x-text="fieldError('payment_method')">{{ $errors->first('payment_method') }}</span>
                            </p>
                        </fieldset>
                    @endif

                    <div class="flex {{ $isInvoice ? 'justify-end' : 'flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between' }} border-t border-gray-100 pt-5 dark:border-gray-800">
                        @unless ($isInvoice)
                            <a href="{{ Localization::path('/organizations/enquiry') }}" class="inline-flex min-h-11 items-center justify-center text-sm font-semibold text-brand-600 underline-offset-2 hover:underline dark:text-brand-300">
                                {{ __('organization.pricing.invoice_enquiry') }}
                            </a>
                        @endunless
                        @if ($isInvoice || $providerOptions !== [])
                            <button type="submit" :disabled="submitting"
                                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-6 text-sm font-semibold text-white shadow-theme-sm transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto">
                                <span x-show="submitting" style="display: none" class="inline-flex h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"></span>
                                <x-menu.icon :name="$isInvoice ? 'article' : 'credit-card'" class="h-4 w-4" x-show="! submitting" aria-hidden="true" />
                                <span x-text="submitting ? @js(__('organization.checkout.saving')) : @js($isInvoice ? __('organization.checkout.submit_invoice') : __('organization.checkout.submit_card'))">{{ $isInvoice ? __('organization.checkout.submit_invoice') : __('organization.checkout.submit_card') }}</span>
                            </button>
                        @endif
                    </div>
                </form>
                @endif
            </div>
        </section>
    </div>
@endsection

@extends('layouts.app')

@php
    use App\Support\Localization;

    $privacyLink = '<a href="'.e(route('legal.privacy', ['locale' => app()->getLocale()])).'" target="_blank" rel="noopener noreferrer" class="font-medium text-brand-500 underline decoration-brand-300 underline-offset-2 hover:text-brand-600 dark:text-brand-400">'
        .e(__('organization.enquiry.consent_link'))
        .'</a>';
    $referenceCountryIds = $countries
        ->filter(fn ($country) => in_array(strtoupper((string) $country->code), array_map('strtoupper', $referenceCountries), true))
        ->pluck('id')
        ->map(fn ($id) => (int) $id)
        ->values()
        ->all();
    $defaultCountryId = $referenceCountryIds[0] ?? null;
    $countryId = (int) old('country_id', $defaultCountryId ?? 0);
    $usesReference = in_array($countryId, $referenceCountryIds, true);
    $regionField = $usesReference ? 'region_id' : 'region_label';
    $districtField = $usesReference ? 'district_id' : 'district_label';
    $leadSent = (bool) session('organization_lead_sent');

    $contactFields = [
        ['contact_name', 'text', 160, true],
        ['contact_job_title', 'text', 120, true],
        ['contact_email', 'email', 255, true],
        ['contact_phone', 'tel', 32, true],
    ];

    $errorAnchors = [
        'organization_name' => 'lead-org',
        'organization_type' => 'lead-type',
        'region_id' => 'lead-region',
        'region_label' => 'lead-region',
        'district_id' => 'lead-district',
        'district_label' => 'lead-district',
        'teacher_count' => 'lead-teachers',
        'student_count' => 'lead-students',
        'note' => 'lead-note',
        'consent' => 'lead-consent',
    ];

    foreach ($contactFields as [$contactField]) {
        $errorAnchors[$contactField] = 'lead-'.$contactField;
    }

    $formState = [
        'countryId' => $countryId ?: null,
        'regionId' => (int) old('region_id', 0) ?: null,
        'districtId' => (int) old('district_id', 0) ?: null,
        'referenceCountryIds' => $referenceCountryIds,
        'geoUrl' => url('/api/v1/geo/regions'),
        'anchors' => $errorAnchors,
        'errors' => $errors->getMessages(),
        'messages' => ['error' => __('common.internal_error')],
        'sent' => $leadSent,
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
                            <x-menu.icon name="support" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('organization.enquiry.title') }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ __('organization.enquiry.description') }}</p>
                </div>
            </div>

            <div class="px-5 py-6 sm:px-6" x-data="organizationForm(@js($formState))">
                <div class="flex flex-col items-center gap-3 rounded-2xl border border-success-200 bg-success-50 px-6 py-12 text-center focus:outline-none focus-visible:ring-2 focus-visible:ring-success-500/40 dark:border-success-500/30 dark:bg-success-500/10"
                    role="status" tabindex="-1" x-ref="successPanel"
                    x-show="sent" @if (! $leadSent) style="display: none" @endif>
                    <span class="inline-flex h-14 w-14 items-center justify-center rounded-full bg-success-100 text-success-600 dark:bg-success-500/20 dark:text-success-200">
                        <x-menu.icon name="check" class="h-7 w-7" aria-hidden="true" />
                    </span>
                    <h2 class="text-base font-semibold text-success-800 dark:text-success-100">{{ __('organization.enquiry.success_title') }}</h2>
                    <p class="max-w-sm text-sm text-success-700 dark:text-success-200">{{ __('organization.enquiry.success_description') }}</p>
                </div>

                <div x-show="! sent" @if ($leadSent) style="display: none" @endif>
                    <div id="lead-error-summary" x-ref="errorSummary" role="alert" tabindex="-1"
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

                    <form method="POST" action="{{ Localization::path('/organizations/enquiry') }}" class="space-y-4"
                        @submit.prevent="submit"
                        @input="clearFieldError($event.target.name)">
                        @csrf

                        <div aria-hidden="true" class="hidden">
                            <label for="lead-website">Website</label>
                            <input id="lead-website" name="website" type="text" tabindex="-1" autocomplete="off" value="" />
                        </div>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <div class="min-w-0">
                                <label for="lead-org" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.enquiry.organization_name') }}<span class="text-error-500">*</span></label>
                                <input id="lead-org" name="organization_name" type="text" required maxlength="160" value="{{ old('organization_name') }}"
                                    aria-describedby="lead-org-error"
                                    @error('organization_name') aria-invalid="true" @enderror
                                    :aria-invalid="fieldError('organization_name') ? 'true' : 'false'"
                                    class="h-11 w-full rounded-xl border bg-white px-3 text-sm text-gray-900 focus:ring-2 dark:bg-white/[0.03] dark:text-white @error('organization_name') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                    :class="fieldClass('organization_name')" />
                                <p id="lead-org-error" aria-live="polite"
                                    class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error('organization_name') flex @else hidden @enderror"
                                    :class="fieldErrorClass('organization_name')">
                                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span x-text="fieldError('organization_name')">{{ $errors->first('organization_name') }}</span>
                                </p>
                            </div>

                            <div class="min-w-0">
                                <label for="lead-type" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.enquiry.organization_type') }}<span class="text-error-500">*</span></label>
                                <select id="lead-type" name="organization_type" required
                                    aria-describedby="lead-type-error"
                                    @error('organization_type') aria-invalid="true" @enderror
                                    :aria-invalid="fieldError('organization_type') ? 'true' : 'false'"
                                    class="h-11 w-full rounded-xl border bg-white px-3 text-sm text-gray-900 focus:ring-2 dark:bg-white/[0.03] dark:text-white @error('organization_type') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                    :class="fieldClass('organization_type')">
                                    @foreach ($organizationTypes as $type)
                                        <option value="{{ $type }}" @selected(old('organization_type') === $type)>{{ __('organization.types.'.$type) }}</option>
                                    @endforeach
                                </select>
                                <p id="lead-type-error" aria-live="polite"
                                    class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error('organization_type') flex @else hidden @enderror"
                                    :class="fieldErrorClass('organization_type')">
                                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span x-text="fieldError('organization_type')">{{ $errors->first('organization_type') }}</span>
                                </p>
                            </div>

                            <div class="min-w-0">
                                <label for="lead-region" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.checkout.region') }}<span class="text-error-500">*</span></label>

                                @if ($usesReference)
                                    <select id="lead-region" name="region_id" x-model.number="regionId" x-on:change="onRegionChange()"
                                        aria-describedby="lead-region-error"
                                        @error('region_id') aria-invalid="true" @enderror
                                        :aria-invalid="fieldError('region_id') ? 'true' : 'false'"
                                        class="h-11 w-full rounded-xl border bg-white px-3 text-sm text-gray-900 focus:ring-2 dark:bg-white/[0.03] dark:text-white @error('region_id') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                        :class="fieldClass('region_id')">
                                        <option value="">{{ __('organization.checkout.region_placeholder') }}</option>
                                        <template x-for="region in regions" :key="region.id">
                                            <option :value="region.id" x-text="region.name"></option>
                                        </template>
                                    </select>
                                @else
                                    <input id="lead-region" name="region_label" type="text" maxlength="120" value="{{ old('region_label') }}"
                                        aria-describedby="lead-region-error"
                                        @error('region_label') aria-invalid="true" @enderror
                                        :aria-invalid="fieldError('region_label') ? 'true' : 'false'"
                                        class="h-11 w-full rounded-xl border bg-white px-3 text-sm text-gray-900 focus:ring-2 dark:bg-white/[0.03] dark:text-white @error('region_label') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                        :class="fieldClass('region_label')" />
                                @endif

                                <p id="lead-region-error" aria-live="polite"
                                    class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error($regionField) flex @else hidden @enderror"
                                    :class="fieldErrorClass('{{ $regionField }}')">
                                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span x-text="fieldError('{{ $regionField }}')">{{ $errors->first($regionField) }}</span>
                                </p>
                            </div>

                            <div class="min-w-0">
                                <label for="lead-district" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.checkout.district') }}<span class="text-error-500">*</span></label>

                                @if ($usesReference)
                                    <select id="lead-district" name="district_id" x-model.number="districtId" :disabled="! regionId || loadingDistricts"
                                        aria-describedby="lead-district-error"
                                        @error('district_id') aria-invalid="true" @enderror
                                        :aria-invalid="fieldError('district_id') ? 'true' : 'false'"
                                        class="h-11 w-full rounded-xl border bg-white px-3 text-sm text-gray-900 focus:ring-2 disabled:opacity-50 dark:bg-white/[0.03] dark:text-white @error('district_id') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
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
                                    <input id="lead-district" name="district_label" type="text" maxlength="120" value="{{ old('district_label') }}"
                                        aria-describedby="lead-district-error"
                                        @error('district_label') aria-invalid="true" @enderror
                                        :aria-invalid="fieldError('district_label') ? 'true' : 'false'"
                                        class="h-11 w-full rounded-xl border bg-white px-3 text-sm text-gray-900 focus:ring-2 dark:bg-white/[0.03] dark:text-white @error('district_label') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                        :class="fieldClass('district_label')" />
                                @endif

                                <p id="lead-district-error" aria-live="polite"
                                    class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error($districtField) flex @else hidden @enderror"
                                    :class="fieldErrorClass('{{ $districtField }}')">
                                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span x-text="fieldError('{{ $districtField }}')">{{ $errors->first($districtField) }}</span>
                                </p>
                            </div>

                            @foreach ($contactFields as [$field, $inputType, $max, $required])
                                <div>
                                    <label for="lead-{{ $field }}" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.enquiry.'.$field) }}@if ($required)<span class="text-error-500">*</span>@endif</label>
                                    <input id="lead-{{ $field }}" name="{{ $field }}" type="{{ $inputType }}" maxlength="{{ $max }}" @if ($required) required @endif value="{{ old($field) }}"
                                        aria-describedby="lead-{{ $field }}-error"
                                        @error($field) aria-invalid="true" @enderror
                                        :aria-invalid="fieldError('{{ $field }}') ? 'true' : 'false'"
                                        class="h-11 w-full rounded-xl border bg-white px-3 text-sm text-gray-900 focus:ring-2 dark:bg-white/[0.03] dark:text-white @error($field) border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                        :class="fieldClass('{{ $field }}')" />
                                    <p id="lead-{{ $field }}-error" aria-live="polite"
                                        class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error($field) flex @else hidden @enderror"
                                        :class="fieldErrorClass('{{ $field }}')">
                                        <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                        <span x-text="fieldError('{{ $field }}')">{{ $errors->first($field) }}</span>
                                    </p>
                                </div>
                            @endforeach

                            <div class="min-w-0">
                                <label for="lead-teachers" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.enquiry.teacher_count') }}<span class="text-error-500">*</span></label>
                                <input id="lead-teachers" name="teacher_count" type="number" min="1" required value="{{ old('teacher_count') }}"
                                    aria-describedby="lead-teachers-error"
                                    @error('teacher_count') aria-invalid="true" @enderror
                                    :aria-invalid="fieldError('teacher_count') ? 'true' : 'false'"
                                    class="h-11 w-full rounded-xl border bg-white px-3 text-sm text-gray-900 focus:ring-2 dark:bg-white/[0.03] dark:text-white @error('teacher_count') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                    :class="fieldClass('teacher_count')" />
                                <p id="lead-teachers-error" aria-live="polite"
                                    class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error('teacher_count') flex @else hidden @enderror"
                                    :class="fieldErrorClass('teacher_count')">
                                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span x-text="fieldError('teacher_count')">{{ $errors->first('teacher_count') }}</span>
                                </p>
                            </div>

                            <div class="min-w-0">
                                <label for="lead-students" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.enquiry.student_count') }}</label>
                                <input id="lead-students" name="student_count" type="number" min="0" value="{{ old('student_count') }}"
                                    aria-describedby="lead-students-error"
                                    @error('student_count') aria-invalid="true" @enderror
                                    :aria-invalid="fieldError('student_count') ? 'true' : 'false'"
                                    class="h-11 w-full rounded-xl border bg-white px-3 text-sm text-gray-900 focus:ring-2 dark:bg-white/[0.03] dark:text-white @error('student_count') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                    :class="fieldClass('student_count')" />
                                <p id="lead-students-error" aria-live="polite"
                                    class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error('student_count') flex @else hidden @enderror"
                                    :class="fieldErrorClass('student_count')">
                                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span x-text="fieldError('student_count')">{{ $errors->first('student_count') }}</span>
                                </p>
                            </div>

                            <div class="min-w-0 sm:col-span-2">
                                <label for="lead-note" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.enquiry.note') }}</label>
                                <textarea id="lead-note" name="note" rows="4" maxlength="2000"
                                    aria-describedby="lead-note-error"
                                    @error('note') aria-invalid="true" @enderror
                                    :aria-invalid="fieldError('note') ? 'true' : 'false'"
                                    class="w-full rounded-xl border bg-white px-3 py-2 text-sm text-gray-900 focus:ring-2 dark:bg-white/[0.03] dark:text-white @error('note') border-error-300 focus:border-error-500 focus:ring-error-500/30 dark:border-error-500/50 @else border-gray-300 focus:border-brand-500 focus:ring-brand-500/30 dark:border-gray-700 @enderror"
                                    :class="fieldClass('note')">{{ old('note') }}</textarea>
                                <p id="lead-note-error" aria-live="polite"
                                    class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error('note') flex @else hidden @enderror"
                                    :class="fieldErrorClass('note')">
                                    <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span x-text="fieldError('note')">{{ $errors->first('note') }}</span>
                                </p>
                            </div>
                        </div>

                        <div>
                            <label class="flex items-start gap-2 text-sm text-gray-700 dark:text-gray-200">
                                <input id="lead-consent" type="checkbox" name="consent" value="1" required @checked(old('consent'))
                                    aria-describedby="lead-consent-error"
                                    @error('consent') aria-invalid="true" @enderror
                                    :aria-invalid="fieldError('consent') ? 'true' : 'false'"
                                    class="mt-0.5 h-4 w-4 rounded border-gray-300 text-brand-500 focus:ring-brand-500 dark:border-gray-700" />
                                <span class="min-w-0">{!! __('organization.enquiry.consent', ['privacy' => $privacyLink]) !!}</span>
                            </label>
                            <p id="lead-consent-error" aria-live="polite"
                                class="mt-1.5 items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error('consent') flex @else hidden @enderror"
                                :class="fieldErrorClass('consent')">
                                <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                <span x-text="fieldError('consent')">{{ $errors->first('consent') }}</span>
                            </p>
                        </div>

                        <div class="flex justify-end pt-2">
                            <button type="submit" :disabled="submitting"
                                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-6 text-sm font-semibold text-white shadow-theme-sm transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto">
                                <span x-show="submitting" style="display: none" class="inline-flex h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent"></span>
                                <x-menu.icon name="paper-airplane" class="h-4 w-4" x-show="! submitting" aria-hidden="true" />
                                <span x-text="submitting ? @js(__('organization.checkout.saving')) : @js(__('organization.enquiry.submit'))">{{ __('organization.enquiry.submit') }}</span>
                            </button>
                        </div>

                        <input type="hidden" name="country_id" value="{{ $countryId ?: '' }}" :value="countryId ?? ''" />
                    </form>
                </div>
            </div>
        </section>
    </div>
@endsection

@props(['active', 'icon', 'heading', 'description', 'canManage' => false, 'organization' => null])

@php
    use App\Support\Localization;

    $named = $organization ? '?organization='.$organization->uuid : '';
    $tabs = array_values(array_filter([
        ['key' => 'overview', 'label' => __('organization.console.overview.title'), 'icon' => 'dashboard', 'href' => Localization::path('/dashboard/organization').$named],
        $canManage ? ['key' => 'members', 'label' => __('organization.console.members.title'), 'icon' => 'users', 'href' => Localization::path('/dashboard/organization/members').$named] : null,
        $canManage ? ['key' => 'usage', 'label' => __('organization.console.usage.title'), 'icon' => 'bar-chart', 'href' => Localization::path('/dashboard/organization/usage').$named] : null,
        $canManage ? ['key' => 'billing', 'label' => __('organization.console.billing.title'), 'icon' => 'credit-card', 'href' => Localization::path('/dashboard/organization/billing').$named] : null,
    ]));
@endphp

<section class="overflow-hidden rounded-[10px] border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
    <div class="border-b border-gray-100 px-5 py-5 dark:border-gray-800 sm:px-6">
        <div class="dashboard-page-header">
            <div class="dashboard-page-heading">
                <span class="dashboard-page-icon">
                    <x-menu.icon :name="$icon" class="h-6 w-6" />
                </span>
                <div class="dashboard-page-copy">
                    <h1 class="dashboard-page-title">{{ $heading }}</h1>
                    @if ($organization)
                        <p class="mt-1 break-words text-sm font-medium text-gray-600 dark:text-gray-300" data-organization-name>{{ $organization->name }}</p>
                    @endif
                </div>
            </div>
            <p class="dashboard-page-subtitle">{{ $description }}</p>
        </div>
    </div>

    @if (count($tabs) > 1)
        <nav class="flex gap-1 overflow-x-auto border-b border-gray-100 px-5 py-2 dark:border-gray-800 sm:px-6">
            @foreach ($tabs as $tab)
                <a href="{{ $tab['href'] }}"
                    @if ($tab['key'] === $active) aria-current="page" @endif
                    class="inline-flex shrink-0 items-center gap-2 rounded-xl px-3 py-2 text-sm font-semibold transition {{ $tab['key'] === $active
                        ? 'bg-brand-50 text-brand-700 dark:bg-brand-500/10 dark:text-brand-200'
                        : 'text-gray-600 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-white/[0.06]' }}">
                    <x-menu.icon :name="$tab['icon']" class="h-4 w-4 shrink-0" aria-hidden="true" />
                    {{ $tab['label'] }}
                </a>
            @endforeach
        </nav>
    @endif

    <div class="px-5 py-6 sm:px-6">
        @if (session('status'))
            <div class="mb-5 flex items-start gap-3 rounded-2xl border border-success-200 bg-success-50 p-4 text-sm text-success-700 dark:border-success-500/30 dark:bg-success-500/10 dark:text-success-200">
                <x-menu.icon name="check" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                <span class="min-w-0">{{ session('status') }}</span>
            </div>
        @endif

        @if ($errors->any())
            <div role="alert" tabindex="-1" x-data x-init="$nextTick(() => $el.focus())" class="mb-5 flex items-start gap-3 rounded-2xl border border-error-200 bg-error-50 p-4 text-sm text-error-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-error-500/40 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-200">
                <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                <ul class="min-w-0 space-y-1">
                    @foreach ($errors->all() as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{ $slot }}
    </div>
</section>

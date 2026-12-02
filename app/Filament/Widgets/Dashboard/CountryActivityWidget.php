<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Widgets\Dashboard\Concerns\InteractsWithDashboardAnalytics;
use App\Filament\Widgets\Dashboard\Concerns\LabelsCountries;
use App\Services\Admin\AdminDashboardAnalyticsService;
use App\Support\DateLocale;
use Carbon\CarbonImmutable;
use Filament\Widgets\Widget;

class CountryActivityWidget extends Widget
{
    use InteractsWithDashboardAnalytics;
    use LabelsCountries;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = [
        'default' => 1,
        'md' => 'full',
    ];

    protected string $view = 'filament.widgets.dashboard.country-activity';

    protected ?string $placeholderHeight = '420px';

    public string $range = 'today';

    public string $audience = 'all';

    public static function canView(): bool
    {
        return static::canViewUserMetrics();
    }

    /**
     * @return array<int, array{key:string,label:string}>
     */
    public function getRangeOptions(): array
    {
        return array_map(
            fn (string $range): array => ['key' => $range, 'label' => __('admin.country_activity.ranges.'.$range)],
            AdminDashboardAnalyticsService::COUNTRY_RANGES,
        );
    }

    public function setRange(string $range): void
    {
        abort_unless(static::canView(), 403);

        $this->range = $this->analytics()->canonicalCountryRange($range);
    }

    /**
     * @return array<int, array{key:string,label:string}>
     */
    public function getAudienceOptions(): array
    {
        return array_map(
            fn (string $audience): array => ['key' => $audience, 'label' => __('admin.country_activity.audiences.'.$audience)],
            AdminDashboardAnalyticsService::COUNTRY_AUDIENCES,
        );
    }

    public function setAudience(string $audience): void
    {
        abort_unless(static::canView(), 403);

        $this->audience = $this->analytics()->canonicalCountryAudience($audience);
    }

    public function getTitle(): string
    {
        return __('admin.country_activity.titles.'.$this->analytics()->canonicalCountryRange($this->range));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getActivity(): ?array
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return null;
        }

        return $this->resolveMetric(function () use ($actor): array {
            $this->range = $this->analytics()->canonicalCountryRange($this->range);
            $this->audience = $this->analytics()->canonicalCountryAudience($this->audience);

            return $this->analytics()->countryActivity($actor, $this->range, $this->audience);
        });
    }

    public function share(int $users, int $total): float
    {
        return $total > 0 ? round($users / $total * 100, 1) : 0.0;
    }

    public function formatShare(int $users, int $total): string
    {
        return number_format($this->share($users, $total), 1, '.', ' ').'%';
    }

    public function formatCount(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }

    public function formatAsOf(?string $asOf): string
    {
        return $asOf === null ? '—' : CarbonImmutable::parse($asOf)->setTimezone((string) config('app.timezone'))->format('H:i');
    }

    public function formatDate(?string $date): string
    {
        return $date === null ? '—' : CarbonImmutable::parse($date)->locale(DateLocale::carbon())->translatedFormat('d M Y');
    }
}

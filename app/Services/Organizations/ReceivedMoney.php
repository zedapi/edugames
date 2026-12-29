<?php

namespace App\Services\Organizations;

use App\Models\OrganizationLicenceEntry;
use App\Models\OrganizationSubscription;
use App\Support\Money;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Money our staff took for a licence outside the site, as they entered it.
 */
final readonly class ReceivedMoney
{
    public const VIA_BANK = 'bank';

    public const VIA_CASH = 'cash';

    public const TIMEZONE = 'Asia/Tashkent';

    public const REFERENCE_MAX_LENGTH = 120;

    private function __construct(
        public int $amountMinor,
        public string $via,
        public Carbon $receivedAt,
        public string $reference,
    ) {}

    /**
     * An empty sum and a zero are no money at all.
     */
    public static function entered(int|float|string|null $sum, ?string $via, ?string $day, ?string $reference): ?self
    {
        $typed = str_replace([' ', ','], ['', '.'], trim((string) $sum));

        if ($typed !== '' && (! is_numeric($typed) || (float) $typed < 0)) {
            throw self::refusal('received_sum', 'received_sum_invalid');
        }

        $amountMinor = Money::toMinor($sum);

        if ($amountMinor === 0) {
            return null;
        }

        if (! in_array($via, [self::VIA_BANK, self::VIA_CASH], true)) {
            throw self::refusal('received_via', 'received_via_missing');
        }

        try {
            $receivedAt = Carbon::createFromFormat('!Y-m-d', substr(trim((string) $day), 0, 10), self::TIMEZONE);
        } catch (InvalidFormatException) {
            $receivedAt = null;
        }

        if (! $receivedAt instanceof Carbon) {
            throw self::refusal('received_on', 'received_day_missing');
        }

        return new self(
            $amountMinor,
            $via,
            $receivedAt->setTimezone((string) config('app.timezone')),
            $via === self::VIA_CASH ? '' : mb_substr(trim((string) $reference), 0, self::REFERENCE_MAX_LENGTH),
        );
    }

    public function assertFits(OrganizationSubscription $licence, OrganizationLicenceEntry $entry, int $priceMinor): void
    {
        if ($this->amountMinor > $priceMinor) {
            throw self::refusal('received_sum', 'received_sum_above_price', [
                'max' => Money::format($priceMinor, (string) $licence->currency),
            ]);
        }

        if ($this->receivedAt->isFuture()) {
            throw self::refusal('received_on', 'received_day_future');
        }

        $earliest = self::earliestDay($licence, $entry);

        if ($earliest !== null && $this->receivedAt->lessThan($earliest)) {
            throw self::refusal('received_on', 'received_day_too_early', ['date' => $earliest->format('d.m.Y')]);
        }
    }

    /**
     * A period that has not begun is paid ahead, so its money is bounded by the beginning of
     * the licence itself.
     */
    public static function earliestDay(OrganizationSubscription $licence, OrganizationLicenceEntry $entry): ?Carbon
    {
        $began = $entry->starts_at?->isFuture() === true ? ($licence->starts_at ?: $licence->current_period_starts_at) : $entry->starts_at;

        return $began === null ? null : Carbon::instance($began)->setTimezone(self::TIMEZONE)->startOfDay();
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function refusal(string $field, string $key, array $replace = []): ValidationException
    {
        return ValidationException::withMessages([$field => __('admin.organizations.'.$key, $replace)]);
    }
}

<?php

namespace App\Support;

use App\Models\LegalDocumentVersion;
use App\Services\Games\GameSetQuota;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

class LegalDocuments
{
    public static function version(string $document): string
    {
        return (string) config('legal.versions.'.$document, '');
    }

    /**
     * Every document `config/legal.php` carries a current version for, which is the set the
     * archive must hold a published snapshot of — wider than `consent_documents`, because
     * the refund and cookie texts are published without being accepted.
     *
     * @return array<string, string>
     */
    public static function versions(): array
    {
        $versions = config('legal.versions', []);

        if (! is_array($versions)) {
            return [];
        }

        $documents = [];

        foreach ($versions as $document => $version) {
            $document = (string) $document;
            $version = (string) $version;

            if ($document !== '' && $version !== '') {
                $documents[$document] = $version;
            }
        }

        return $documents;
    }

    /**
     * The values the published legal text substitutes into its `:placeholder` tokens. Each
     * one is read from the config the corresponding sweep reads, and each floor is the same
     * floor the command applies, so a published window can never be a different number from
     * the enforced one. The page renders this map and so does the archived snapshot.
     *
     * @return array<string, string>
     */
    public static function placeholders(?string $locale = null): array
    {
        return [
            ':email' => (string) __('legal.contact_email', [], $locale),
            ':days' => (string) self::identifierRetentionDays(),
            // PruneEmailSuppressionsCommand.
            ':suppression_days' => (string) max(30, (int) config('edugames.notifications.email.suppression_retention_days', 730)),
            // PruneFreeGameRankingsCommand.
            ':guest_days' => (string) max(1, (int) config('games.free_game_rankings.guest_retention_days', 365)),
            // PruneLibraryBookEventsCommand.
            ':library_event_days' => (string) max(7, (int) config('edugames.library.event_retention_days', 90)),
            // CampaignAttributionService's cookie.
            ':attribution_days' => (string) max(1, (int) config('edugames.attribution.cookie_days', 90)),
            // ReferralService's cookie.
            ':referral_days' => (string) max(1, (int) config('edugames.referral.window_days', 30)),
            ':fair_use_sets' => (string) app(GameSetQuota::class)->fairUseLimit(),
            ':fair_use_days' => (string) app(GameSetQuota::class)->fairUseWindowDays(),
            ...self::monthlyGameSets(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function monthlyGameSets(): array
    {
        $values = [];

        foreach (['plus', 'premium', 'team'] as $code) {
            $values[':'.$code.'_game_sets'] = (string) max(0, (int) config('plans.game_set_monthly_quotas.'.$code, 0));
        }

        return $values;
    }

    /**
     * Days a consent record keeps the IP and User-Agent it was accepted with. The
     * published privacy text renders this same number, so the disclosure can never
     * drift from what the sweep enforces. A non-positive value disables the sweep,
     * which is why the floor is one day rather than zero.
     */
    public static function identifierRetentionDays(): int
    {
        return max(1, (int) config('legal.identifier_retention_days', 365));
    }

    /**
     * @return array<int, string>
     */
    public static function consentDocuments(): array
    {
        $documents = config('legal.consent_documents', []);

        return is_array($documents) ? array_values(array_filter(array_map('strval', $documents))) : [];
    }

    /**
     * @param  array<int, string>|null  $only
     * @return array<string, string>
     */
    public static function consentVersions(?array $only = null): array
    {
        $versions = [];
        $documents = $only === null
            ? self::consentDocuments()
            : array_values(array_intersect(self::consentDocuments(), $only));

        foreach ($documents as $document) {
            $version = self::version($document);

            if ($version !== '') {
                $versions[$document] = $version;
            }
        }

        return $versions;
    }

    /**
     * The day the version in force took effect, which is the archived row's `effective_at` and
     * not the version label: a label may legitimately name a later day than the one the text
     * started applying on, and printing the label as a date publishes a future date today.
     * Falls back to the label only while no snapshot is published for it.
     */
    public static function updatedOn(string $document): string
    {
        $version = self::version($document);

        if ($version === '') {
            return '';
        }

        try {
            $effectiveAt = LegalDocumentVersion::publishedVersion($document, $version, withSnapshot: false)?->effective_at;
        } catch (Throwable) {
            // The legal pages are public and must render when the archive cannot be read at all.
            $effectiveAt = null;
        }

        return self::formatDate($effectiveAt ?? $version);
    }

    /**
     * The one date format the legal surface publishes, so an archived version's effective
     * date can never read differently from the date the document page prints.
     */
    public static function formatDate(CarbonInterface|string $value): string
    {
        $locale = app()->getLocale();
        $formatted = Carbon::parse($value)
            ->locale($locale === 'uz' ? 'uz_Latn' : $locale)
            ->isoFormat(__('legal.updated_format'));

        return $locale === 'uz' ? Str::lower($formatted) : $formatted;
    }
}

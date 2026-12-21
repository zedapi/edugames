<?php

namespace App\Support;

use App\Models\UserAttribution;
use Illuminate\Http\Request;

/**
 * One campaign arrival, normalised. Built from the query string only: a body parameter
 * named `utm_source` is somebody posting a form, not somebody arriving on a campaign.
 */
final class CampaignTouch
{
    /**
     * The nine parameters Google Analytics documents, in its own order
     * (support.google.com/analytics/answer/10917952). `utm_creative_format` and
     * `utm_marketing_tactic` are recognised so they cannot be mistaken for an untagged
     * arrival, and dropped after that: Google states neither "is currently reported".
     */
    public const PARAMETERS = [
        'utm_id',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_source_platform',
        'utm_term',
        'utm_content',
        'utm_creative_format',
        'utm_marketing_tactic',
    ];

    /**
     * Click identifiers, most trusted first. The first three are Google's own documented
     * precedence, verbatim: "When more than one identifier is present, Google Ads uses them
     * in the following order of precedence: gclid, then wbraid, then gbraid"
     * (developers.google.com/google-ads/api/docs/conversions/upload-clicks). Each maps to the
     * network that appends it and the medium that network's parameter implies: `fbclid` rides
     * on every outbound Facebook link, paid or not, so it is never read as paid traffic.
     *
     * @var array<string, array{source: string, medium: string}>
     */
    public const CLICK_IDS = [
        'gclid' => ['source' => 'google', 'medium' => 'cpc'],
        'wbraid' => ['source' => 'google', 'medium' => 'cpc'],
        'gbraid' => ['source' => 'google', 'medium' => 'cpc'],
        'dclid' => ['source' => 'google', 'medium' => 'display'],
        'yclid' => ['source' => 'yandex', 'medium' => 'cpc'],
        'fbclid' => ['source' => 'facebook', 'medium' => UserAttribution::MEDIUM_REFERRAL],
    ];

    private const LOWER_CASED = ['source', 'medium', 'campaign', 'source_platform', 'term', 'content'];

    private const SHORT_KEYS = [
        'source' => 's',
        'medium' => 'm',
        'campaign' => 'c',
        'campaign_id' => 'ci',
        'source_platform' => 'sp',
        'term' => 't',
        'content' => 'ct',
        'click_id_type' => 'kt',
        'click_id' => 'k',
        'referrer_host' => 'r',
        'landing_path' => 'p',
        'touch_at' => 'at',
    ];

    /**
     * Dropped, in this order, when the encoded payload will not fit the cap. The click
     * identifier goes before the campaign name because this application cannot resolve a
     * GCLID into a campaign, so the name is the field the report is actually built from.
     * `source`, `medium`, `click_id_type` and `touch_at` are never dropped.
     */
    private const DROPPABLE = [
        'content',
        'term',
        'source_platform',
        'landing_path',
        'referrer_host',
        'campaign_id',
        'click_id',
        'campaign',
    ];

    /**
     * @param  array<string, string|null>  $values
     */
    private function __construct(private readonly array $values) {}

    public static function fromRequest(Request $request): ?self
    {
        $tagged = [];

        foreach (self::PARAMETERS as $parameter) {
            $value = self::normalize(QueryParam::nullable($request, $parameter), self::isLowerCased($parameter));

            if ($value !== null) {
                $tagged[$parameter] = $value;
            }
        }

        [$clickType, $clickId] = self::clickIdentifier($request);
        $referrerHost = self::externalReferrerHost($request);

        if ($tagged !== []) {
            // Manual tagging wins over the click identifier here, which inverts Google's own
            // rule for its own property. Google prefers the auto-tagged value because it can
            // resolve a GCLID into a campaign; this application cannot, so the only values it
            // can report are the ones the marketer wrote.
            $source = $tagged['utm_source'] ?? UserAttribution::NOT_SET;
            $medium = $tagged['utm_medium'] ?? UserAttribution::NOT_SET;
        } elseif ($clickType !== null) {
            $source = self::CLICK_IDS[$clickType]['source'];
            $medium = self::CLICK_IDS[$clickType]['medium'];
        } elseif ($referrerHost !== null) {
            $source = $referrerHost;
            $medium = UserAttribution::MEDIUM_REFERRAL;
        } else {
            return null;
        }

        return new self([
            'source' => $source,
            'medium' => $medium,
            'campaign' => $tagged['utm_campaign'] ?? null,
            'campaign_id' => $tagged['utm_id'] ?? null,
            'source_platform' => $tagged['utm_source_platform'] ?? null,
            'term' => $tagged['utm_term'] ?? null,
            'content' => $tagged['utm_content'] ?? null,
            'click_id_type' => $clickType,
            'click_id' => $clickId,
            'referrer_host' => $referrerHost,
            'landing_path' => self::normalize('/'.ltrim($request->path(), '/'), false),
            'touch_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromShortArray(array $payload): ?self
    {
        $values = [];

        foreach (self::SHORT_KEYS as $key => $short) {
            $value = $payload[$short] ?? null;
            $values[$key] = is_string($value) || is_int($value)
                ? self::normalize((string) $value, self::isLowerCased($key))
                : null;
        }

        if (($values['source'] ?? null) === null || ($values['medium'] ?? null) === null) {
            return null;
        }

        return new self($values);
    }

    /**
     * @return array<string, string|null>
     */
    public function toShortArray(): array
    {
        $payload = [];

        foreach (self::SHORT_KEYS as $key => $short) {
            if (($this->values[$key] ?? null) !== null) {
                $payload[$short] = $this->values[$key];
            }
        }

        return $payload;
    }

    /**
     * @return array<string, string|null>
     */
    public function columns(string $prefix): array
    {
        $columns = [];

        foreach (self::SHORT_KEYS as $key => $short) {
            $columns[$prefix.'_'.$key] = $this->values[$key] ?? null;
        }

        return $columns;
    }

    public function value(string $key): ?string
    {
        return $this->values[$key] ?? null;
    }

    /**
     * The same touch with the fields the cap could not hold removed, or null when the whole
     * drop order is exhausted and it still does not fit — two 255-character values alone can
     * exceed a small cap, and an oversized cookie is never written. The dropped keys are
     * returned so the caller can log which ones went, never their values.
     *
     * @return array{0: self|null, 1: list<string>}
     */
    public function reducedTo(int $maxBytes): array
    {
        $values = $this->values;
        $dropped = [];
        $queue = self::DROPPABLE;

        while (strlen((string) json_encode((new self($values))->toShortArray())) > $maxBytes) {
            if ($queue === []) {
                return [null, $dropped];
            }

            $key = array_shift($queue);

            if (($values[$key] ?? null) === null) {
                continue;
            }

            $values[$key] = null;
            $dropped[] = $key;
        }

        return [new self($values), $dropped];
    }

    private static function isLowerCased(string $key): bool
    {
        return in_array(str_starts_with($key, 'utm_') ? substr($key, 4) : $key, self::LOWER_CASED, true);
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private static function clickIdentifier(Request $request): array
    {
        foreach (array_keys(self::CLICK_IDS) as $parameter) {
            $value = self::normalize(QueryParam::nullable($request, $parameter), false);

            if ($value !== null) {
                return [$parameter, $value];
            }
        }

        return [null, null];
    }

    private static function externalReferrerHost(Request $request): ?string
    {
        $host = strtolower((string) parse_url((string) $request->headers->get('referer'), PHP_URL_HOST));

        if ($host === '' || self::isInternalHost($host)) {
            return null;
        }

        return self::normalize($host, true);
    }

    private static function isInternalHost(string $host): bool
    {
        $bare = preg_replace('/^www\./', '', $host) ?? $host;
        $own = [];

        foreach ([(string) parse_url((string) config('app.url'), PHP_URL_HOST), (string) config('admin.panel.domain')] as $candidate) {
            $candidate = strtolower(trim($candidate));

            if ($candidate !== '') {
                $own[] = preg_replace('/^www\./', '', $candidate) ?? $candidate;
            }
        }

        foreach ((array) config('edugames.attribution.internal_hosts', []) as $candidate) {
            $candidate = strtolower(trim((string) $candidate));

            if ($candidate !== '') {
                $own[] = preg_replace('/^www\./', '', $candidate) ?? $candidate;
            }
        }

        return in_array($bare, $own, true);
    }

    private static function normalize(mixed $value, bool $lower): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $text = preg_replace('/[\p{C}]+/u', ' ', (string) $value) ?? '';
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if ($text === '') {
            return null;
        }

        if ($lower) {
            $text = mb_strtolower($text);
        }

        return mb_substr($text, 0, max(1, (int) config('edugames.attribution.value_max_length', 255)));
    }
}

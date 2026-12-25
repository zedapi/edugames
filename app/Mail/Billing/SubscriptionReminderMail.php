<?php

namespace App\Mail\Billing;

use App\Mail\Concerns\RetriesThroughMailOutage;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\SubscriptionReminderService;
use App\Support\BrandAssets;
use App\Support\Localization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

class SubscriptionReminderMail extends Mailable implements ShouldQueue
{
    use Queueable, RetriesThroughMailOutage, SerializesModels;

    private const SHAPE_EXPIRING = 'expiring';

    private const SHAPE_TODAY = 'today';

    private const SHAPE_LAPSED = 'lapsed';

    private const SHAPE_PLAN_CHANGE = 'plan_change';

    private const SHAPE_HELD = 'held';

    /**
     * `$frozenSets` is the figure the sweep already wrote into the win-back
     * notification, carried through the delivery attempt so the two surfaces
     * cannot name different counts for one account.
     */
    public function __construct(
        public Subscription $subscription,
        public int $days,
        public int $frozenSets = 0,
        public ?Subscription $next = null,
    ) {}

    public function envelope(): Envelope
    {
        $locale = $this->resolvedLocale();

        return new Envelope(
            subject: __($this->copyKey().'_subject', $this->copyParams($locale), $locale),
        );
    }

    public function content(): Content
    {
        $locale = $this->resolvedLocale();
        $user = $this->subscription->user;
        $name = trim((string) (($user instanceof User ? ($user->name ?: $user->username ?: Str::before((string) $user->email, '@')) : null) ?: __('notifications.senders.user', [], $locale)));
        $shape = $this->shape();
        $params = $this->copyParams($locale);
        $planChange = $shape === self::SHAPE_PLAN_CHANGE;
        $planChangeKind = $planChange && $this->next instanceof Subscription
            ? app(SubscriptionReminderService::class)->planChangeKind($this->next)
            : null;

        $charge = $planChangeKind === SubscriptionReminderService::PLAN_CHANGE_CHARGE;
        $copy = $this->copyKey();

        return new Content(
            view: 'emails.billing.subscription-reminder',
            text: 'emails.billing.subscription-reminder-text',
            with: [
                'locale' => $locale,
                'appName' => config('app.name', 'EduGames.uz'),
                'logoUrl' => BrandAssets::logoWhiteUrl(),
                'subject' => __($copy.'_subject', $params, $locale),
                'preheader' => __($charge && $this->days !== 0 ? 'billing.reminders.plan_change_charge_preheader' : $copy.'_preheader', $params, $locale),
                'headerCaption' => __('billing.receipt.brand_tagline', [], $locale),
                'badge' => __(match (true) {
                    $shape === self::SHAPE_HELD => 'billing.reminders.held_badge',
                    $planChange => 'billing.reminders.plan_change_badge',
                    default => 'billing.reminders.badge',
                }, [], $locale),
                'headline' => __($copy.'_headline', $params, $locale),
                'greeting' => __('billing.reminders.greeting', ['name' => $name], $locale),
                'intro' => __(match (true) {
                    $charge && $this->days === 0 => 'billing.reminders.plan_change_today_charge_intro',
                    $charge => 'billing.reminders.plan_change_charge_intro',
                    default => $copy.'_intro',
                }, $params, $locale),
                'highlight' => $planChange || $shape === self::SHAPE_HELD ? null : $this->highlight($locale),
                'note' => __(match ($shape) {
                    self::SHAPE_LAPSED => 'billing.reminders.lapsed_note',
                    self::SHAPE_HELD => 'billing.reminders.held_note',
                    self::SHAPE_PLAN_CHANGE => match ($planChangeKind) {
                        SubscriptionReminderService::PLAN_CHANGE_CHARGE => 'billing.reminders.plan_change_charge_note',
                        SubscriptionReminderService::PLAN_CHANGE_PAID => 'billing.reminders.plan_change_paid_note',
                        default => 'billing.reminders.plan_change_note',
                    },
                    default => 'billing.reminders.note',
                }, [], $locale),
                'ctaText' => __(match (true) {
                    $shape === self::SHAPE_HELD => 'billing.reminders.held_cta',
                    $charge => 'billing.reminders.plan_change_charge_cta',
                    $planChange => 'billing.reminders.plan_change_cta',
                    default => 'billing.reminders.cta',
                }, [], $locale),
                'pricingUrl' => Localization::configuredAbsoluteUrl(match (true) {
                    $shape === self::SHAPE_HELD => Localization::path('/pricing', $locale),
                    $charge => Localization::path('/payments', $locale).'#auto',
                    $planChange => Localization::path('/dashboard', $locale),
                    default => Localization::path('/pricing', $locale),
                }),
                'supportLabel' => __('billing.receipt.support', [], $locale),
                'supportUrl' => Localization::configuredAbsoluteUrl(Localization::path('/support', $locale)),
                'footerText' => __('auth.mail.footer', [], $locale),
            ],
        );
    }

    /**
     * The sign carries the direction (O-28): a negative offset is a period that has
     * already ended, so the copy speaks in the past tense and never renders a day count.
     */
    private function shape(): string
    {
        return match (true) {
            $this->days === SubscriptionReminderService::HELD_RENEWAL_DAYS => self::SHAPE_HELD,
            $this->days < 0 => self::SHAPE_LAPSED,
            $this->next instanceof Subscription => self::SHAPE_PLAN_CHANGE,
            $this->days === 0 => self::SHAPE_TODAY,
            default => self::SHAPE_EXPIRING,
        };
    }

    /**
     * The lapsed mail names the same freeze figure the sweep put in the notification and
     * says nothing when it is zero, so the two surfaces cannot report different counts for
     * one account. `days_line` is never reached with a negative number.
     */
    private function highlight(string $locale): ?string
    {
        return match ($this->shape()) {
            self::SHAPE_LAPSED => $this->frozenSets > 0
                ? trans_choice('billing.reminders.lapsed_sets_line', $this->frozenSets, ['sets' => $this->frozenSets], $locale)
                : null,
            self::SHAPE_TODAY => null,
            default => trans_choice('billing.reminders.days_line', $this->days, ['days' => $this->days], $locale),
        };
    }

    private function copyKey(): string
    {
        $shape = $this->shape();

        if ($shape !== self::SHAPE_PLAN_CHANGE || $this->days !== 0 || ! $this->next instanceof Subscription) {
            return 'billing.reminders.'.$shape;
        }

        return app(SubscriptionReminderService::class)->planChangeKind($this->next) === SubscriptionReminderService::PLAN_CHANGE_CHARGE
            ? 'billing.reminders.plan_change_today_charge'
            : 'billing.reminders.plan_change_today';
    }

    /**
     * @return array<string, string>
     */
    private function copyParams(string $locale): array
    {
        $endsAt = $this->subscription->effectivePeriodEndsAt();

        return [
            'plan' => $this->planName($locale),
            'current' => $this->planName($locale),
            'date' => $endsAt?->format('d.m.Y') ?: '-',
            'next' => trim((string) ($this->next?->plan?->name ?: $this->next?->plan?->code ?: '')),
            'end' => $this->next?->effectivePeriodEndsAt()?->format('d.m.Y') ?: '-',
        ];
    }

    private function resolvedLocale(): string
    {
        return $this->subscription->user?->preferredLocale() ?: app()->getLocale();
    }

    private function planName(string $locale): string
    {
        return trim((string) ($this->subscription->plan?->name ?: $this->subscription->plan?->code ?: __('billing.unknown_plan', [], $locale)));
    }
}

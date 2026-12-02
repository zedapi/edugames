<?php

namespace App\Enums;

/**
 * Which kind of e-mail a notification is, which decides both the consent rule
 * that gates it and the bulk headers the message carries.
 *
 * Gmail and Yahoo classify by content and headers; no header can pick a tab.
 * What the category does control is what the platform is allowed to send.
 */
enum EmailNotificationCategory: string
{
    /** Account, security and billing mail. Never broadcast, never opt-out. */
    case Transactional = 'transactional';

    /** Service and product announcements to existing account holders. Opt-out. */
    case Updates = 'updates';

    /** Marketing, offers and campaigns. Opt-out. */
    case Promotions = 'promotions';

    /** Community and social activity digests. Opt-out. */
    case Social = 'social';

    /**
     * An unreadable or absent category must never resolve to Transactional:
     * that would send bulk mail carrying no unsubscribe link or header.
     * Promotions is the narrowest bulk audience, so it is the safe landing.
     */
    public static function normalize(self|string|null $category): self
    {
        if ($category instanceof self) {
            return $category;
        }

        return match (strtolower(trim((string) $category))) {
            'transactional' => self::Transactional,
            'updates' => self::Updates,
            'social' => self::Social,
            default => self::Promotions,
        };
    }

    /**
     * Categories an admin may pick for a broadcast. Transactional is excluded:
     * it is reserved for mail the platform itself sends about one account.
     *
     * @return array<int, self>
     */
    public static function broadcastable(): array
    {
        return [self::Updates, self::Promotions, self::Social];
    }

    public static function isBroadcastable(string $category): bool
    {
        return in_array($category, array_map(
            static fn (self $case): string => $case->value,
            self::broadcastable(),
        ), true);
    }

    /** Transactional mail is not bulk and carries no unsubscribe machinery. */
    public function isBulk(): bool
    {
        return $this !== self::Transactional;
    }

    /**
     * The locale is explicit because the same category is named inside a mail
     * rendered for the recipient's language, not the sender's.
     */
    public function label(?string $locale = null): string
    {
        return __('notifications.email_categories.'.$this->value, [], $locale);
    }

    public function description(?string $locale = null): string
    {
        return __('notifications.email_categories.'.$this->value.'_help', [], $locale);
    }
}

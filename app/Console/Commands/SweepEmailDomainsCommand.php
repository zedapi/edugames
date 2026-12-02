<?php

namespace App\Console\Commands;

use App\Enums\EmailDomainStatus;
use App\Models\AuthVerificationCode;
use App\Models\EmailDomainVerdict;
use App\Models\User;
use App\Services\Mail\EmailDomainResolver;
use App\Support\PlaceholderEmail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SweepEmailDomainsCommand extends Command
{
    protected $signature = 'mail:sweep-email-domains {--seed : Look up every user domain that has no stored verdict yet} {--limit=500 : Maximum domains to look up in one run}';

    protected $description = 'Refresh stored e-mail domain verdicts: every dead domain, and the ok domains that were mailed recently.';

    public function handle(EmailDomainResolver $resolver): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $domains = $this->option('seed') ? $this->unseededDomains($limit) : $this->staleDomains($limit);
        $counts = ['ok' => 0, 'dead' => 0, 'unknown' => 0];

        foreach ($domains as $domain) {
            try {
                $status = $resolver->lookup($domain);
            } catch (Throwable $exception) {
                Log::warning('mail.domain_sweep_failed', ['domain' => $domain, 'error_type' => $exception::class]);

                continue;
            }

            EmailDomainVerdict::query()->firstOrCreate(['domain' => $domain])->recordLookup($status);
            $counts[$status->value]++;
        }

        $this->line(sprintf('checked %d domains: ok %d, dead %d, unknown %d', count($domains), $counts['ok'], $counts['dead'], $counts['unknown']));

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function unseededDomains(int $limit): array
    {
        $stored = EmailDomainVerdict::query()->pluck('domain')->all();

        return $this->userDomains()
            ->diff($stored)
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function staleDomains(int $limit): array
    {
        $deadBefore = now()->subHours(max(1, (int) config('edugames.mail.domain_recheck_dead_hours', 1)));
        $okBefore = now()->subDays(max(1, (int) config('edugames.mail.domain_recheck_ok_days', 1)));

        $dead = EmailDomainVerdict::query()
            ->where('verdict', EmailDomainStatus::Dead->value)
            ->where(fn ($query) => $query->whereNull('checked_at')->orWhere('checked_at', '<', $deadBefore))
            ->orderBy('domain')
            ->limit($limit)
            ->pluck('domain');

        $remaining = $limit - $dead->count();

        if ($remaining <= 0) {
            return $dead->values()->all();
        }

        $recent = $this->recentlyMailedDomains();

        $ok = EmailDomainVerdict::query()
            ->whereIn('verdict', [EmailDomainStatus::Ok->value, EmailDomainStatus::Unknown->value])
            ->whereIn('domain', $recent)
            ->where(fn ($query) => $query->whereNull('checked_at')->orWhere('checked_at', '<', $okBefore))
            ->orderBy('domain')
            ->limit($remaining)
            ->pluck('domain');

        return $dead->concat($ok)->unique()->values()->all();
    }

    /**
     * @return \Illuminate\Support\Collection<int, non-empty-string>
     */
    private function userDomains(): \Illuminate\Support\Collection
    {
        return User::query()
            ->whereNotNull('email')
            ->pluck('email')
            ->map(fn ($email): string => PlaceholderEmail::isUndeliverable((string) $email) ? '' : EmailDomainVerdict::domainOf((string) $email))
            ->filter(fn (string $domain): bool => $domain !== '')
            ->unique()
            ->values();
    }

    /**
     * @return list<string>
     */
    private function recentlyMailedDomains(): array
    {
        return AuthVerificationCode::query()
            ->where('created_at', '>=', now()->subDays(30))
            ->select(DB::raw('DISTINCT email'))
            ->pluck('email')
            ->map(fn ($email) => EmailDomainVerdict::domainOf((string) $email))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}

<?php

namespace App\Services\Materials;

use App\Exceptions\MaterialLimitException;
use App\Jobs\RunAiMaterialGeneration;
use App\Models\AiMaterialAttempt;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Admission to the queue: the daily bounds, the one-in-flight rule and the quota
 * reservation, serialised against the insert. The throttle middleware refuses on the
 * bucket alone, which the job writes; what it cannot see is accepted-but-unrun platform
 * depth, so the platform bound is re-derived here with the in-flight rows counted, under
 * one lock. The account bound carries no in-flight term: the one-in-flight rule above
 * already refused a second generation for the same teacher, so the term could only be 0.
 */
class AiGenerationAdmission
{
    private const LOCK_KEY = 'materials.ai.admission';

    public function __construct(
        private readonly AiGenerationMeter $meter,
        private readonly CrosswordUsageService $crosswordUsage,
        private readonly MaterialUsageService $materialUsage,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $context
     */
    public function admit(User $user, string $kind, string $locale, array $input, array $context): AiGenerationAdmissionResult
    {
        try {
            // block() returns true or throws; it never returns false. A store that is down
            // throws something else entirely, and that is still a 503, never a 500.
            $lock = Cache::lock(self::LOCK_KEY, AiGenerationConfig::admissionLockSeconds());
            $lock->block(AiGenerationConfig::admissionLockWaitSeconds());
        } catch (Throwable $exception) {
            Log::error('materials.ai.admission_unavailable', [
                'user_id' => $user->getKey(),
                'error' => $exception::class,
            ]);

            return AiGenerationAdmissionResult::refused(__('materials.errors.ai_dispatch_failed'), 503);
        }

        try {
            if ($this->meter->inFlightForUser((int) $user->getKey()) > 0) {
                return AiGenerationAdmissionResult::refused(__('materials.errors.ai_in_flight'), 429);
            }

            if ($this->meter->accountSpent($user->getKey()) >= AiGenerationMeter::accountLimit()) {
                return AiGenerationAdmissionResult::refused(__('materials.errors.daily_ai_limit_reached'), 429);
            }

            if ($this->meter->platformSpent() + $this->meter->inFlightForPlatform()
                >= AiGenerationMeter::platformLimit()) {
                if (Cache::add('materials.ai.platform_limit_logged', true, AiGenerationMeter::decaySeconds())) {
                    Log::warning('materials.ai.platform_limit_reached', ['limit' => AiGenerationMeter::platformLimit()]);
                }

                return AiGenerationAdmissionResult::refused(__('materials.errors.ai_not_configured'), 429);
            }

            try {
                $usage = match ($kind) {
                    AiMaterialAttempt::KIND_PRESENTATION => $this->materialUsage->consume($user, PresentationAllowance::FEATURE),
                    AiMaterialAttempt::KIND_TOPIC => $this->materialUsage->consume($user, 'topic'),
                    default => $this->crosswordUsage->consume($user),
                };
            } catch (MaterialLimitException $exception) {
                // The synchronous path rendered this as today's 422; nothing between the
                // reservation and the kernel renders it, so the refusal is returned here.
                return AiGenerationAdmissionResult::refused($exception->getMessage(), 422);
            }

            try {
                $attempt = AiMaterialAttempt::query()->create([
                    'public_id' => (string) Str::ulid(),
                    'user_id' => $user->getKey(),
                    'kind' => $kind,
                    'status' => AiMaterialAttempt::STATUS_QUEUED,
                    'in_flight_owner' => (string) $user->getKey(),
                    'locale' => $locale,
                ]);
            } catch (UniqueConstraintViolationException) {
                // The lock expired mid-section and another request claimed the slot; the
                // index refuses what the count would have refused.
                Log::warning('materials.ai.admission_slot_taken', [
                    'user_id' => $user->getKey(),
                    'kind' => $kind,
                ]);

                $this->withdrawReservation($user, $kind);

                return AiGenerationAdmissionResult::refused(__('materials.errors.ai_in_flight'), 429);
            } catch (Throwable $exception) {
                // The synchronous sibling rolls the reservation back on every throwable, so
                // no insert failure may leave the month consumed with no row behind it.
                Log::error('materials.ai.admission_insert_failed', [
                    'user_id' => $user->getKey(),
                    'kind' => $kind,
                    'error' => $exception::class,
                ]);

                $this->withdrawReservation($user, $kind);

                return AiGenerationAdmissionResult::refused(__('materials.errors.ai_dispatch_failed'), 503);
            }
        } finally {
            $lock->release();
        }

        try {
            RunAiMaterialGeneration::dispatch((int) $attempt->getKey(), $input, $context)->afterCommit();
        } catch (Throwable $exception) {
            $this->withdraw($user, $kind, $attempt, $exception);

            return AiGenerationAdmissionResult::refused(__('materials.errors.ai_dispatch_failed'), 503);
        }

        Log::info('materials.ai.attempt_queued', [
            'attempt_id' => $attempt->public_id,
            'user_id' => $user->getKey(),
            'kind' => $kind,
        ]);

        return AiGenerationAdmissionResult::accepted($attempt, $usage);
    }

    /**
     * A dispatch that never reached the queue leaves no row and no reservation behind,
     * so the teacher keeps the allowance the reservation spent — the monthly attempt, or
     * the single lifetime presentation on FREE.
     */
    private function withdrawReservation(User $user, string $kind): void
    {
        if ($kind === AiMaterialAttempt::KIND_PRESENTATION) {
            $this->materialUsage->rollback($user, PresentationAllowance::FEATURE);

            return;
        }

        if ($kind === AiMaterialAttempt::KIND_TOPIC) {
            $this->materialUsage->rollback($user, 'topic');

            return;
        }

        $this->crosswordUsage->rollback($user);
    }

    private function withdraw(User $user, string $kind, AiMaterialAttempt $attempt, Throwable $exception): void
    {
        Log::error('materials.ai.dispatch_failed', [
            'attempt_id' => $attempt->public_id,
            'user_id' => $user->getKey(),
            'error' => $exception::class,
        ]);

        $attempt->delete();
        $this->withdrawReservation($user, $kind);
    }
}

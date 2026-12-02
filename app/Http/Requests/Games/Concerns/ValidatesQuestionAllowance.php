<?php

namespace App\Http\Requests\Games\Concerns;

use App\Models\User;
use App\Services\Games\GameSetQuota;
use Closure;
use Illuminate\Validation\Validator;

trait ValidatesQuestionAllowance
{
    /**
     * Every creation surface caps one set at games.questions.free_max on the
     * free plan and at games.questions.paid_max on every other plan. The
     * surface is the game key, or GameSetQuota::SURFACE_ONLINE_QUIZ for a quiz
     * subject; $existingCount grandfathers a set that already exceeds the cap,
     * so its owner can trim it but never grow it, and is resolved lazily so a
     * within-cap payload never pays for the lookup.
     */
    protected function validateQuestionAllowance(Validator $validator, string $surface, int|Closure $existingCount = 0): void
    {
        $user = $this->user();
        $count = count((array) $this->input('questions', []));

        // Cheap checks first: only a payload above the lowest cap can fail here,
        // so the plan snapshot (a DB read) stays off the happy path.
        if (! $user instanceof User || $count <= min(
            (int) config('games.questions.free_max', 10),
            (int) config('games.questions.paid_max', 60),
        )) {
            return;
        }

        $max = app(GameSetQuota::class)->questionCeiling(
            $user,
            $surface,
            $existingCount instanceof Closure ? (int) $existingCount() : $existingCount,
        );

        if ($count <= $max) {
            return;
        }

        $validator->errors()->add('questions', __('games.errors.question_limit_reached', ['max' => $max]));
    }
}

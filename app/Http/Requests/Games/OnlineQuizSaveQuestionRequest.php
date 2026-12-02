<?php

namespace App\Http\Requests\Games;

use App\Http\Requests\Games\Concerns\ValidatesMediaIdentifiers;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameSetQuota;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class OnlineQuizSaveQuestionRequest extends FormRequest
{
    use ValidatesMediaIdentifiers;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'question_id' => ['nullable', 'integer', 'min:1'],
            ...$this->questionMediaRules(),
            'remove_image' => ['nullable', 'boolean'],
            'question_text' => ['required', 'string', 'max:1000'],
            'option_a' => ['required', 'string', 'max:255'],
            'option_b' => ['required', 'string', 'max:255'],
            'option_c' => ['nullable', 'string', 'max:255'],
            'option_d' => ['nullable', 'string', 'max:255'],
            'correct_option' => ['required', 'integer', 'between:0,3'],
            'time_limit_sec' => ['required', 'integer', 'min:5', 'max:120'],
            'points' => ['required', 'integer', 'min:100', 'max:5000'],
        ];
    }

    /**
     * Variants A and B are required (enforced by the rules above); C and D are optional.
     * Guard that the chosen correct answer points to a variant that actually has text.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $options = [
                trim((string) $this->input('option_a', '')),
                trim((string) $this->input('option_b', '')),
                trim((string) $this->input('option_c', '')),
                trim((string) $this->input('option_d', '')),
            ];

            $correctOption = $this->input('correct_option');
            $correctIndex = is_numeric($correctOption) ? (int) $correctOption : -1;

            if ($correctIndex >= 0 && $correctIndex <= 3 && $options[$correctIndex] === '') {
                $validator->errors()->add('correct_option', __('games.validation.correct_option'));
            }

            $this->validateQuestionAllowance($validator);
        });
    }

    /**
     * The per-set question ceiling reaches this path too: a quiz subject is one
     * of the game-set surfaces, and questions are added here one at a time. An
     * edit leaves the count where it is and is never refused; a subject already
     * over the cap keeps its questions but may not grow.
     */
    private function validateQuestionAllowance(Validator $validator): void
    {
        $user = $this->user();
        $subject = $this->route('subject');

        if (! $user instanceof User || ! $subject instanceof OnlineQuizSubject || (int) $this->input('question_id', 0) > 0) {
            return;
        }

        $count = (int) $subject->questions()->count();

        // Below the lowest cap no plan can refuse, so the snapshot stays off the
        // happy path of a subject that is nowhere near its ceiling.
        if ($count < min((int) config('games.questions.free_max', 10), (int) config('games.questions.paid_max', 60))) {
            return;
        }

        $max = app(GameSetQuota::class)->questionCeiling($user, GameSetQuota::SURFACE_ONLINE_QUIZ);

        if ($count < $max) {
            return;
        }

        $validator->errors()->add('questions', __('games.errors.question_limit_reached', ['max' => $max]));
    }

    public function attributes(): array
    {
        return [
            'question_text' => __('online-quiz.manage.question_text'),
            'option_a' => __('online-quiz.manage.option_a'),
            'option_b' => __('online-quiz.manage.option_b'),
            'option_c' => __('online-quiz.manage.option_c'),
            'option_d' => __('online-quiz.manage.option_d'),
            'correct_option' => __('online-quiz.manage.correct_option'),
            'time_limit_sec' => __('online-quiz.manage.time_limit'),
            'points' => __('online-quiz.manage.points'),
        ];
    }
}

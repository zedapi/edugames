<?php

namespace App\Http\Requests\Games\Concerns;

use App\Services\Games\GameContentService;

trait OrdersQuestionsByPosition
{
    protected function orderSharedBuilderQuestionsByPosition(): void
    {
        $dedicatedBuilders = [
            GameContentService::GAME_JEOPARDY,
            GameContentService::GAME_MATCH_PAIRS,
            GameContentService::GAME_GROUPING,
            GameContentService::GAME_TICKETS,
        ];

        if (in_array((string) $this->input('game_key'), $dedicatedBuilders, true)) {
            return;
        }

        $questions = $this->input('questions');

        if (! is_array($questions) || array_is_list($questions)) {
            return;
        }

        foreach (array_keys($questions) as $key) {
            if (! is_int($key)) {
                return;
            }
        }

        ksort($questions, SORT_NUMERIC);

        $this->merge(['questions' => $questions]);
    }
}

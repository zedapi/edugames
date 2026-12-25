<?php

namespace App\Services\Games;

use App\Models\OnlineQuizSubject;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OnlineQuizReportService
{
    /**
     * Upper bound on the number of past sessions a single report loads
     * (with their players, answers, and question stats) into memory. Realistic
     * hosts stay well under this; the cap only guards against a pathological
     * history and keeps the report to the most recent sessions.
     */
    private const MAX_REPORT_SESSIONS = 200;

    public function subjectReport(OnlineQuizSubject $subject, User $user, ?int $selectedRoomId = null): array
    {
        return $this->report($this->hostedRooms($user)->where('subject_id', $subject->getKey()), $selectedRoomId);
    }

    public function hostedReport(User $user): array
    {
        return $this->report($this->hostedRooms($user));
    }

    public function hostedSessionReport(User $user, int $roomId): array
    {
        return $this->report($this->hostedRooms($user)->where('id', $roomId), $roomId);
    }

    private function hostedRooms(User $user): Builder
    {
        return DB::table('online_quiz_rooms')->where('host_user_id', $user->getKey());
    }

    private function report(Builder $query, ?int $selectedRoomId = null): array
    {
        $rooms = $query
            ->orderByDesc('created_at')
            ->limit(self::MAX_REPORT_SESSIONS)
            ->get([
                'id',
                'room_pin',
                'subject_name',
                'host_name',
                'status',
                'total_questions',
                'settings_snapshot',
                'started_at',
                'ended_at',
                'created_at',
            ]);

        if ($rooms->isEmpty()) {
            return [
                'summary' => [
                    'sessions' => 0,
                    'participants' => 0,
                    'average_correct_rate' => 0,
                    'total_timeouts' => 0,
                    'total_answers' => 0,
                    'engagement_rate' => 0,
                ],
                'sessions' => [],
                'selected_session' => null,
                'overall_hard_questions' => [],
            ];
        }

        $roomIds = $rooms->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $selectedRoom = $selectedRoomId !== null
            ? $rooms->first(fn (object $room): bool => (int) $room->id === $selectedRoomId)
            : null;

        $sessionPlayers = DB::table('online_quiz_room_players')
            ->whereIn('room_id', $roomIds)
            ->where('is_host', false)
            ->orderBy('room_id')
            ->orderBy('rank_position')
            ->orderByDesc('score')
            ->get([
                'room_id',
                'participant_id',
                'nickname',
                'score',
                'rank_position',
            ]);

        $selectedPlayers = collect();

        if ($selectedRoom) {
            $selectedPlayers = DB::table('online_quiz_room_players')
                ->where('room_id', (int) $selectedRoom->id)
                ->where('is_host', false)
                ->orderBy('rank_position')
                ->orderByDesc('score')
                ->get([
                    'room_id',
                    'participant_id',
                    'nickname',
                    'avatar_code',
                    'score',
                    'correct_count',
                    'answer_count',
                    'avg_response_ms',
                    'rank_position',
                    'joined_at',
                    'left_at',
                ]);
        }

        $answers = collect();

        if ($selectedRoom) {
            $answers = DB::table('online_quiz_answers')
                ->where('room_id', (int) $selectedRoom->id)
                ->orderBy('question_index')
                ->orderBy('participant_id')
                ->get([
                    'room_id',
                    'participant_id',
                    'question_id',
                    'question_index',
                    'selected_option',
                    'is_correct',
                    'response_ms',
                    'score_awarded',
                    'answer_source',
                    'answered_at',
                ]);
        }

        $questionStats = DB::table('online_quiz_room_question_stats')
            ->whereIn('room_id', $roomIds)
            ->orderBy('room_id')
            ->orderBy('question_index')
            ->get([
                'room_id',
                'question_id',
                'question_index',
                'question_text_snapshot',
                'question_options_snapshot',
                'correct_option',
                'total_players',
                'answered_count',
                'correct_count',
                'incorrect_count',
                'timeout_count',
                'average_response_ms',
                'fastest_response_ms',
                'slowest_response_ms',
                'correct_rate',
                'media_used',
                'option_counts',
            ]);

        $playersByRoom = $sessionPlayers->groupBy('room_id');
        $statsByRoom = $questionStats->groupBy('room_id');

        $sessions = $rooms->map(function (object $room) use ($playersByRoom, $statsByRoom): array {
            $roomPlayers = $playersByRoom->get($room->id, collect());
            $roomStats = $statsByRoom->get($room->id, collect());
            $winner = $roomPlayers->first(fn (object $player): bool => (int) $player->rank_position === 1);
            $averageCorrectRate = round((float) $roomStats->avg('correct_rate'), 1);
            $totalTimeouts = (int) $roomStats->sum('timeout_count');

            return [
                'id' => (int) $room->id,
                'room_pin' => (string) $room->room_pin,
                'set_name' => (string) $room->subject_name,
                'status' => (string) $room->status,
                'status_label' => $this->statusLabel((string) $room->status),
                'total_questions' => (int) $room->total_questions,
                'participant_count' => $roomPlayers->count(),
                'average_correct_rate' => $averageCorrectRate,
                'total_timeouts' => $totalTimeouts,
                'winner_name' => $winner?->nickname ? (string) $winner->nickname : null,
                'winner_score' => $winner ? (int) $winner->score : 0,
                'started_at' => $room->started_at,
                'ended_at' => $room->ended_at,
                'created_at' => $room->created_at,
            ];
        })->values()->all();

        $overallHardQuestions = $this->buildOverallHardQuestions($questionStats);

        return [
            'summary' => [
                'sessions' => $rooms->count(),
                'participants' => $sessionPlayers->count(),
                'average_correct_rate' => round((float) $questionStats->avg('correct_rate'), 1),
                'total_timeouts' => (int) $questionStats->sum('timeout_count'),
                'total_answers' => (int) $questionStats->sum('answered_count'),
                'engagement_rate' => $this->overallEngagementRate($questionStats),
            ],
            'sessions' => $sessions,
            'selected_session' => $selectedRoom
                ? $this->buildSessionReport(
                    $selectedRoom,
                    $selectedPlayers,
                    $answers,
                    $statsByRoom->get($selectedRoom->id, collect()),
                )
                : null,
            'overall_hard_questions' => $overallHardQuestions,
        ];
    }

    private function buildSessionReport(object $room, Collection $players, Collection $answers, Collection $questionStats): array
    {
        $playerMap = $players->keyBy(fn (object $player): string => (string) $player->participant_id);
        $answersByQuestion = $answers->groupBy('question_index');
        $answersByPlayer = $answers->groupBy('participant_id');

        $questionRows = $questionStats->map(function (object $stat) use ($answersByQuestion, $playerMap): array {
            $questionAnswers = $answersByQuestion->get($stat->question_index, collect());
            $optionLabels = $this->decodeJsonArray($stat->question_options_snapshot);
            $optionCounts = $this->decodeJsonArray($stat->option_counts);
            $wrongPlayers = $questionAnswers
                ->filter(fn (object $answer): bool => ! (bool) $answer->is_correct && (int) $answer->selected_option >= 0 && (int) $answer->selected_option <= 3)
                ->map(function (object $answer) use ($playerMap): array {
                    $player = $playerMap->get((string) $answer->participant_id);

                    return [
                        'nickname' => (string) ($player->nickname ?? 'Player'),
                        'selected_option' => (int) $answer->selected_option,
                    ];
                })
                ->values()
                ->all();
            $timeoutPlayers = $questionAnswers
                ->filter(fn (object $answer): bool => (int) $answer->selected_option === 4 || (string) $answer->answer_source !== 'player')
                ->map(function (object $answer) use ($playerMap): string {
                    return (string) ($playerMap->get((string) $answer->participant_id)->nickname ?? 'Player');
                })
                ->values()
                ->all();

            return [
                'question_index' => (int) $stat->question_index,
                'question_text' => (string) $stat->question_text_snapshot,
                'options' => $optionLabels,
                'option_counts' => $optionCounts,
                'correct_option' => (int) $stat->correct_option,
                'answered_count' => (int) $stat->answered_count,
                'correct_count' => (int) $stat->correct_count,
                'incorrect_count' => (int) $stat->incorrect_count,
                'timeout_count' => (int) $stat->timeout_count,
                'total_players' => (int) $stat->total_players,
                'average_response_ms' => (int) $stat->average_response_ms,
                'average_response_seconds' => $this->secondsFromMs((int) $stat->average_response_ms),
                'fastest_response_ms' => (int) $stat->fastest_response_ms,
                'fastest_response_seconds' => $this->secondsFromMs((int) $stat->fastest_response_ms),
                'slowest_response_ms' => (int) $stat->slowest_response_ms,
                'slowest_response_seconds' => $this->secondsFromMs((int) $stat->slowest_response_ms),
                'correct_rate' => round((float) $stat->correct_rate, 1),
                'skip_rate' => (int) $stat->total_players > 0
                    ? round(((int) $stat->timeout_count / (int) $stat->total_players) * 100, 1)
                    : 0,
                'difficulty_score' => $this->questionDifficultyScore(
                    round((float) $stat->correct_rate, 1),
                    (int) $stat->timeout_count,
                    (int) $stat->total_players,
                ),
                'media_used' => (bool) $stat->media_used,
                'wrong_players' => $wrongPlayers,
                'timeout_players' => $timeoutPlayers,
            ];
        })->values();

        $questionCount = $questionRows->count();

        $playerReports = $players->map(function (object $player) use ($answersByPlayer, $questionRows, $questionCount): array {
            $playerAnswers = $answersByPlayer->get((string) $player->participant_id, collect())->keyBy('question_index');
            $answerCells = $questionRows->map(function (array $question) use ($playerAnswers): array {
                return $this->buildAnswerCell($playerAnswers->get($question['question_index']));
            })->all();

            $correctCount = 0;
            $wrongCount = 0;
            $timeoutCount = 0;
            $notSeenCount = 0;

            foreach ($answerCells as $cell) {
                if ($cell['state'] === 'correct') {
                    $correctCount++;
                } elseif ($cell['state'] === 'wrong') {
                    $wrongCount++;
                } elseif ($cell['state'] === 'timeout') {
                    $timeoutCount++;
                } else {
                    $notSeenCount++;
                }
            }

            $coveredQuestions = $correctCount + $wrongCount + $timeoutCount;
            $avgResponseMs = (int) $player->avg_response_ms;
            $accuracyRate = $coveredQuestions > 0
                ? round(($correctCount / $coveredQuestions) * 100, 1)
                : 0;
            $completionRate = $questionCount > 0
                ? round(($coveredQuestions / $questionCount) * 100, 1)
                : 0;
            $engagementScore = $questionCount > 0
                ? round($this->clamp((($coveredQuestions - ($timeoutCount * 0.4)) / $questionCount) * 100), 1)
                : 0;
            $riskScore = round($this->clamp(
                ((100 - $accuracyRate) * 0.55)
                + (($questionCount > 0 ? ($timeoutCount / $questionCount) * 100 : 0) * 0.25)
                + (min(100, max(0, ($avgResponseMs - 2500) / 40)) * 0.20)
            ), 1);

            return [
                'participant_id' => (string) $player->participant_id,
                'nickname' => (string) $player->nickname,
                'rank_position' => (int) $player->rank_position,
                'score' => (int) $player->score,
                'avatar_code' => (string) $player->avatar_code,
                'correct_count' => $correctCount,
                'answer_count' => $coveredQuestions,
                'wrong_count' => $wrongCount,
                'timeout_count' => $timeoutCount,
                'not_seen_count' => $notSeenCount,
                'avg_response_ms' => $avgResponseMs,
                'avg_response_seconds' => $this->secondsFromMs($avgResponseMs),
                'accuracy_rate' => $accuracyRate,
                'completion_rate' => $completionRate,
                'engagement_score' => $engagementScore,
                'risk_score' => $riskScore,
                'longest_streak' => $this->longestCorrectStreak($answerCells),
                'answers' => $answerCells,
            ];
        })->values();

        $leaderboard = $playerReports->map(fn (array $player): array => $this->playerReportRow($player))->values();
        $playerMatrix = $playerReports
            ->map(fn (array $player): array => [
                'participant_id' => $player['participant_id'],
                'nickname' => $player['nickname'],
                'rank_position' => $player['rank_position'],
                'score' => $player['score'],
                'accuracy_rate' => $player['accuracy_rate'],
                'avg_response_seconds' => $player['avg_response_seconds'],
                'answers' => $player['answers'],
            ])
            ->values()
            ->all();
        $metrics = $this->buildSessionMetrics($questionRows, $playerReports);
        $winnerStory = $this->buildWinnerStory($playerReports);

        return [
            'id' => (int) $room->id,
            'room_pin' => (string) $room->room_pin,
            'set_name' => (string) $room->subject_name,
            'status' => (string) $room->status,
            'status_label' => $this->statusLabel((string) $room->status),
            'total_questions' => (int) $room->total_questions,
            'participant_count' => $players->count(),
            'created_at' => $room->created_at,
            'started_at' => $room->started_at,
            'ended_at' => $room->ended_at,
            'leaderboard' => $leaderboard->all(),
            'questions' => $questionRows->all(),
            'player_matrix' => $playerMatrix,
            'podium' => $leaderboard->take(3)->values()->all(),
            'metrics' => $metrics,
            'winner_story' => $winnerStory,
        ];
    }

    private function buildOverallHardQuestions(Collection $questionStats): array
    {
        return $questionStats
            ->groupBy('question_id')
            ->map(function (Collection $rows): array {
                $latest = $rows->sortByDesc('question_index')->first();
                $totalPlayers = (int) $rows->sum('total_players');
                $timeoutCount = (int) $rows->sum('timeout_count');

                return [
                    'question_id' => (int) ($latest->question_id ?? 0),
                    'question_text' => (string) ($latest->question_text_snapshot ?? ''),
                    'appearances' => $rows->count(),
                    'average_correct_rate' => round((float) $rows->avg('correct_rate'), 1),
                    'average_response_ms' => (int) round((float) $rows->avg('average_response_ms')),
                    'timeout_rate' => $totalPlayers > 0
                        ? round(($timeoutCount / $totalPlayers) * 100, 1)
                        : 0,
                    'total_timeouts' => $timeoutCount,
                ];
            })
            ->sortBy([
                ['average_correct_rate', 'asc'],
                ['timeout_rate', 'desc'],
                ['appearances', 'desc'],
            ])
            ->take(8)
            ->values()
            ->all();
    }

    private function decodeJsonArray(mixed $value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }

        if (! is_string($value) || trim($value) === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    private function statusLabel(string $status): string
    {
        $key = match ($status) {
            'host_end', 'host_left', 'host_disconnect_timeout', 'host_switched_room',
            'all_players_left', 'room_ttl', 'forced_finish',
            'lobby_ttl', 'idle_timeout', 'hard_cap' => $status,
            'superseded' => 'host_switched_room',
            default => 'completed',
        };

        return __("online-quiz.manage.reports_status_{$key}");
    }

    private function buildAnswerCell(?object $answer): array
    {
        if (! $answer) {
            return [
                'state' => 'na',
                'label' => 'NA',
                'selected_option' => null,
                'response_ms' => null,
                'response_seconds' => null,
                'is_answered' => false,
            ];
        }

        $responseMs = isset($answer->response_ms) ? (int) $answer->response_ms : null;
        $selectedOption = (int) $answer->selected_option;

        if ($selectedOption === 4 || (string) $answer->answer_source !== 'player') {
            return [
                'state' => 'timeout',
                'label' => 'T',
                'selected_option' => null,
                'response_ms' => $responseMs,
                'response_seconds' => $this->secondsFromMs($responseMs),
                'is_answered' => true,
            ];
        }

        $isCorrect = (bool) $answer->is_correct;

        return [
            'state' => $isCorrect ? 'correct' : 'wrong',
            'label' => $isCorrect ? 'C' : 'W',
            'selected_option' => $selectedOption,
            'response_ms' => $responseMs,
            'response_seconds' => $this->secondsFromMs($responseMs),
            'is_answered' => true,
        ];
    }

    private function playerReportRow(array $player): array
    {
        return [
            'participant_id' => $player['participant_id'],
            'nickname' => $player['nickname'],
            'avatar_code' => $player['avatar_code'],
            'score' => $player['score'],
            'correct_count' => $player['correct_count'],
            'answer_count' => $player['answer_count'],
            'wrong_count' => $player['wrong_count'],
            'timeout_count' => $player['timeout_count'],
            'not_seen_count' => $player['not_seen_count'],
            'avg_response_ms' => $player['avg_response_ms'],
            'avg_response_seconds' => $player['avg_response_seconds'],
            'accuracy_rate' => $player['accuracy_rate'],
            'completion_rate' => $player['completion_rate'],
            'engagement_score' => $player['engagement_score'],
            'risk_score' => $player['risk_score'],
            'longest_streak' => $player['longest_streak'],
            'rank_position' => $player['rank_position'],
        ];
    }

    private function buildSessionMetrics(Collection $questionRows, Collection $playerReports): array
    {
        $participantCount = $playerReports->count();
        $questionCount = $questionRows->count();
        $totalPossibleAnswers = $participantCount * $questionCount;
        $totalAnswers = (int) $questionRows->sum('answered_count');
        $skippedAnswers = (int) $questionRows->sum('timeout_count');
        $coveredQuestions = (int) $playerReports->sum(function (array $player) use ($questionCount): int {
            return max(0, $questionCount - (int) $player['not_seen_count']);
        });
        $completedParticipants = $playerReports
            ->filter(fn (array $player): bool => (int) $player['not_seen_count'] === 0)
            ->count();
        $completionRate = $participantCount > 0
            ? round(($completedParticipants / $participantCount) * 100, 1)
            : 0;
        $engagementRate = $totalPossibleAnswers > 0
            ? round(($coveredQuestions / $totalPossibleAnswers) * 100, 1)
            : 0;
        $skipRate = $totalPossibleAnswers > 0
            ? round(($skippedAnswers / $totalPossibleAnswers) * 100, 1)
            : 0;
        $averageAccuracy = round((float) $questionRows->avg('correct_rate'), 1);
        $averageResponseMs = (int) round((float) $questionRows->avg('average_response_ms'));
        $sessionQualityScore = round(
            ($averageAccuracy * 0.50)
            + ($completionRate * 0.20)
            + ($engagementRate * 0.15)
            + ((100 - $skipRate) * 0.15),
            1,
        );

        $hardestQuestion = $questionRows
            ->sortBy([
                ['correct_rate', 'asc'],
                ['timeout_count', 'desc'],
                ['average_response_ms', 'desc'],
            ])
            ->first();
        $bestQuestion = $questionRows
            ->sortBy([
                ['correct_rate', 'desc'],
                ['timeout_count', 'asc'],
                ['average_response_ms', 'asc'],
            ])
            ->first();
        $fastestPlayer = $playerReports
            ->filter(fn (array $player): bool => (int) $player['answer_count'] > 0)
            ->sortBy([
                ['avg_response_ms', 'asc'],
                ['accuracy_rate', 'desc'],
            ])
            ->first();
        $needsSupportPlayer = $playerReports
            ->sortByDesc('risk_score')
            ->first();
        $mostAccuratePlayer = $playerReports
            ->sortBy([
                ['accuracy_rate', 'desc'],
                ['score', 'desc'],
            ])
            ->first();

        return [
            'completed_participants' => $completedParticipants,
            'completion_rate' => $completionRate,
            'average_accuracy' => $averageAccuracy,
            'average_response_ms' => $averageResponseMs,
            'average_response_seconds' => $this->secondsFromMs($averageResponseMs),
            'total_answers' => $totalAnswers,
            'skipped_answers' => $skippedAnswers,
            'engagement_rate' => $engagementRate,
            'skip_rate' => $skipRate,
            'session_quality_score' => $sessionQualityScore,
            'hardest_question' => $this->questionSummary($hardestQuestion),
            'best_question' => $this->questionSummary($bestQuestion),
            'fastest_player' => $this->playerSummary($fastestPlayer),
            'needs_support_player' => $this->playerSummary($needsSupportPlayer),
            'most_accurate_player' => $this->playerSummary($mostAccuratePlayer),
        ];
    }

    private function buildWinnerStory(Collection $playerReports): array
    {
        $winner = $playerReports->firstWhere('rank_position', 1);
        $runnerUp = $playerReports->firstWhere('rank_position', 2);

        if (! is_array($winner)) {
            return [];
        }

        return [
            'winner_id' => $winner['participant_id'],
            'score_gap' => max(0, (int) $winner['score'] - (int) ($runnerUp['score'] ?? 0)),
            'accuracy_rate' => (float) $winner['accuracy_rate'],
            'avg_response_seconds' => (float) $winner['avg_response_seconds'],
            'longest_streak' => (int) $winner['longest_streak'],
            'timeout_count' => (int) $winner['timeout_count'],
            'completion_rate' => (float) $winner['completion_rate'],
            'runner_up_name' => is_array($runnerUp) ? (string) $runnerUp['nickname'] : null,
            'accuracy_delta' => is_array($runnerUp)
                ? round((float) $winner['accuracy_rate'] - (float) $runnerUp['accuracy_rate'], 1)
                : null,
            'speed_delta' => is_array($runnerUp)
                ? round((float) $runnerUp['avg_response_seconds'] - (float) $winner['avg_response_seconds'], 1)
                : null,
        ];
    }

    private function questionSummary(?array $question): ?array
    {
        if (! is_array($question)) {
            return null;
        }

        return [
            'question_index' => (int) $question['question_index'],
            'question_text' => (string) $question['question_text'],
            'correct_rate' => (float) $question['correct_rate'],
            'timeout_count' => (int) $question['timeout_count'],
            'average_response_seconds' => (float) $question['average_response_seconds'],
            'difficulty_score' => (float) $question['difficulty_score'],
        ];
    }

    private function playerSummary(array|bool|null $player): ?array
    {
        if (! is_array($player)) {
            return null;
        }

        return [
            'participant_id' => (string) $player['participant_id'],
            'nickname' => (string) $player['nickname'],
            'rank_position' => (int) $player['rank_position'],
            'score' => (int) $player['score'],
            'accuracy_rate' => (float) $player['accuracy_rate'],
            'avg_response_seconds' => (float) $player['avg_response_seconds'],
            'timeout_count' => (int) $player['timeout_count'],
            'longest_streak' => (int) $player['longest_streak'],
            'risk_score' => (float) $player['risk_score'],
        ];
    }

    private function overallEngagementRate(Collection $questionStats): float
    {
        $totalPlayers = (int) $questionStats->sum('total_players');
        $questionCount = $questionStats->count();
        $coveredQuestions = (int) $questionStats->sum(function (object $stat): int {
            return (int) $stat->answered_count + (int) $stat->timeout_count;
        });
        $totalPossibleAnswers = $totalPlayers;

        if ($questionCount === 0 || $totalPossibleAnswers === 0) {
            return 0;
        }

        return round(($coveredQuestions / $totalPossibleAnswers) * 100, 1);
    }

    private function questionDifficultyScore(float $correctRate, int $timeoutCount, int $totalPlayers): float
    {
        $skipRate = $totalPlayers > 0 ? ($timeoutCount / $totalPlayers) * 100 : 0;

        return round(((100 - $correctRate) * 0.70) + ($skipRate * 0.30), 1);
    }

    private function secondsFromMs(?int $milliseconds): float
    {
        return $milliseconds && $milliseconds > 0
            ? round($milliseconds / 1000, 1)
            : 0.0;
    }

    private function longestCorrectStreak(array $answers): int
    {
        $longest = 0;
        $current = 0;

        foreach ($answers as $answer) {
            if (($answer['state'] ?? '') === 'correct') {
                $current++;
                $longest = max($longest, $current);

                continue;
            }

            $current = 0;
        }

        return $longest;
    }

    private function clamp(float $value, float $min = 0, float $max = 100): float
    {
        return max($min, min($max, $value));
    }
}

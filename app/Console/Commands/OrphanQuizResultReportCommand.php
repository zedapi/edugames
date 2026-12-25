<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class OrphanQuizResultReportCommand extends Command
{
    protected $signature = 'games:report-orphan-quiz-results';

    protected $description = 'Count quiz session rows whose question set and host account no longer exist. Deletes nothing.';

    public function handle(): int
    {
        $rooms = fn (): Builder => DB::table('online_quiz_rooms')
            ->whereNotIn('subject_id', DB::table('online_quiz_subjects')->select('id'))
            ->whereNotExists(fn (Builder $hosts) => $hosts
                ->from('users')
                ->whereColumn('users.id', 'online_quiz_rooms.host_user_id')
                ->whereNull('users.deleted_at'));

        $rows = [['online_quiz_rooms', $rooms()->count()]];

        foreach (['online_quiz_room_players', 'online_quiz_answers', 'online_quiz_room_question_stats'] as $table) {
            $rows[] = [$table, DB::table($table)->whereIn('room_id', $rooms()->select('id'))->count()];
        }

        $this->table(['table', 'rows'], $rows);

        return self::SUCCESS;
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<string, array<string, array{0: string|array<int, string>, 1: bool}>>
     */
    private array $indexes = [
        'chess_arenas' => [
            'chess_arenas_public_id_unique' => ['public_id', true],
            'chess_arenas_starts_idx' => ['starts_at', false],
        ],
        'chess_games' => [
            'chess_games_public_id_unique' => ['public_id', true],
            'chess_games_white_ended_idx' => [['white_user_id', 'ended_at'], false],
            'chess_games_black_ended_idx' => [['black_user_id', 'ended_at'], false],
            'chess_games_arena_ended_idx' => [['chess_arena_id', 'ended_at'], false],
        ],
        'chess_ratings' => [
            'chess_ratings_user_class_unique' => [['user_id', 'rating_class'], true],
            'chess_ratings_class_rating_idx' => [['rating_class', 'rating'], false],
        ],
        'chess_arena_players' => [
            'chess_arena_players_arena_user_unique' => [['chess_arena_id', 'user_id'], true],
            'chess_arena_players_arena_points_idx' => [['chess_arena_id', 'points'], false],
        ],
        'chess_lesson_progress' => [
            'chess_lesson_progress_user_lesson_unique' => [['user_id', 'lesson'], true],
        ],
        'chess_blocks' => [
            'chess_blocks_pair_unique' => [['user_id', 'blocked_user_id'], true],
        ],
        'chess_reports' => [
            'chess_reports_game_reporter_unique' => [['chess_game_id', 'reporter_user_id'], true],
        ],
    ];

    /**
     * @var array<string, array<string, array{0: string, 1: string, 2: string}>>
     */
    private array $foreignKeys = [
        'chess_arenas' => [
            'chess_arenas_created_by_fk' => ['created_by', 'users', 'null'],
        ],
        'chess_games' => [
            'chess_games_white_fk' => ['white_user_id', 'users', 'null'],
            'chess_games_black_fk' => ['black_user_id', 'users', 'null'],
            'chess_games_arena_fk' => ['chess_arena_id', 'chess_arenas', 'null'],
        ],
        'chess_ratings' => [
            'chess_ratings_user_fk' => ['user_id', 'users', 'cascade'],
        ],
        'chess_arena_players' => [
            'chess_arena_players_arena_fk' => ['chess_arena_id', 'chess_arenas', 'cascade'],
            'chess_arena_players_user_fk' => ['user_id', 'users', 'cascade'],
        ],
        'chess_lesson_progress' => [
            'chess_lesson_progress_user_fk' => ['user_id', 'users', 'cascade'],
        ],
        'chess_blocks' => [
            'chess_blocks_user_fk' => ['user_id', 'users', 'cascade'],
            'chess_blocks_blocked_fk' => ['blocked_user_id', 'users', 'cascade'],
        ],
        'chess_reports' => [
            'chess_reports_game_fk' => ['chess_game_id', 'chess_games', 'cascade'],
            'chess_reports_reporter_fk' => ['reporter_user_id', 'users', 'cascade'],
            'chess_reports_reported_fk' => ['reported_user_id', 'users', 'cascade'],
        ],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('chess_arenas')) {
            Schema::create('chess_arenas', function (Blueprint $table): void {
                $table->id();
                $table->char('public_id', 36);
                $table->string('title', 120);
                $table->string('time_control', 8);
                $table->timestamp('starts_at');
                $table->timestamp('ends_at');
                $table->timestamp('cancelled_at')->nullable();
                $table->timestamp('finalized_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $this->addForeignKeys($table, 'chess_arenas');
            });
        }

        if (! Schema::hasTable('chess_games')) {
            Schema::create('chess_games', function (Blueprint $table): void {
                $table->id();
                $table->char('public_id', 36);
                $table->string('mode', 16);
                $table->boolean('rated')->default(false);
                $table->string('rating_class', 8)->nullable();
                $table->unsignedInteger('time_initial')->nullable();
                $table->unsignedInteger('time_increment')->nullable();
                $table->unsignedBigInteger('white_user_id')->nullable();
                $table->unsignedBigInteger('black_user_id')->nullable();
                $table->string('result', 8);
                $table->string('reason', 32);
                $table->text('moves');
                $table->unsignedSmallInteger('ply_count')->default(0);
                $table->smallInteger('white_rating_before')->nullable();
                $table->smallInteger('white_rating_after')->nullable();
                $table->smallInteger('black_rating_before')->nullable();
                $table->smallInteger('black_rating_after')->nullable();
                $table->string('rating_note', 32)->nullable();
                $table->unsignedBigInteger('chess_arena_id')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('ended_at')->nullable();
                $table->timestamps();

                $this->addForeignKeys($table, 'chess_games');
            });
        }

        if (! Schema::hasTable('chess_ratings')) {
            Schema::create('chess_ratings', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('rating_class', 8);
                $table->double('rating');
                $table->double('deviation');
                $table->double('volatility');
                $table->unsignedInteger('games')->default(0);
                $table->unsignedInteger('wins')->default(0);
                $table->unsignedInteger('draws')->default(0);
                $table->unsignedInteger('losses')->default(0);
                $table->smallInteger('peak')->nullable();
                $table->timestamp('last_played_at')->nullable();

                $this->addForeignKeys($table, 'chess_ratings');
            });
        }

        if (! Schema::hasTable('chess_arena_players')) {
            Schema::create('chess_arena_players', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('chess_arena_id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedInteger('points')->default(0);
                $table->unsignedInteger('games')->default(0);
                $table->unsignedInteger('wins')->default(0);
                $table->unsignedInteger('draws')->default(0);
                $table->unsignedInteger('losses')->default(0);
                $table->unsignedInteger('streak')->default(0);
                $table->smallInteger('performance')->nullable();
                $table->unsignedInteger('final_rank')->nullable();

                $this->addForeignKeys($table, 'chess_arena_players');
            });
        }

        if (! Schema::hasTable('chess_lesson_progress')) {
            Schema::create('chess_lesson_progress', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('lesson', 48);
                $table->timestamp('completed_at');

                $this->addForeignKeys($table, 'chess_lesson_progress');
            });
        }

        if (! Schema::hasTable('chess_blocks')) {
            Schema::create('chess_blocks', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('blocked_user_id');
                $table->timestamp('created_at')->useCurrent();

                $this->addForeignKeys($table, 'chess_blocks');
            });
        }

        if (! Schema::hasTable('chess_reports')) {
            Schema::create('chess_reports', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('chess_game_id');
                $table->unsignedBigInteger('reporter_user_id');
                $table->unsignedBigInteger('reported_user_id');
                $table->string('reason', 32);
                $table->timestamp('created_at')->useCurrent();

                $this->addForeignKeys($table, 'chess_reports');
            });
        }

        $this->ensureForeignKeys();

        foreach ($this->indexes as $tableName => $indexes) {
            foreach ($indexes as $name => [$columns, $unique]) {
                Schema::whenTableDoesntHaveIndex(
                    $tableName,
                    $name,
                    function (Blueprint $table) use ($name, $columns, $unique): void {
                        $unique ? $table->unique($columns, $name) : $table->index($columns, $name);
                    },
                );
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException(
            'The chess tables migration is forward-only and cannot be rolled back.'
        );
    }

    /**
     * @param  array<int, array<int, string>>  $present
     */
    private function addForeignKeys(Blueprint $table, string $tableName, array $present = []): void
    {
        foreach ($this->foreignKeys[$tableName] as $name => [$column, $references, $onDelete]) {
            if (in_array([$column], $present, true)) {
                continue;
            }

            $foreign = $table->foreign($column, $name)->references('id')->on($references);
            $onDelete === 'cascade' ? $foreign->cascadeOnDelete() : $foreign->nullOnDelete();
        }
    }

    private function ensureForeignKeys(): void
    {
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            return;
        }

        foreach (array_keys($this->foreignKeys) as $tableName) {
            $present = array_map(
                static fn (array $key): array => (array) ($key['columns'] ?? []),
                Schema::getForeignKeys($tableName),
            );

            Schema::table($tableName, function (Blueprint $table) use ($tableName, $present): void {
                $this->addForeignKeys($table, $tableName, $present);
            });
        }
    }
};

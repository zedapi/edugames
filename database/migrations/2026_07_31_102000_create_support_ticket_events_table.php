<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('support_ticket_events')) {
            Schema::create('support_ticket_events', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('ticket_id')->constrained('support_tickets')->cascadeOnDelete();
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('kind', 24);
                $table->string('from_status', 32)->nullable();
                $table->string('to_status', 32)->nullable();
                $table->foreignId('previous_admin_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('assigned_admin_id')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedBigInteger('source_id')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['ticket_id', 'created_at'], 'support_ticket_events_ticket_created_idx');
                $table->index(['ticket_id', 'kind', 'created_at'], 'support_ticket_events_ticket_kind_idx');
                $table->unique(['kind', 'source_id'], 'support_ticket_events_source_unique');
            });
        }

        if (! Schema::hasColumn('support_ticket_events', 'source_id')) {
            Schema::table('support_ticket_events', function (Blueprint $table): void {
                $table->unsignedBigInteger('source_id')->nullable()->after('assigned_admin_id');
                $table->unique(['kind', 'source_id'], 'support_ticket_events_source_unique');
            });
        }

        $this->backfill('support_status_events', 'status', [
            'from_status' => 'from_status',
            'to_status' => 'to_status',
        ]);

        $this->backfill('support_assignments', 'assignment', [
            'previous_admin_id' => 'previous_admin_id',
            'assigned_admin_id' => 'assigned_admin_id',
        ]);
    }

    public function down(): void
    {
        throw new RuntimeException('The support ticket event merge is forward-only; rolling back would lose events recorded after the backfill.');
    }

    /**
     * @param  array<string, string>  $extraColumns
     */
    private function backfill(string $source, string $kind, array $extraColumns): void
    {
        if (! Schema::hasTable($source)) {
            return;
        }

        DB::table($source)
            ->select(array_merge(['id', 'ticket_id', 'actor_id', 'created_at'], array_values($extraColumns)))
            ->chunkById(500, function ($rows) use ($kind, $extraColumns): void {
                $payload = $rows
                    ->map(function ($row) use ($kind, $extraColumns): array {
                        $event = [
                            'ticket_id' => $row->ticket_id,
                            'actor_id' => $row->actor_id,
                            'kind' => $kind,
                            'source_id' => $row->id,
                            'created_at' => $row->created_at,
                        ];

                        foreach ($extraColumns as $target => $sourceColumn) {
                            $event[$target] = $row->{$sourceColumn};
                        }

                        return $event;
                    })
                    ->all();

                if ($payload !== []) {
                    DB::table('support_ticket_events')->insertOrIgnore($payload);
                }
            });

        $expected = DB::table($source)->count();
        $migrated = DB::table('support_ticket_events')
            ->where('kind', $kind)
            ->whereNotNull('source_id')
            ->count();

        if ($migrated !== $expected) {
            throw new RuntimeException(sprintf(
                'Support event backfill did not reach parity for %s: %d source rows, %d migrated rows.',
                $source,
                $expected,
                $migrated,
            ));
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<string, array{0: string|array<int, string>, 1: bool}>
     */
    private array $indexes = [
        'ai_material_attempts_public_id_unique' => ['public_id', true],
        'ai_material_attempts_in_flight_owner_unique' => ['in_flight_owner', true],
        'ai_material_attempts_user_status_created_idx' => [['user_id', 'status', 'created_at'], false],
        'ai_material_attempts_status_created_idx' => [['status', 'created_at'], false],
        'ai_material_attempts_created_idx' => ['created_at', false],
    ];

    public function up(): void
    {
        // One statement per index and key, so an interrupted deploy is repaired on re-entry.
        if (! Schema::hasTable('ai_material_attempts')) {
            Schema::create('ai_material_attempts', function (Blueprint $table): void {
                $table->id();
                $table->char('public_id', 26);
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('kind', 16);
                $table->string('status', 16)->default('queued');
                // Holds the owner while the attempt is in flight and NULL once it is terminal.
                // The unique index is what actually enforces one generation per teacher: a lock
                // with a TTL can expire mid-section, a unique index cannot.
                $table->string('in_flight_owner', 32)->nullable();
                $table->string('locale', 8);
                $table->foreignId('saved_item_id')->nullable()->constrained('saved_items')->nullOnDelete();
                $table->uuid('lease_token')->nullable();
                $table->timestamp('lease_expires_at')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamp('meter_spent_at')->nullable();
                $table->timestamp('quota_refunded_at')->nullable();
                $table->string('error_code', 48)->nullable();
                $table->string('error_message', 255)->nullable();
                $table->string('superseded_reason', 32)->nullable();
                $table->timestamps();
            });
        }

        $this->ensureForeignKeys();

        foreach ($this->indexes as $name => [$columns, $unique]) {
            Schema::whenTableDoesntHaveIndex(
                'ai_material_attempts',
                $name,
                function (Blueprint $table) use ($name, $columns, $unique): void {
                    $unique ? $table->unique($columns, $name) : $table->index($columns, $name);
                },
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_material_attempts');
    }

    private function ensureForeignKeys(): void
    {
        // SQLite cannot add a foreign key to an existing table; there the create is atomic.
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            return;
        }

        $columns = array_map(
            static fn (array $key): array => (array) ($key['columns'] ?? []),
            Schema::getForeignKeys('ai_material_attempts'),
        );

        Schema::table('ai_material_attempts', function (Blueprint $table) use ($columns): void {
            if (! in_array(['user_id'], $columns, true)) {
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            }

            if (! in_array(['saved_item_id'], $columns, true)) {
                $table->foreign('saved_item_id')->references('id')->on('saved_items')->nullOnDelete();
            }
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const INDEX = 'media_assets_uuid_unique';

    /**
     * Makes `media_assets.uuid` a safe public lookup key so the media API can stop
     * exposing the sequential primary key.
     *
     * Additive only: NULL uuids are filled, a row that already carries a uuid is
     * never rewritten, and no other column (including `updated_at`) is touched.
     * The unique index is already declared by the schema baseline, so on any database
     * built from it the index step is a no-op; it is kept for databases that predate
     * the baseline, and the backfill fixes the NULL rows the baseline cannot.
     */
    public function up(): void
    {
        if (! Schema::hasTable('media_assets') || ! Schema::hasColumn('media_assets', 'uuid')) {
            return;
        }

        $this->backfillMissingUuids();

        if (! Schema::hasIndex('media_assets', self::INDEX)) {
            Schema::table('media_assets', function (Blueprint $table): void {
                $table->unique('uuid', self::INDEX);
            });
        }
    }

    /**
     * Forward-only. The unique index is part of the schema baseline contract and is the
     * integrity control that lets `uuid` replace the sequential id in the media API, so
     * dropping it here would silently weaken a database that never needed this migration.
     * Backfilled uuids are never reverted either, as that would be data loss.
     */
    public function down(): void
    {
        throw new RuntimeException('The media_assets uuid uniqueness migration is forward-only and cannot be rolled back.');
    }

    private function backfillMissingUuids(): void
    {
        DB::table('media_assets')
            ->whereNull('uuid')
            ->select('id')
            ->chunkById(500, function (iterable $rows): void {
                foreach ($rows as $row) {
                    DB::table('media_assets')
                        ->where('id', $row->id)
                        ->whereNull('uuid')
                        ->update(['uuid' => (string) Str::uuid()]);
                }
            });
    }
};

<?php

use App\Models\ReadingPassage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $ownerId = (int) config('edugames.official_sets.owner_id');

        if ($ownerId <= 0 || ! DB::table('users')->where('id', $ownerId)->exists()) {
            echo 'reading_passages: the official account is absent, ownerless passages left as they are.'.PHP_EOL;

            return;
        }

        $assigned = DB::table('reading_passages')
            ->whereNull('user_id')
            ->update(['user_id' => $ownerId]);

        echo sprintf('reading_passages: %d ownerless passage(s) assigned to user %d.'.PHP_EOL, $assigned, $ownerId);
    }

    public function down(): void
    {
        $ownerId = (int) config('edugames.official_sets.owner_id');

        if ($ownerId <= 0) {
            return;
        }

        // Only the seeded rail is returned to no owner: a passage the account generated
        // for itself carries the attempt it came from, and a hand-written one is manual.
        DB::table('reading_passages')
            ->where('user_id', $ownerId)
            ->where('source', ReadingPassage::SOURCE_AI)
            ->whereNull('ai_material_attempt_id')
            ->update(['user_id' => null]);
    }
};

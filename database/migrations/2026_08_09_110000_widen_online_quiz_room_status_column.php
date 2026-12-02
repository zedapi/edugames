<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Only MySQL enforces the varchar length; SQLite stores an unbounded
        // `varchar`, and changing a column there rebuilds the whole table.
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        Schema::table('online_quiz_rooms', function (Blueprint $table): void {
            $table->string('status', 32)->default('waiting')->change();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Narrowing online_quiz_rooms.status would truncate stored session outcomes.');
    }
};

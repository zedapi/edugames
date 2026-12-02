<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('plan_seat_prices')) {
            return;
        }

        Schema::create('plan_seat_prices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->unsignedSmallInteger('min_seats');
            $table->unsignedSmallInteger('max_seats')->nullable();
            $table->unsignedBigInteger('unit_price_minor');
            $table->timestamps();

            $table->unique(['plan_id', 'min_seats'], 'plan_seat_prices_plan_min_unique');
            $table->foreign('plan_id', 'plan_seat_prices_plan_fk')
                ->references('id')->on('plans')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The seat price ladder migration is forward-only and cannot be rolled back.');
    }
};

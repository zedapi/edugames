<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_guest_experiment_stats', function (Blueprint $table): void {
            $table->id();
            $table->date('stat_date');
            $table->string('experiment', 64);
            $table->string('variant', 32);
            $table->unsignedBigInteger('guests_count')->default(0);
            $table->unsignedBigInteger('exposed_count')->default(0);
            $table->unsignedBigInteger('cumulative_guests_count')->default(0);
            $table->unsignedBigInteger('cumulative_exposed_count')->default(0);
            $table->unsignedBigInteger('play_page_views')->default(0);
            $table->unsignedBigInteger('round_starts')->default(0);
            $table->unsignedBigInteger('limit_reached')->default(0);
            $table->unsignedBigInteger('refusals')->default(0);
            $table->unsignedBigInteger('modal_marked')->default(0);
            $table->unsignedBigInteger('modal_delivered')->default(0);
            $table->unsignedBigInteger('gate_clicks_google')->default(0);
            $table->unsignedBigInteger('gate_clicks_register')->default(0);
            $table->unsignedBigInteger('gate_clicks_login')->default(0);
            $table->unsignedBigInteger('registrations')->default(0);
            $table->unsignedBigInteger('unbound_starts')->default(0);
            $table->unsignedBigInteger('exempt_starts')->default(0);
            $table->unsignedBigInteger('returned_next_day')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['stat_date', 'experiment', 'variant']);
            $table->index('stat_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_guest_experiment_stats');
    }
};

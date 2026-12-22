<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O-134: the one-time gift is given once per address, and erasure frees the address for
 * registration again. The row keeps a one-way fingerprint and nothing readable, so it can answer
 * "has this address already had its gift" and nothing else.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('gift_address_fingerprints')) {
            return;
        }

        Schema::create('gift_address_fingerprints', function (Blueprint $table): void {
            $table->id();
            $table->char('email_fingerprint', 64);
            $table->unsignedSmallInteger('key_version')->default(1);
            $table->boolean('gift_spent')->default(false);
            $table->timestamp('erased_at')->nullable();
            $table->timestamps();

            $table->unique(['email_fingerprint', 'key_version'], 'gift_fingerprint_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Forward-only: dropping the fingerprints hands every erased address a second gift.');
    }
};

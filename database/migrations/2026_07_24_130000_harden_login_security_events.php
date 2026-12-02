<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each column, index, and foreign key is guarded independently. MySQL
        // auto-commits DDL per statement, so a mid-block failure (lock timeout,
        // metadata lock) must not leave a later re-run skipping the index/FK
        // because the guard column already exists.

        Schema::table('user_devices', function (Blueprint $table): void {
            if (! Schema::hasColumn('user_devices', 'signed_in_at')) {
                $table->timestamp('signed_in_at')->nullable()->after('ip_hash');
            }
        });

        Schema::table('user_known_devices', function (Blueprint $table): void {
            if (! Schema::hasColumn('user_known_devices', 'recognition_hash')) {
                $table->string('recognition_hash', 64)->nullable()->after('fingerprint');
            }
            if (! Schema::hasColumn('user_known_devices', 'user_agent_hash')) {
                $table->string('user_agent_hash', 64)->nullable()->after('device_name');
            }
            if (! Schema::hasColumn('user_known_devices', 'last_user_device_id')) {
                $table->unsignedBigInteger('last_user_device_id')->nullable()->after('user_agent_hash');
            }
        });
        $this->ensureUnique('user_known_devices', ['user_id', 'recognition_hash'], 'user_known_devices_recognition_unique');
        $this->ensureForeignKey(
            'user_known_devices',
            'last_user_device_id',
            'user_known_devices_last_session_fk',
            nullOnDelete: true,
        );

        Schema::table('notification_recipients', function (Blueprint $table): void {
            if (! Schema::hasColumn('notification_recipients', 'origin_user_device_id')) {
                $table->unsignedBigInteger('origin_user_device_id')->nullable()->after('user_id');
            }
        });
        $this->ensureIndex(
            'notification_recipients',
            ['user_id', 'origin_user_device_id', 'is_delete'],
            'notification_recipients_audience_idx',
        );
        $this->ensureForeignKey(
            'notification_recipients',
            'origin_user_device_id',
            'notification_recipients_origin_session_fk',
            nullOnDelete: true,
        );

        Schema::table('browser_push_subscriptions', function (Blueprint $table): void {
            if (! Schema::hasColumn('browser_push_subscriptions', 'user_device_id')) {
                $table->unsignedBigInteger('user_device_id')->nullable()->after('user_id');
            }
        });
        $this->ensureIndex('browser_push_subscriptions', ['user_id', 'user_device_id'], 'browser_push_user_session_idx');
        $this->ensureForeignKey(
            'browser_push_subscriptions',
            'user_device_id',
            'browser_push_user_session_fk',
            nullOnDelete: true,
        );

        Schema::table('login_events', function (Blueprint $table): void {
            if (! Schema::hasColumn('login_events', 'login_identifier_hash')) {
                $table->string('login_identifier_hash', 64)->nullable()->after('email');
            }
            if (! Schema::hasColumn('login_events', 'auth_method')) {
                $table->string('auth_method', 32)->nullable()->after('successful');
            }
            if (! Schema::hasColumn('login_events', 'user_device_id')) {
                $table->unsignedBigInteger('user_device_id')->nullable()->after('auth_method');
            }
        });
        $this->ensureIndex('login_events', ['login_identifier_hash', 'created_at'], 'login_events_identifier_created_idx');
        $this->ensureIndex('login_events', ['user_id', 'auth_method', 'created_at'], 'login_events_user_method_created_idx');
        $this->ensureForeignKey('login_events', 'user_device_id', 'login_events_user_session_fk', nullOnDelete: true);
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function ensureIndex(string $table, array $columns, string $name): void
    {
        if (Schema::hasIndex($table, $name)) {
            return;
        }

        Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function ensureUnique(string $table, array $columns, string $name): void
    {
        if (Schema::hasIndex($table, $name)) {
            return;
        }

        Schema::table($table, fn (Blueprint $t) => $t->unique($columns, $name));
    }

    private function ensureForeignKey(string $table, string $column, string $name, bool $nullOnDelete = false): void
    {
        $exists = collect(Schema::getForeignKeys($table))
            ->contains(fn (array $foreignKey): bool => ($foreignKey['name'] ?? null) === $name);

        if ($exists) {
            return;
        }

        Schema::table($table, function (Blueprint $t) use ($column, $name, $nullOnDelete): void {
            $foreign = $t->foreign($column, $name)->references('id')->on('user_devices');

            if ($nullOnDelete) {
                $foreign->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The login security event migration is forward-only and cannot be rolled back.');
    }
};

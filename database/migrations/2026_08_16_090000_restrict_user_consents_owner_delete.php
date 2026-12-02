<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CONSTRAINT = 'user_consents_user_id_foreign';

    public function up(): void
    {
        if (! Schema::hasTable('user_consents') || DB::getDriverName() !== 'mysql') {
            return;
        }

        if ($this->deleteRule() !== 'CASCADE') {
            return;
        }

        DB::statement('ALTER TABLE `user_consents` DROP FOREIGN KEY `'.self::CONSTRAINT.'`');
        DB::statement(
            'ALTER TABLE `user_consents` ADD CONSTRAINT `'.self::CONSTRAINT.'` '
            .'FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT'
        );
    }

    public function down(): void
    {
        throw new RuntimeException('The consent migration is forward-only and cannot be rolled back.');
    }

    private function deleteRule(): string
    {
        $row = DB::selectOne(
            'SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS '
            .'WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
            ['user_consents', self::CONSTRAINT],
        );

        return strtoupper((string) ($row->DELETE_RULE ?? ''));
    }
};

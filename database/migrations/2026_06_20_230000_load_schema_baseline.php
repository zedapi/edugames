<?php

use Database\Seeders\AppSettingsSeeder;
use Database\Seeders\CountriesSeeder;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if ($this->hasNonMigrationTables()) {
            throw new RuntimeException('The schema baseline migration may only run on an empty database.');
        }

        $path = $this->schemaPath();

        if (! File::exists($path)) {
            throw new RuntimeException("Schema snapshot not found: {$path}");
        }

        $sql = trim($this->stripMigrationStatements(File::get($path)));

        if ($sql === '') {
            $this->seedReferenceData();

            return;
        }

        DB::unprepared($sql);
        $this->seedReferenceData();
    }

    public function down(): void
    {
        // Fail-closed in EVERY environment: rolling back the baseline would drop the
        // entire application schema. Recovery must be additive (restore into a new
        // schema) per the AGENTS.md database destruction prohibition.
        throw new RuntimeException('The schema baseline is forward-only and can never be rolled back.');
    }

    private function schemaPath(): string
    {
        return match (DB::getDriverName()) {
            'sqlite' => base_path('database/schema/baseline/sqlite.sql'),
            'mysql', 'mariadb' => base_path('database/schema/baseline/mysql.sql'),
            default => throw new RuntimeException('Unsupported database driver for schema baseline migration.'),
        };
    }

    private function hasNonMigrationTables(): bool
    {
        return $this->schemaTables() !== [];
    }

    /**
     * @return array<int, string>
     */
    private function schemaTables(): array
    {
        return match (DB::getDriverName()) {
            'sqlite' => collect(DB::select(
                "select name from sqlite_master where type = 'table' and name not in ('migrations', 'sqlite_sequence')"
            ))
                ->pluck('name')
                ->map(fn (mixed $name): string => (string) $name)
                ->values()
                ->all(),
            'mysql', 'mariadb' => DB::table('information_schema.tables')
                ->where('table_schema', DB::getDatabaseName())
                ->where('table_type', 'BASE TABLE')
                ->where('table_name', '!=', 'migrations')
                ->pluck('table_name')
                ->map(fn (mixed $name): string => (string) $name)
                ->values()
                ->all(),
            default => throw new RuntimeException('Unsupported database driver for schema baseline migration.'),
        };
    }

    private function stripMigrationStatements(string $sql): string
    {
        return match (DB::getDriverName()) {
            'sqlite' => $this->stripSqliteMigrationStatements($sql),
            'mysql', 'mariadb' => $this->stripMysqlMigrationStatements($sql),
            default => throw new RuntimeException('Unsupported database driver for schema baseline migration.'),
        };
    }

    private function stripSqliteMigrationStatements(string $sql): string
    {
        $sql = preg_replace('/^CREATE TABLE IF NOT EXISTS "migrations"\(.*?\);\s*/sm', '', $sql);
        $sql = preg_replace('/^INSERT INTO migrations VALUES\(.*?\);\s*/m', '', $sql);

        return (string) $sql;
    }

    private function stripMysqlMigrationStatements(string $sql): string
    {
        $sql = preg_replace(
            '/DROP TABLE IF EXISTS `migrations`;\s*\/\*!40101 SET @saved_cs_client\s+= @@character_set_client \*\/;\s*\/\*!50503 SET character_set_client = utf8mb4 \*\/;\s*CREATE TABLE `migrations` \(.*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\s*\/\*!40101 SET character_set_client = @saved_cs_client \*\/;\s*/sm',
            '',
            $sql,
        );
        $sql = preg_replace('/^INSERT INTO `migrations` .*?;\s*/m', '', $sql);

        return (string) $sql;
    }

    private function seedReferenceData(): void
    {
        $seeders = [
            CountriesSeeder::class,
            RolesAndPermissionsSeeder::class,
            PlansSeeder::class,
            EducationSeeder::class,
            AppSettingsSeeder::class,
        ];

        foreach ($seeders as $seederClass) {
            app($seederClass)->run();
        }
    }
};

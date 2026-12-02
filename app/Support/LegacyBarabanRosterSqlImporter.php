<?php

namespace App\Support;

use App\Models\BarabanRoster;
use App\Models\BarabanStudent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final class LegacyBarabanRosterSqlImporter
{
    private const COLUMNS = [
        'id',
        'user_id',
        'class_name',
        'students_json',
        'created_at',
        'updated_at',
    ];

    private const UUID_SEED = 'edugames-legacy-wheel-roster-';

    private const MAX_STUDENTS = 300;

    private const NAME_LIMIT = 120;

    private CarbonImmutable $capturedAt;

    private LegacySqlDumpReader $reader;

    public function __construct(
        private readonly string $sqlPath,
        ?CarbonImmutable $capturedAt = null,
    ) {
        $this->capturedAt = $capturedAt ?? CarbonImmutable::now((string) config('app.timezone'));
        $this->reader = new LegacySqlDumpReader($sqlPath);
    }

    public static function make(?string $sqlPath = null): self
    {
        return new self(LegacySqlDumpReader::resolvePath($sqlPath));
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(): array
    {
        return $this->stream(null);
    }

    /**
     * @return array<string, mixed>
     */
    public function apply(): array
    {
        $this->assertSchemaReady();

        return DB::transaction(fn (): array => $this->stream(
            fn (array $roster): BarabanRoster => $this->persist($roster),
        ), 1);
    }

    /**
     * @return array<string, mixed>
     */
    public function applyMissing(): array
    {
        $this->assertSchemaReady();
        $counts = ['existing' => 0, 'inserted' => 0];

        $before = BarabanRoster::query()->count();
        $report = DB::transaction(fn (): array => $this->stream(
            function (array $roster): BarabanRoster {
                $existing = BarabanRoster::query()
                    ->where('uuid', (string) $roster['uuid'])
                    ->orWhere(function ($query) use ($roster): void {
                        $query->where('user_id', (int) $roster['user_id'])
                            ->where('name', (string) $roster['name']);
                    })
                    ->first();

                if ($existing instanceof BarabanRoster) {
                    return $existing;
                }

                return $this->persist($roster);
            },
        ), 1);
        $counts['inserted'] = max(0, BarabanRoster::query()->count() - $before);
        $counts['existing'] = max(0, (int) ($report['rosters']['importable'] ?? 0) - $counts['inserted']);

        $report['rosters']['existing'] = $counts['existing'];
        $report['rosters']['inserted'] = $counts['inserted'];

        return $report;
    }

    /**
     * Single streaming pass. Rosters carry a small student list, so the memory
     * cost is low, but streaming keeps the persist path identical to preview.
     *
     * @param  callable(array<string, mixed>): BarabanRoster|null  $onRoster
     * @return array<string, mixed>
     */
    private function stream(?callable $onRoster): array
    {
        $this->reader->assertReadable('Legacy wheel roster SQL dump');

        $targetUsers = DB::table('users')
            ->pluck('id')
            ->mapWithKeys(fn (mixed $id): array => [(int) $id => true])
            ->all();

        $report = [
            'rosters' => [
                'total' => 0,
                'importable' => 0,
                'imported' => 0,
            ],
            'students' => [
                'total' => 0,
            ],
            'skipped' => [
                'missing_owner' => 0,
                'blank_name' => 0,
                'no_students' => 0,
                'duplicate_name' => 0,
            ],
        ];

        // Guards the UNIQUE (user_id, name) constraint. The collation is
        // case-insensitive, so the dedupe key lower-cases the name too.
        $seenNames = [];

        foreach ($this->reader->rows('wheel_rosters', self::COLUMNS) as $row) {
            $report['rosters']['total']++;

            $legacyId = $this->positiveInt($row['id'] ?? null, 'wheel roster ID');
            $userId = $this->positiveInt($row['user_id'] ?? null, 'wheel roster user ID');

            if (! isset($targetUsers[$userId])) {
                $report['skipped']['missing_owner']++;

                continue;
            }

            $name = $this->normalizeName((string) ($row['class_name'] ?? ''));

            if ($name === '') {
                $report['skipped']['blank_name']++;

                continue;
            }

            $dedupeKey = $userId.'|'.$this->lower($name);

            if (isset($seenNames[$dedupeKey])) {
                $report['skipped']['duplicate_name']++;

                continue;
            }

            $students = $this->normalizeStudents($this->decodeJson($row['students_json'] ?? null));

            if ($students === []) {
                $report['skipped']['no_students']++;

                continue;
            }

            $seenNames[$dedupeKey] = true;

            $report['rosters']['importable']++;
            $report['students']['total'] += count($students);

            if ($onRoster === null) {
                continue;
            }

            $onRoster([
                'uuid' => $this->deterministicUuid($legacyId),
                'user_id' => $userId,
                'name' => $name,
                'students' => $students,
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
            ]);

            $report['rosters']['imported']++;
        }

        if ($report['rosters']['total'] === 0) {
            throw new RuntimeException('Legacy SQL dump does not contain wheel_rosters data.');
        }

        return $report;
    }

    /**
     * @param  array<string, mixed>  $roster
     */
    private function persist(array $roster): BarabanRoster
    {
        $students = $roster['students'];

        $record = BarabanRoster::query()->firstOrNew([
            'uuid' => (string) $roster['uuid'],
        ]);

        $record->forceFill([
            'user_id' => (int) $roster['user_id'],
            'name' => (string) $roster['name'],
            'student_count' => count($students),
            'created_at' => $roster['created_at'],
            'updated_at' => $roster['updated_at'],
        ])->save();

        BarabanStudent::query()->where('roster_id', $record->getKey())->delete();

        $rows = [];

        foreach (array_values($students) as $index => $name) {
            $rows[] = [
                'roster_id' => $record->getKey(),
                'name' => $name,
                'sort_order' => $index,
                'created_at' => $roster['created_at'],
                'updated_at' => $roster['updated_at'],
            ];
        }

        BarabanStudent::query()->insert($rows);

        return $record;
    }

    private function assertSchemaReady(): void
    {
        $contracts = [
            'users' => ['id'],
            'baraban_rosters' => ['uuid', 'user_id', 'name', 'student_count', 'created_at', 'updated_at'],
            'baraban_students' => ['roster_id', 'name', 'sort_order', 'created_at', 'updated_at'],
        ];

        foreach ($contracts as $table => $columns) {
            if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns)) {
                throw new RuntimeException("Target table {$table} is missing its required import contract.");
            }
        }
    }

    /**
     * @return list<string>
     */
    private function normalizeStudents(mixed $value): array
    {
        $items = is_array($value) ? $value : [];
        $seen = [];
        $normalized = [];

        foreach ($items as $student) {
            $raw = is_array($student) ? ($student['name'] ?? '') : $student;
            $name = $this->normalizeName((string) $raw);

            if ($name === '') {
                continue;
            }

            $key = $this->lower($name);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $normalized[] = $name;

            if (count($normalized) >= self::MAX_STUDENTS) {
                break;
            }
        }

        return $normalized;
    }

    private function normalizeName(string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);

        if ($value === '') {
            return '';
        }

        return (string) mb_substr($value, 0, self::NAME_LIMIT, 'UTF-8');
    }

    private function lower(string $value): string
    {
        return (string) mb_strtolower($value, 'UTF-8');
    }

    private function deterministicUuid(int $legacyId): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, self::UUID_SEED.$legacyId)->toString();
    }

    private function decodeJson(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        try {
            return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }

    private function positiveInt(mixed $value, string $label): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);

        if ($integer === false || $integer < 1) {
            throw new RuntimeException("Legacy {$label} is invalid.");
        }

        return $integer;
    }

    private function nullableDateTime(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === ''
            ? null
            : CarbonImmutable::parse($text, (string) config('app.timezone'))->toDateTimeString();
    }

    private function dateTimeOrCaptured(mixed $value): string
    {
        return $this->nullableDateTime($value) ?? $this->capturedAt->toDateTimeString();
    }
}

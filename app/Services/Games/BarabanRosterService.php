<?php

namespace App\Services\Games;

use App\Models\BarabanRoster;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BarabanRosterService
{
    public function rostersForUser(User $user): Collection
    {
        return BarabanRoster::query()
            ->where('user_id', $user->getKey())
            ->with(['students' => fn ($query) => $query->orderBy('sort_order')->orderBy('id')])
            ->orderByDesc('updated_at')
            ->orderBy('name')
            ->get();
    }

    public function canManage(User $user, BarabanRoster $roster): bool
    {
        return (int) $roster->user_id === (int) $user->getKey();
    }

    public function save(User $user, array $data, ?BarabanRoster $roster = null): BarabanRoster
    {
        if ($roster && ! $this->canManage($user, $roster)) {
            abort(403);
        }

        $students = $this->normalizeStudents($data['students'] ?? []);

        return DB::transaction(function () use ($user, $data, $students, $roster): BarabanRoster {
            $roster ??= new BarabanRoster;

            $roster->forceFill([
                'uuid' => $roster->uuid ?: (string) Str::uuid(),
                'user_id' => $user->getKey(),
                'name' => $this->normalizeName((string) ($data['name'] ?? '')),
                'student_count' => count($students),
            ])->save();

            $roster->students()->delete();

            foreach ($students as $index => $studentName) {
                $roster->students()->create([
                    'name' => $studentName,
                    'sort_order' => $index,
                ]);
            }

            return $roster->fresh(['students' => fn ($query) => $query->orderBy('sort_order')->orderBy('id')]);
        });
    }

    public function delete(BarabanRoster $roster): void
    {
        $roster->delete();
    }

    public function divide(BarabanRoster $roster, int $groupsCount): array
    {
        $students = $roster->students()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('name')
            ->map(fn ($name): string => (string) $name)
            ->values()
            ->all();

        $students = $this->shuffle($students);
        $groups = [];
        $baseSize = intdiv(count($students), $groupsCount);
        $remainder = count($students) % $groupsCount;
        $cursor = 0;

        for ($index = 0; $index < $groupsCount; $index++) {
            $size = $baseSize + ($index < $remainder ? 1 : 0);
            $groups[] = [
                'index' => $index + 1,
                'students' => array_slice($students, $cursor, $size),
            ];
            $cursor += $size;
        }

        return $groups;
    }

    public function payload(BarabanRoster $roster): array
    {
        $roster->loadMissing(['students' => fn ($query) => $query->orderBy('sort_order')->orderBy('id')]);

        return [
            'uuid' => (string) $roster->uuid,
            'name' => (string) $roster->name,
            'student_count' => (int) $roster->student_count,
            'updated_at' => optional($roster->updated_at)?->toIso8601String(),
            'students' => $roster->students->map(fn ($student): array => [
                'id' => (int) $student->getKey(),
                'name' => (string) $student->name,
                'sort_order' => (int) $student->sort_order,
            ])->values()->all(),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function normalizeStudents(mixed $students): array
    {
        $items = is_array($students) ? $students : [];
        $seen = [];
        $normalized = [];

        foreach ($items as $student) {
            $name = $this->normalizeName((string) data_get($student, 'name', ''));

            if ($name === '') {
                continue;
            }

            $key = $this->mbLower($name);
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $normalized[] = $name;

            if (count($normalized) >= 300) {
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

        return $this->mbSubstr($value, 0, 120);
    }

    private function shuffle(array $items): array
    {
        $count = count($items);

        for ($index = $count - 1; $index > 0; $index--) {
            $swapIndex = random_int(0, $index);
            [$items[$index], $items[$swapIndex]] = [$items[$swapIndex], $items[$index]];
        }

        return $items;
    }

    private function mbLower(string $value): string
    {
        return function_exists('mb_strtolower')
            ? (string) mb_strtolower($value, 'UTF-8')
            : strtolower($value);
    }

    private function mbSubstr(string $value, int $start, int $length): string
    {
        if (function_exists('mb_substr')) {
            return (string) mb_substr($value, $start, $length, 'UTF-8');
        }

        return (string) substr($value, $start, $length);
    }
}

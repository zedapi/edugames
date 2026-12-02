<?php

namespace App\Services\Materials;

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\EducationTopic;
use App\Support\Localization;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EducationCatalogService
{
    private const CACHE_VERSION = 'v4';

    public function catalog(string $locale, ?Authenticatable $user = null): array
    {
        $catalog = Cache::remember("materials:education-catalog:{$locale}:".self::CACHE_VERSION, now()->addHours(6), function () use ($locale): array {
            $gradeLabel = $this->localizedColumnExpression('education_grades', 'name', $locale);
            $subjectLabel = $this->localizedColumnExpression('education_subjects', 'name', $locale);
            $topicLabel = $this->localizedColumnExpression('education_topics', 'name', $locale);

            $grades = DB::table('education_grades')
                ->select(['id', 'name', 'sort_order', DB::raw($gradeLabel.' as label')])
                ->when($this->hasColumn('education_grades', 'number'), fn ($query) => $query->addSelect('number'))
                ->when($this->hasColumn('education_grades', 'code'), fn ($query) => $query->addSelect('code'))
                ->when($this->hasColumn('education_grades', 'is_active'), fn ($query) => $query->where('is_active', true))
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get()
                ->map(fn ($row): array => [
                    'id' => (int) $row->id,
                    'label' => (string) ($row->label ?? $row->name ?? $row->number ?? $row->id),
                    'number' => isset($row->number) ? (int) $row->number : null,
                ])
                ->all();

            $subjectsQuery = EducationSubject::query();
            $subjectsQuery
                ->select(['education_subjects.id', 'education_subjects.grade_id', 'education_subjects.slug', 'education_subjects.sort_order'])
                ->selectRaw($subjectLabel.' as label');

            if ($this->hasColumn('education_subjects', 'is_active')) {
                $subjectsQuery->where('is_active', true);
            }

            $subjects = $subjectsQuery
                ->with('grades:id')
                ->get()
                ->sortBy(fn (EducationSubject $subject): array => [
                    (int) ($subject->sort_order ?? 0),
                    mb_strtolower((string) $subject->label),
                    (int) $subject->getKey(),
                ])
                ->values()
                ->map(fn (EducationSubject $subject): array => [
                    'id' => (int) $subject->getKey(),
                    'grade_id' => $subject->grade_id ? (int) $subject->grade_id : null,
                    'grade_ids' => $subject->grades
                        ->pluck('id')
                        ->map(fn ($id): int => (int) $id)
                        ->values()
                        ->all(),
                    'slug' => (string) $subject->slug,
                    'label' => (string) $subject->label,
                    'icon_key' => $this->subjectIconKey((string) $subject->slug, (string) $subject->label),
                ])
                ->all();

            $topics = DB::table('education_topics')
                ->select(['id', 'subject_id', 'slug', 'sort_order', DB::raw($topicLabel.' as label')])
                ->when($this->hasColumn('education_topics', 'user_id'), fn ($query) => $query->whereNull('user_id'))
                ->when($this->hasColumn('education_topics', 'grade_id'), fn ($query) => $query->addSelect('grade_id'))
                ->when($this->hasColumn('education_topics', 'grade_number'), fn ($query) => $query->addSelect('grade_number'))
                ->when($this->hasColumn('education_topics', 'quarter'), fn ($query) => $query->addSelect('quarter'))
                ->when($this->hasColumn('education_topics', 'week'), fn ($query) => $query->addSelect('week'))
                ->when($this->hasColumn('education_topics', 'is_active'), fn ($query) => $query->where('is_active', true))
                ->when($this->hasColumn('education_topics', 'quarter'), fn ($query) => $query->orderBy('quarter'))
                ->when($this->hasColumn('education_topics', 'week'), fn ($query) => $query->orderBy('week'))
                ->orderBy('sort_order')
                ->orderBy('label')
                ->get()
                ->map(fn ($row): array => [
                    'id' => (int) $row->id,
                    'subject_id' => (int) $row->subject_id,
                    'grade_id' => isset($row->grade_id) && $row->grade_id ? (int) $row->grade_id : null,
                    'grade_number' => isset($row->grade_number) ? (int) $row->grade_number : null,
                    'quarter' => isset($row->quarter) && $row->quarter ? (int) $row->quarter : null,
                    'week' => isset($row->week) && $row->week ? (int) $row->week : null,
                    'slug' => (string) $row->slug,
                    'label' => (string) $row->label,
                    'is_custom' => false,
                ])
                ->all();

            return compact('grades', 'subjects', 'topics');
        });

        if (! $user) {
            return $catalog;
        }

        $customTopics = EducationTopic::query()
            ->ownedBy($user->getAuthIdentifier())
            ->where('is_active', true)
            ->orderBy('quarter')
            ->orderBy('week')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (EducationTopic $topic): array => $this->mapUserTopic($topic, $locale))
            ->all();

        if ($customTopics === []) {
            return $catalog;
        }

        $catalog['topics'] = $this->mergeTopics($catalog['topics'], $customTopics);

        return $catalog;
    }

    public function createTopic(array $data, string $locale, Authenticatable $user): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        $gradeId = (int) ($data['grade_id'] ?? 0);
        $subjectId = (int) ($data['subject_id'] ?? 0);
        $quarter = isset($data['quarter']) ? (int) $data['quarter'] : null;
        $week = isset($data['week']) ? (int) $data['week'] : null;
        $normalizedLocale = Localization::normalize($locale) ?: app()->getLocale();
        $grade = EducationGrade::query()->findOrFail($gradeId);
        $baseSlug = Str::slug($name);
        $slugBase = $baseSlug !== '' ? $baseSlug : 'topic-'.Str::lower(Str::random(6));

        $existing = EducationTopic::query()
            ->ownedBy($user->getAuthIdentifier())
            ->where('subject_id', $subjectId)
            ->where('grade_id', $gradeId)
            ->where('slug', $slugBase)
            ->first();

        if ($existing) {
            $this->ensureCanonicalTopic(
                $subjectId,
                $gradeId,
                (int) ($grade->number ?? $grade->id),
                $quarter ?: null,
                $week ?: null,
                $name,
                $normalizedLocale,
                $existing->slug,
            );

            return $this->mapUserTopic($existing, $normalizedLocale);
        }

        $slug = $slugBase;
        $suffix = 2;
        while (EducationTopic::query()
            ->ownedBy($user->getAuthIdentifier())
            ->where('subject_id', $subjectId)
            ->where('grade_id', $gradeId)
            ->where('slug', $slug)
            ->exists()) {
            $slug = $slugBase.'-'.$suffix;
            $suffix++;
        }

        $sortOrder = (int) EducationTopic::query()
            ->ownedBy($user->getAuthIdentifier())
            ->where('subject_id', $subjectId)
            ->where('grade_id', $gradeId)
            ->max('sort_order');

        $topic = EducationTopic::query()->create([
            'user_id' => $user->getAuthIdentifier(),
            'subject_id' => $subjectId,
            'grade_id' => $gradeId,
            'grade_number' => (int) ($grade->number ?? $grade->id),
            'quarter' => $quarter ?: null,
            'week' => $week ?: null,
            'name' => $name,
            'name_ru' => $normalizedLocale === 'ru' ? $name : null,
            'slug' => $slug,
            'is_active' => true,
            'sort_order' => max(0, $sortOrder) + 1,
        ]);

        $this->ensureCanonicalTopic(
            $subjectId,
            $gradeId,
            (int) ($grade->number ?? $grade->id),
            $quarter ?: null,
            $week ?: null,
            $name,
            $normalizedLocale,
            $slug,
        );

        return $this->mapUserTopic($topic->refresh(), $normalizedLocale);
    }

    private function ensureCanonicalTopic(
        int $subjectId,
        int $gradeId,
        int $gradeNumber,
        ?int $quarter,
        ?int $week,
        string $name,
        string $locale,
        string $slug,
    ): void {
        $topic = EducationTopic::query()->firstOrNew([
            'user_id' => null,
            'subject_id' => $subjectId,
            'grade_id' => $gradeId,
            'slug' => $slug,
        ]);

        if ($topic->exists) {
            $dirty = false;

            if ($locale === 'ru' && ! $topic->name_ru) {
                $topic->name_ru = $name;
                $dirty = true;
            }

            if ($dirty) {
                $topic->save();
            }

            return;
        }

        $sortOrder = (int) EducationTopic::query()
            ->catalog()
            ->where('subject_id', $subjectId)
            ->where('grade_id', $gradeId)
            ->max('sort_order');

        $topic->forceFill([
            'source_uuid' => (string) Str::uuid(),
            'grade_number' => $gradeNumber,
            'quarter' => $quarter,
            'week' => $week,
            'name' => $name,
            'name_ru' => $locale === 'ru' ? $name : null,
            'is_active' => true,
            'sort_order' => max(0, $sortOrder) + 1,
        ])->save();
    }

    private function hasColumn(string $table, string $column): bool
    {
        return \Illuminate\Support\Facades\Schema::hasColumn($table, $column);
    }

    private function localizedColumnExpression(string $table, string $baseColumn, string $locale): string
    {
        $chain = match ($locale) {
            'ru' => ['_ru'],
            'en' => ['_en'],
            'de' => ['_de', '_en'],
            'es' => ['_es', '_en'],
            default => [],
        };

        $columns = collect($chain)
            ->map(fn (string $suffix): string => $baseColumn.$suffix)
            ->filter(fn (string $column): bool => $this->hasColumn($table, $column))
            ->map(fn (string $column): string => "NULLIF({$column}, '')")
            ->values()
            ->all();

        return $columns === [] ? $baseColumn : 'COALESCE('.implode(', ', [...$columns, $baseColumn]).')';
    }

    private function mapTopic(EducationTopic $topic, string $locale): array
    {
        $label = match ($locale) {
            'ru' => (string) ($topic->name_ru ?: $topic->name),
            default => (string) $topic->name,
        };

        return [
            'id' => (int) $topic->id,
            'subject_id' => (int) $topic->subject_id,
            'grade_id' => $topic->grade_id ? (int) $topic->grade_id : null,
            'grade_number' => $topic->grade_number ? (int) $topic->grade_number : null,
            'quarter' => $topic->quarter ? (int) $topic->quarter : null,
            'week' => $topic->week ? (int) $topic->week : null,
            'slug' => (string) $topic->slug,
            'label' => $label,
            'is_custom' => false,
        ];
    }

    private function mapUserTopic(EducationTopic $topic, string $locale): array
    {
        $label = match ($locale) {
            'ru' => (string) ($topic->name_ru ?: $topic->name),
            default => (string) $topic->name,
        };

        return [
            'id' => -1 * (int) $topic->id,
            'subject_id' => (int) $topic->subject_id,
            'grade_id' => (int) $topic->grade_id,
            'grade_number' => $topic->grade_number ? (int) $topic->grade_number : null,
            'quarter' => $topic->quarter ? (int) $topic->quarter : null,
            'week' => $topic->week ? (int) $topic->week : null,
            'slug' => (string) $topic->slug,
            'label' => $label,
            'is_custom' => true,
        ];
    }

    private function mergeTopics(array $baseTopics, array $customTopics): array
    {
        $indexed = [];

        foreach ($baseTopics as $topic) {
            $indexed[$this->topicKey($topic)] = $topic;
        }

        foreach ($customTopics as $topic) {
            $indexed[$this->topicKey($topic)] = $topic;
        }

        $merged = array_values($indexed);

        usort($merged, function (array $left, array $right): int {
            $quarterDiff = (int) ($left['quarter'] ?? 0) <=> (int) ($right['quarter'] ?? 0);
            if ($quarterDiff !== 0) {
                return $quarterDiff;
            }

            $weekDiff = (int) ($left['week'] ?? 0) <=> (int) ($right['week'] ?? 0);
            if ($weekDiff !== 0) {
                return $weekDiff;
            }

            $customDiff = (int) ($right['is_custom'] ?? false) <=> (int) ($left['is_custom'] ?? false);
            if ($customDiff !== 0) {
                return $customDiff;
            }

            $labelDiff = strcasecmp((string) ($left['label'] ?? ''), (string) ($right['label'] ?? ''));
            if ($labelDiff !== 0) {
                return $labelDiff;
            }

            return strcmp((string) ($left['slug'] ?? ''), (string) ($right['slug'] ?? ''));
        });

        return $merged;
    }

    private function topicKey(array $topic): string
    {
        return implode(':', [
            (string) ($topic['subject_id'] ?? ''),
            (string) ($topic['grade_id'] ?? ''),
            (string) ($topic['slug'] ?? ''),
        ]);
    }

    private function subjectIconKey(string $slug, string $label): string
    {
        $value = mb_strtolower(trim($slug.' '.$label));

        return match (true) {
            str_contains($value, 'matem') || str_contains($value, 'algebra') || str_contains($value, 'geometr') => 'math',
            str_contains($value, 'ona tili') || str_contains($value, 'o\'qish') || str_contains($value, 'adab') || str_contains($value, 'tili') || str_contains($value, 'savod') => 'language',
            str_contains($value, 'tarix') || str_contains($value, 'huquq') => 'history',
            str_contains($value, 'informat') || str_contains($value, 'texnolog') => 'technology',
            str_contains($value, 'fizika') || str_contains($value, 'kimyo') || str_contains($value, 'biolog') || str_contains($value, 'astronom') || str_contains($value, 'science') || str_contains($value, 'tabiiy') => 'science',
            str_contains($value, 'geograf') => 'geography',
            str_contains($value, 'iqtisod') || str_contains($value, 'tadbirkor') => 'economics',
            str_contains($value, 'musiqa') => 'music',
            str_contains($value, 'tasvir') || str_contains($value, 'chizmach') => 'art',
            str_contains($value, 'tarbiya') => 'education',
            default => 'subject',
        };
    }
}

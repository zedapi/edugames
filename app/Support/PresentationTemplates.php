<?php

namespace App\Support;

class PresentationTemplates
{
    public const AUTO = 'auto';

    public static function fallback(): string
    {
        return (string) config('presentation_templates.default', 'chalkboard');
    }

    /**
     * @return array<int, string>
     */
    public static function ids(): array
    {
        $ids = array_values(array_filter(
            (array) config('presentation_templates.ids', []),
            fn ($id): bool => is_string($id) && $id !== '',
        ));

        return $ids === [] ? [self::fallback()] : $ids;
    }

    public static function has(?string $id): bool
    {
        return is_string($id) && in_array($id, self::ids(), true);
    }

    public static function label(string $id): string
    {
        return (string) __('materials.presentation_templates.'.$id);
    }

    public static function preview(string $id): string
    {
        $path = trim((string) config('presentation_templates.preview_path', 'images/materials/presentation-templates'), '/');

        return asset($path.'/'.$id.'.svg');
    }

    /**
     * Gallery payload: the gallery renders its template count from this list, never
     * from typed copy.
     *
     * @return array<int, array{id: string, label: string, preview: string}>
     */
    public static function all(): array
    {
        return array_map(fn (string $id): array => [
            'id' => $id,
            'label' => self::label($id),
            'preview' => self::preview($id),
        ], self::ids());
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        $labels = [];

        foreach (self::ids() as $id) {
            $labels[$id] = self::label($id);
        }

        return $labels;
    }

    /**
     * Resolves what the teacher asked for into a concrete template id. `auto` is
     * answered from the grade and the subject so a stored deck never carries it.
     */
    public static function resolve(?string $requested, ?string $subjectSlug = null, ?int $gradeNumber = null): string
    {
        if (self::has($requested)) {
            return (string) $requested;
        }

        if ($requested !== self::AUTO) {
            return self::fallback();
        }

        $primaryMax = (int) config('presentation_templates.auto.primary_grade_max', 0);
        $primary = (string) config('presentation_templates.auto.primary', self::fallback());

        if ($gradeNumber !== null && $gradeNumber > 0 && $gradeNumber <= $primaryMax && self::has($primary)) {
            return $primary;
        }

        $slug = mb_strtolower(trim((string) $subjectSlug));

        if ($slug !== '') {
            foreach ((array) config('presentation_templates.auto.subjects', []) as $needle => $id) {
                if (is_string($needle) && $needle !== '' && str_contains($slug, $needle) && self::has((string) $id)) {
                    return (string) $id;
                }
            }
        }

        return self::fallback();
    }
}

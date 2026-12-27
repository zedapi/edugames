<?php

namespace App\Services\Maths;

use Illuminate\Container\Attributes\Scoped;

#[Scoped]
class MathsContent
{
    /** @var list<string>|null */
    private ?array $slugs = null;

    /** @var array<string, array<string, mixed>|null> */
    private array $read = [];

    /** @var array<string, array{url: string, width: int, height: int}>|null */
    private ?array $pictures = null;

    /**
     * @return array<string, mixed>|null
     */
    public function topic(string $slug): ?array
    {
        if (! in_array($slug, $this->slugs(), true)) {
            return null;
        }

        if (! array_key_exists($slug, $this->read)) {
            $this->read[$slug] = $this->json($this->path().'/topics/'.$slug.'.json');
        }

        return $this->read[$slug];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function topics(): array
    {
        return array_values(array_filter(array_map(fn (string $slug): ?array => $this->topic($slug), $this->slugs())));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function published(): array
    {
        return array_values(array_filter($this->topics(), fn (array $topic): bool => ($topic['published'] ?? false) === true));
    }

    /**
     * @param  array<string, mixed>  $topic
     * @return array{previous: array<string, mixed>|null, next: array<string, mixed>|null}
     */
    public function neighbours(array $topic, bool $drafts): array
    {
        $topics = $this->topics();
        $position = array_search($topic['slug'] ?? null, array_column($topics, 'slug'), true);

        if ($position === false) {
            return ['previous' => null, 'next' => null];
        }

        $shown = fn (array $candidate): bool => $drafts || ($candidate['published'] ?? false) === true;
        $before = array_values(array_filter(array_slice($topics, 0, (int) $position), $shown));
        $after = array_values(array_filter(array_slice($topics, (int) $position + 1), $shown));

        return [
            'previous' => $before === [] ? null : $before[count($before) - 1],
            'next' => $after[0] ?? null,
        ];
    }

    public function version(): string
    {
        $published = $this->published();

        if ($published === []) {
            return '';
        }

        $stamps = array_map(fn (array $topic): array => [$topic['slug'] ?? '', $topic['updated_at'] ?? ''], $published);

        return substr(hash('sha256', (string) json_encode($stamps)), 0, 12);
    }

    /**
     * @return array<string, array{url: string, width: int, height: int}>
     */
    public function pictures(): array
    {
        if ($this->pictures !== null) {
            return $this->pictures;
        }

        $this->pictures = [];

        foreach ($this->json(dirname($this->path()).'/pictures.json') ?? [] as $file => $picture) {
            if (! is_array($picture) || ! isset($picture['width'], $picture['height'])) {
                continue;
            }

            $this->pictures[(string) $file] = [
                'url' => asset('images/maths/'.$file),
                'width' => (int) $picture['width'],
                'height' => (int) $picture['height'],
            ];
        }

        return $this->pictures;
    }

    /**
     * @return list<string>
     */
    private function slugs(): array
    {
        return $this->slugs ??= array_values(array_filter(
            (array) ($this->json($this->path().'/index.json')['topics'] ?? []),
            'is_string',
        ));
    }

    private function path(): string
    {
        return rtrim((string) config('edugames.maths.content_path', resource_path('data/maths/uz')), '/');
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function json(string $file): ?array
    {
        if (! is_file($file)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($file), true);

        return is_array($decoded) ? $decoded : null;
    }
}

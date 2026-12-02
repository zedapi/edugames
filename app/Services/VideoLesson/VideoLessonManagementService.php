<?php

namespace App\Services\VideoLesson;

use App\Models\User;
use App\Models\VideoLesson;
use Illuminate\Support\Str;

class VideoLessonManagementService
{
    public function __construct(private readonly YouTubeOEmbedService $oembed) {}

    public function createLesson(User $creator, array $data): VideoLesson
    {
        $youtubeId = VideoLesson::extractYoutubeId($data['youtube_url'] ?? '') ?? '';

        return VideoLesson::create(array_merge([
            'public_id' => Str::ulid(),
            'translation_key' => $data['translation_key'] ?? (string) Str::ulid(),
            'creator_id' => $creator->getKey(),
            'locale' => $data['locale'],
            'title' => $data['title'],
            'slug' => $this->uniqueSlug($data['slug'], $data['locale']),
            'description' => $data['description'] ?? null,
            'youtube_url' => $data['youtube_url'],
            'youtube_id' => $youtubeId,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_published' => (bool) ($data['is_published'] ?? false),
            'published_at' => ($data['is_published'] ?? false) ? ($data['published_at'] ?? now()) : null,
        ], $this->oembed->fetch($youtubeId)));
    }

    public function updateLesson(VideoLesson $lesson, array $data): VideoLesson
    {
        $youtubeId = VideoLesson::extractYoutubeId($data['youtube_url'] ?? '') ?? $lesson->youtube_id;
        $metadata = $youtubeId !== $lesson->youtube_id
            ? $this->oembed->fetch($youtubeId)
            : [];

        $slug = $data['slug'] !== $lesson->slug
            ? $this->uniqueSlug($data['slug'], $data['locale'], $lesson->getKey())
            : $lesson->slug;

        $lesson->update(array_merge([
            'locale' => $data['locale'],
            'title' => $data['title'],
            'slug' => $slug,
            'description' => $data['description'] ?? null,
            'youtube_url' => $data['youtube_url'],
            'youtube_id' => $youtubeId,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_published' => (bool) ($data['is_published'] ?? false),
            'published_at' => ($data['is_published'] ?? false)
                ? ($data['published_at'] ?? $lesson->published_at ?? now())
                : null,
        ], $metadata));

        return $lesson->fresh();
    }

    public function deleteLesson(VideoLesson $lesson): void
    {
        $lesson->delete();
    }

    private function uniqueSlug(string $slug, string $locale, ?int $excludeId = null): string
    {
        $base = Str::slug($slug);
        $candidate = $base;
        $i = 2;

        while (
            VideoLesson::withTrashed()
                ->where('locale', $locale)
                ->where('slug', $candidate)
                ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
                ->exists()
        ) {
            $candidate = $base.'-'.$i++;
        }

        return $candidate;
    }
}

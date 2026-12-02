<?php

namespace App\Services\VideoLesson;

use App\Support\TextEncoding;
use Composer\CaBundle\CaBundle;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class YouTubeOEmbedService
{
    public function fetch(string $youtubeId): array
    {
        $youtubeId = trim($youtubeId);

        if ($youtubeId === '') {
            return $this->emptyMetadata();
        }

        try {
            $response = Http::acceptJson()
                ->withOptions($this->httpOptions())
                ->timeout(5)
                ->get('https://www.youtube.com/oembed', [
                    'url' => 'https://www.youtube.com/watch?v='.$youtubeId,
                    'format' => 'json',
                ]);
        } catch (Throwable) {
            return $this->emptyMetadata();
        }

        if (! $response->ok()) {
            return $this->emptyMetadata();
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            return $this->emptyMetadata();
        }

        return [
            'oembed_title' => $this->cleanText($payload['title'] ?? null, 255),
            'oembed_author_name' => $this->cleanText($payload['author_name'] ?? null, 255),
            'oembed_thumbnail_url' => $this->safeThumbnailUrl($payload['thumbnail_url'] ?? null),
            'oembed_fetched_at' => now(),
        ];
    }

    public function emptyMetadata(): array
    {
        return [
            'oembed_title' => null,
            'oembed_author_name' => null,
            'oembed_thumbnail_url' => null,
            'oembed_fetched_at' => null,
        ];
    }

    private function cleanText(mixed $value, int $limit): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = TextEncoding::normalize($value) ?? '';

        return $value === '' ? null : Str::limit($value, $limit, '');
    }

    private function safeThumbnailUrl(mixed $value): ?string
    {
        if (! is_string($value) || ! filter_var($value, FILTER_VALIDATE_URL)) {
            return null;
        }

        $parts = parse_url($value);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme !== 'https' || ! in_array($host, ['i.ytimg.com', 'img.youtube.com'], true)) {
            return null;
        }

        return Str::limit($value, 500, '');
    }

    private function httpOptions(): array
    {
        $caBundle = CaBundle::getSystemCaRootBundlePath();

        return is_string($caBundle) && $caBundle !== '' ? ['verify' => $caBundle] : [];
    }
}

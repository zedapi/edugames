<?php

namespace App\Services\Live;

use App\Models\ContentSet;
use App\Services\Games\GameContentService;

final class LiveMatch
{
    private const MARK = '/\A[0-9a-f]{32}\z/';

    /**
     * @param  array<string, mixed>  $data
     */
    private function __construct(private readonly array $data) {}

    public static function fromReply(mixed $data): ?self
    {
        if (! is_array($data) || ! self::isMark($data['room'] ?? null) || ! is_array($data['host'] ?? null)) {
            return null;
        }

        return new self($data);
    }

    public static function isMark(mixed $value): bool
    {
        return is_string($value) && preg_match(self::MARK, $value) === 1;
    }

    public function room(): string
    {
        return $this->data['room'];
    }

    public function people(): ?string
    {
        return self::isMark($this->data['people'] ?? null) && is_array($this->data['guest'] ?? null) ? $this->data['people'] : null;
    }

    /**
     * @return list<int>
     */
    public function tooLong(): array
    {
        return array_values(array_map(intval(...), array_filter((array) ($this->data['too_long'] ?? []), is_numeric(...))));
    }

    /**
     * @return array{room: string, people: string|null, status: string, math: bool, host: array{name: string, connected: bool, bot: bool}, guest: array{name: string, connected: bool, bot: bool}|null, subject: string, private: bool, count: int, too_long: list<int>}
     */
    public function summary(): array
    {
        return [
            'room' => $this->room(),
            'people' => $this->people(),
            'status' => $this->text($this->data['status'] ?? null),
            'math' => $this->isMath(),
            'host' => $this->person($this->data['host']),
            'guest' => is_array($this->data['guest'] ?? null) ? $this->person($this->data['guest']) : null,
            'subject' => $this->text($this->data['subject']['name'] ?? null),
            'private' => $this->isPrivate(),
            'count' => is_numeric($this->data['question_count'] ?? null) ? (int) $this->data['question_count'] : 0,
            'too_long' => $this->tooLong(),
        ];
    }

    /**
     * @return array{room: string, host: string, guest: string|null, subject: string, math: bool, status: string}
     */
    public function listing(): array
    {
        return [
            'room' => $this->room(),
            'host' => $this->text($this->data['host']['name'] ?? null),
            'guest' => is_array($this->data['guest'] ?? null) ? $this->text($this->data['guest']['name'] ?? null) : null,
            'subject' => $this->text($this->data['subject']['name'] ?? null),
            'math' => $this->isMath(),
            'status' => $this->text($this->data['status'] ?? null),
        ];
    }

    /**
     * @return list<array{number: int, text: string, options: list<array{text: string, correct: bool}>, image: string|null, on_air: bool, broken: bool, too_long: bool}>
     */
    public function questions(): array
    {
        $isPrivate = $this->isPrivate();
        $tooLong = $this->tooLong();

        return array_values(array_map(function (array $question) use ($isPrivate, $tooLong): array {
            $image = $this->text($question['image_url'] ?? null);
            $image = preg_match('#\A(?:https?://|/(?!/))#i', $image) === 1 ? $image : null;
            $correct = $this->text($question['correct'] ?? null);
            $number = is_numeric($question['number'] ?? null) ? (int) $question['number'] : 0;

            return [
                'number' => $number,
                'text' => $this->text($question['text'] ?? null),
                'options' => array_values(array_map(
                    fn (string $option): array => ['text' => $option, 'correct' => $option === $correct],
                    array_filter((array) ($question['options'] ?? []), is_string(...)),
                )),
                'image' => $image,
                'on_air' => $image !== null && $this->isVisibleOnAir($image, $isPrivate),
                'broken' => ($question['image_unavailable'] ?? false) === true,
                'too_long' => in_array($number, $tooLong, true),
            ];
        }, array_filter((array) ($this->data['questions'] ?? []), is_array(...))));
    }

    private function isMath(): bool
    {
        return ($this->data['mode'] ?? null) === 'math';
    }

    private function isPrivate(): bool
    {
        if ($this->isMath()) {
            return false;
        }

        $id = $this->data['subject']['id'] ?? null;

        return once(fn (): bool => ! is_numeric($id) || ContentSet::query()
            ->whereKey((int) $id)
            ->where('type', GameContentService::SET_TYPE)
            ->where('status', 'published')
            ->value('visibility') !== GameContentService::VISIBILITY_PUBLIC);
    }

    private function isVisibleOnAir(string $image, bool $isPrivate): bool
    {
        $host = $this->hostOf($image);
        $pageHosts = array_map(fn (string $page): string => strtolower(trim($page)), explode(',', (string) config('live.page_hosts')));
        $isOnSite = in_array($host, ['', $this->hostOf((string) config('app.url'))], true);

        return ($host !== '' && in_array($host, $pageHosts, true)) || ($isOnSite && ! $isPrivate);
    }

    private function hostOf(string $url): string
    {
        return strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
    }

    /**
     * @param  array<string, mixed>  $person
     * @return array{name: string, connected: bool, bot: bool}
     */
    private function person(array $person): array
    {
        return [
            'name' => $this->text($person['name'] ?? null),
            'connected' => ($person['connected'] ?? false) === true,
            'bot' => ($person['bot'] ?? false) === true,
        ];
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}

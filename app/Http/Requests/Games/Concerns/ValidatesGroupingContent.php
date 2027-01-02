<?php

namespace App\Http\Requests\Games\Concerns;

use App\Models\ContentSet;
use App\Models\EducationSubject;
use App\Models\MediaAsset;
use App\Services\Games\GameContentService;
use App\Support\ContentLanguages;
use App\Support\GameBackground;
use App\Support\GroupPicture;
use App\Support\MediaIdentifier;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

trait ValidatesGroupingContent
{
    private bool $holdsUnattachedPicture = false;

    private function groupingRules(array $coverImageRules): array
    {
        $minGroups = (int) config('games.grouping.min_groups', 2);
        $maxGroups = (int) config('games.grouping.max_groups', 8);
        $minElements = (int) config('games.grouping.min_elements', 2);
        $maxElements = (int) config('games.grouping.max_elements', 100);

        return [
            'game_key' => ['required', 'string', Rule::in(array_keys((array) config('games.supported_games', [])))],
            'title' => ['required', 'string', 'min:3', 'max:150'],
            'description' => ['required', 'string', 'min:20', 'max:300'],
            'cover_image' => $coverImageRules,
            ...$this->coverMediaRules(),
            'remove_cover_image' => ['nullable', 'boolean'],
            'language' => ['required', 'string', Rule::in(ContentLanguages::codes())],
            'grade_id' => ['nullable', 'integer', 'exists:education_grades,id'],
            'grade_ids' => ['required_without:grade_other', 'array', 'max:12'],
            'grade_ids.*' => ['required', 'integer', 'distinct', 'exists:education_grades,id'],
            'grade_other' => ['nullable', 'string', 'max:40'],
            'subject_id' => [
                'required',
                'string',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $subjectId = trim((string) $value);

                    if ($subjectId === 'other') {
                        return;
                    }

                    if ($subjectId === '' || ! ctype_digit($subjectId) || ! EducationSubject::query()->whereKey((int) $subjectId)->exists()) {
                        $fail(__('validation.exists', ['attribute' => __('games.fields.subject')]));
                    }
                },
            ],
            'visibility' => ['required', 'string', Rule::in([
                GameContentService::VISIBILITY_PRIVATE,
                GameContentService::VISIBILITY_PUBLIC,
            ])],
            'ground' => ['nullable', 'string', Rule::in(GameBackground::ids())],
            'groups' => ['required', 'array', 'min:'.$minGroups, 'max:'.$maxGroups],
            'groups.*.id' => ['nullable', 'integer', 'distinct'],
            'groups.*.key' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/', 'distinct'],
            'groups.*.name' => ['required', 'string', 'min:1', 'max:120'],
            'groups.*.color' => ['required', 'string', Rule::in(['emerald', 'blue', 'violet', 'amber', 'rose', 'cyan', 'lime', 'orange'])],
            ...$this->groupBackgroundMediaRules('groups.*.'),
            'groups.*.remove_background' => ['nullable', 'boolean'],
            'groups.*.picture' => ['nullable', 'string', Rule::in(GroupPicture::ids())],
            'questions' => ['required', 'array', 'min:'.$minElements, 'max:'.$maxElements],
            'questions.*.id' => ['nullable', 'integer', 'distinct'],
            'questions.*.group_key' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'questions.*.type' => ['required', 'string', Rule::in(['text', 'image'])],
            'questions.*.text' => ['nullable', 'string', 'max:500'],
            'questions.*.alt' => ['nullable', 'string', 'max:160'],
            ...$this->questionMediaRules('questions.*.'),
            'questions.*.remove_image' => ['nullable', 'boolean'],
        ];
    }

    private function validateGrouping(Validator $validator): void
    {
        $groups = collect((array) $this->input('groups', []))
            ->filter(fn (mixed $group): bool => is_array($group))
            ->values();
        $keys = $groups
            ->map(fn (array $group): string => trim((string) ($group['key'] ?? '')))
            ->filter(fn (string $key): bool => $key !== '')
            ->values();
        $normalizedNames = [];

        foreach ($groups as $index => $group) {
            $name = preg_replace('/\s+/u', ' ', trim((string) ($group['name'] ?? ''))) ?? '';
            $normalized = mb_strtolower($name, 'UTF-8');

            if ($normalized !== '' && in_array($normalized, $normalizedNames, true)) {
                $validator->errors()->add("groups.$index.name", __('grouping.validation.group_unique'));
            }

            $normalizedNames[] = $normalized;
        }

        foreach (array_values((array) $this->input('questions', [])) as $index => $element) {
            if (! is_array($element)) {
                continue;
            }

            $groupKey = trim((string) ($element['group_key'] ?? ''));
            $type = trim((string) ($element['type'] ?? 'text'));
            $removeImage = filter_var($element['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $hasImage = $this->hasMediaIdentifier($element, 'temp_image_uuid', 'temp_image_id')
                || (! $removeImage && $this->hasMediaIdentifier($element, 'existing_media_uuid', 'existing_media_id'));

            if (! $keys->containsStrict($groupKey)) {
                $validator->errors()->add("questions.$index.group_key", __('grouping.validation.group_invalid'));
            }

            if ($type === 'text' && trim((string) ($element['text'] ?? '')) === '') {
                $validator->errors()->add("questions.$index.text", __('grouping.validation.text_required'));
            }

            if ($type === 'image' && ! $hasImage) {
                $validator->errors()->add("questions.$index.temp_image_id", __('grouping.validation.image_required'));
            }
        }

        $this->validateGroupingMediaOwnership($validator);
    }

    private function validateGroupingMediaOwnership(Validator $validator): void
    {
        $temporaryIdentifiers = $this->groupingMediaIdentifiers('temp_background_uuid', 'temp_background_id', 'temp_image_uuid', 'temp_image_id');
        $ownedTemporary = $this->ownedTemporaryMediaCount($temporaryIdentifiers);

        if ($ownedTemporary !== $temporaryIdentifiers->count()) {
            $validator->errors()->add('questions', __('grouping.validation.media_invalid'));
        }

        $set = $this->route('contentSet');
        $existingIdentifiers = $this->groupingMediaIdentifiers('existing_background_uuid', 'existing_background_id', 'existing_media_uuid', 'existing_media_id');

        if ($existingIdentifiers->isEmpty()) {
            return;
        }

        if (! $set instanceof ContentSet) {
            $validator->errors()->add('questions', __('grouping.validation.media_invalid'));

            return;
        }

        $setMedia = MediaAsset::query()
            ->whereIn('id', $set->items()
                ->whereIn('type', [GameContentService::ITEM_GROUPING_GROUP, GameContentService::ITEM_GROUPING_ELEMENT])
                ->whereNotNull('media_id')
                ->pluck('media_id')
                ->all())
            ->get(['id', 'uuid']);

        $matched = $existingIdentifiers
            ->filter(fn (int|string $identifier): bool => $setMedia->contains(
                fn (MediaAsset $asset): bool => is_string($identifier)
                    ? (string) $asset->uuid === $identifier
                    : (int) $asset->getKey() === $identifier,
            ))
            ->count();

        if ($matched !== $existingIdentifiers->count()) {
            $this->holdsUnattachedPicture = true;
            $validator->errors()->add('questions', __('grouping.validation.media_invalid'));
        }
    }

    /**
     * @param  Collection<int, int|string>  $identifiers
     */
    private function ownedTemporaryMediaCount(Collection $identifiers): int
    {
        if ($identifiers->isEmpty()) {
            return 0;
        }

        $uuids = $identifiers->filter(fn (int|string $identifier): bool => is_string($identifier))->values()->all();
        $ids = $identifiers->filter(fn (int|string $identifier): bool => is_int($identifier))->values()->all();

        return (int) MediaAsset::query()
            ->where('user_id', $this->user()?->getKey())
            ->where('kind', GameContentService::TEMP_QUESTION_IMAGE_KIND)
            ->where(function ($query) use ($uuids, $ids): void {
                $query
                    ->when($uuids !== [], fn ($nested) => $nested->orWhereIn('uuid', $uuids))
                    ->when($ids !== [], fn ($nested) => $nested->orWhereIn('id', $ids));
            })
            ->count();
    }

    /**
     * @return Collection<int, int|string>
     */
    private function groupingMediaIdentifiers(
        string $groupUuidKey,
        string $groupLegacyKey,
        string $elementUuidKey,
        string $elementLegacyKey,
    ): Collection {
        return collect((array) $this->input('groups', []))
            ->filter(fn (mixed $group): bool => is_array($group))
            ->map(fn (array $group): int|string|null => MediaIdentifier::fromInput($group, $groupUuidKey, $groupLegacyKey))
            ->merge(
                collect((array) $this->input('questions', []))
                    ->filter(fn (mixed $element): bool => is_array($element))
                    ->map(fn (array $element): int|string|null => MediaIdentifier::fromInput($element, $elementUuidKey, $elementLegacyKey)),
            )
            ->filter(fn (int|string|null $identifier): bool => $identifier !== null)
            ->unique()
            ->values();
    }

    private function isGroupingGame(): bool
    {
        return (string) $this->input('game_key') === GameContentService::GAME_GROUPING;
    }
}

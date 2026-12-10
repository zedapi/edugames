<?php

namespace App\Services\Search;

use App\Models\BlogPost;
use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\LibraryBook;
use App\Models\OnlineQuizSubject;
use App\Models\Plan;
use App\Models\SavedItem;
use App\Models\SearchDocument;
use App\Models\VideoLesson;
use App\Services\Games\GameContentService;
use App\Support\DatabaseReadiness;
use App\Support\Localization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SearchDocumentIndexer
{
    public const CATEGORY_GAMES = 'games';

    public const CATEGORY_MATERIALS = 'materials';

    public const CATEGORY_BLOG = 'blog';

    public const CATEGORY_VIDEOS = 'videos';

    public const CATEGORY_SUBJECTS = 'subjects';

    public const CATEGORY_PRICING = 'pricing';

    public const CATEGORY_QUIZZES = 'quizzes';

    public const CATEGORY_LIBRARY = 'library';

    private ?bool $searchDocumentsTableExists = null;

    private ?bool $educationSubjectHasIsActive = null;

    /**
     * @return array<int, class-string<Model>>
     */
    public function modelClasses(): array
    {
        return [
            ContentSet::class,
            SavedItem::class,
            BlogPost::class,
            VideoLesson::class,
            EducationSubject::class,
            OnlineQuizSubject::class,
            Plan::class,
            LibraryBook::class,
        ];
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return array<int, string>
     */
    public function eagerLoadsFor(string $modelClass): array
    {
        return match ($modelClass) {
            ContentSet::class, OnlineQuizSubject::class => ['grade:id,name,name_ru,number', 'subject:id,name,name_ru,name_en,name_de,name_es'],
            LibraryBook::class => ['subject:id,name,name_ru,name_en,name_de,name_es'],
            default => [],
        };
    }

    public function indexModel(Model $model): void
    {
        if (! $this->searchDocumentsReady()) {
            return;
        }

        $payload = match (true) {
            $model instanceof ContentSet => $this->contentSetPayload($model),
            $model instanceof SavedItem => $this->savedItemPayload($model),
            $model instanceof BlogPost => $this->blogPostPayload($model),
            $model instanceof VideoLesson => $this->videoLessonPayload($model),
            $model instanceof EducationSubject => $this->educationSubjectPayload($model),
            $model instanceof OnlineQuizSubject => $this->onlineQuizSubjectPayload($model),
            $model instanceof Plan => $this->planPayload($model),
            $model instanceof LibraryBook => $this->libraryBookPayload($model),
            default => null,
        };

        if ($payload === null) {
            $this->deleteModelDocument($model::class, (int) $model->getKey());

            return;
        }

        SearchDocument::query()->updateOrCreate([
            'document_key' => $payload['document_key'],
        ], $payload);
    }

    public function deleteModelDocument(string $modelClass, int $modelId): void
    {
        if (! $this->searchDocumentsReady()) {
            return;
        }

        SearchDocument::query()
            ->where('document_key', $this->documentKey($modelClass, $modelId))
            ->delete();
    }

    public function indexStaticDocuments(): int
    {
        if (! $this->searchDocumentsReady()) {
            return 0;
        }

        $count = 0;

        foreach (Localization::enabledLocales() as $locale) {
            foreach ($this->staticGamePayloads($locale) as $payload) {
                SearchDocument::query()->updateOrCreate([
                    'document_key' => $payload['document_key'],
                ], $payload);
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function contentSetPayload(ContentSet $set): ?array
    {
        if ($set->trashed()
            || $set->type !== GameContentService::SET_TYPE
            || $set->status !== 'published'
            || trim((string) $set->uuid) === '') {
            return null;
        }

        $locale = $this->locale($set->language);
        $visibility = $set->visibility === GameContentService::VISIBILITY_PUBLIC
            ? SearchDocument::VISIBILITY_PUBLIC
            : SearchDocument::VISIBILITY_OWNER;
        $gameKey = (string) data_get($set->config, 'game_key', GameContentService::GAME_TUG_OF_WAR);

        return $this->payload([
            'document_key' => $this->documentKey($set::class, (int) $set->getKey()),
            'searchable_type' => 'content_set',
            'searchable_id' => (int) $set->getKey(),
            'owner_id' => (int) $set->owner_id,
            'locale' => $locale,
            'category' => self::CATEGORY_GAMES,
            'visibility' => $visibility,
            'title' => (string) $set->title,
            'description' => (string) $set->description,
            'keywords' => implode(' ', array_filter([
                $gameKey,
                ...$this->educationTerms($set->subject, $set->grade),
                data_get(config('games.supported_games.'.$gameKey, []), 'label'),
                $this->contentSetInnerText($set),
            ])),
            'url' => Localization::path('/games/'.$set->uuid, $locale),
            'icon' => 'game',
            'weight' => $visibility === SearchDocument::VISIBILITY_PUBLIC ? 760 : 620,
            'popularity' => (int) $set->plays_count,
            'source_updated_at' => $set->updated_at,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function savedItemPayload(SavedItem $item): ?array
    {
        if ($item->trashed()) {
            return null;
        }

        $metadata = is_array($item->metadata) ? $item->metadata : [];
        $tags = is_array($item->tags) ? $item->tags : [];

        // Match the public browse/view rule (SavedMaterialService::publicFeed /
        // findForViewer): a material is publicly discoverable when its visibility
        // is public (and not trashed, already checked above) — status is not part
        // of the public rule. Private items stay owner-scoped.
        $isPublic = $item->visibility === SavedItem::VISIBILITY_PUBLIC;
        $visibility = $isPublic
            ? SearchDocument::VISIBILITY_PUBLIC
            : SearchDocument::VISIBILITY_OWNER;

        return $this->payload([
            'document_key' => $this->documentKey($item::class, (int) $item->getKey()),
            'searchable_type' => 'saved_item',
            'searchable_id' => (int) $item->getKey(),
            'owner_id' => (int) $item->user_id,
            'locale' => $this->locale($item->language),
            'category' => self::CATEGORY_MATERIALS,
            'visibility' => $visibility,
            'title' => (string) $item->title,
            'description' => implode(' - ', array_filter([
                $item->subject_name,
                $item->grade_label,
                __('materials.types.'.$item->item_type, [], $this->locale($item->language) ?? Localization::defaultLocale()),
            ])),
            'keywords' => implode(' ', array_filter([
                $item->item_type,
                $item->folder,
                implode(' ', array_map('strval', $tags)),
                implode(' ', array_map(fn ($value): string => is_scalar($value) ? (string) $value : '', $metadata)),
                $this->savedItemInnerText($item),
            ])),
            // Public materials must link to the shared /materials/public route
            // (viewable by anyone via findForViewer). The per-type route uses
            // findForUser and 404s for non-owners, so it is only correct for
            // owner-scoped (private) results, which are surfaced to the owner.
            'url' => $isPublic
                ? Localization::path('/materials/public/'.$item->uuid, $this->locale($item->language))
                : Localization::path('/materials/'.$item->item_type.'/'.$item->uuid, $this->locale($item->language)),
            'icon' => 'book-open',
            'weight' => 640,
            'popularity' => (int) $item->views_count,
            'published_at' => $item->published_at,
            'source_updated_at' => $item->updated_at,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function blogPostPayload(BlogPost $post): ?array
    {
        if ($post->trashed() || ! $post->is_published || ! $post->published_at || $post->published_at->isFuture()) {
            return null;
        }

        $locale = $this->locale($post->locale);

        return $this->payload([
            'document_key' => $this->documentKey($post::class, (int) $post->getKey()),
            'searchable_type' => 'blog_post',
            'searchable_id' => (int) $post->getKey(),
            'owner_id' => (int) $post->author_id,
            'locale' => $locale,
            'category' => self::CATEGORY_BLOG,
            'visibility' => SearchDocument::VISIBILITY_PUBLIC,
            'title' => (string) $post->title,
            'description' => (string) ($post->excerpt ?: $post->meta_description),
            'keywords' => $this->plainText((string) $post->content, 1600),
            'url' => Localization::path('/blog/'.$post->slug, $locale),
            'icon' => 'article',
            'weight' => $post->is_featured ? 830 : 720,
            'popularity' => (int) $post->views_count,
            'published_at' => $post->published_at,
            'source_updated_at' => $post->updated_at,
        ]);
    }

    /**
     * A book is one row in one language, so its document carries that language rather
     * than the UI locale it was written from. Deactivating a book returns null here, and
     * the observer then deletes the document — the same path a soft delete takes.
     *
     * Listability is `isPublished()` and never a second copy of its three conditions: the
     * document's URL is resolved by `scopePublished()`, so a predicate that is wider here
     * indexes a book whose own page answers 404. `active_slug` is the extra condition this
     * side owns, because the URL is built from it.
     *
     * @return array<string, mixed>|null
     */
    private function libraryBookPayload(LibraryBook $book): ?array
    {
        if (! $book->isPublished() || $book->active_slug === null) {
            return null;
        }

        $locale = $this->locale($book->language);
        $authors = is_array($book->authors) ? implode(', ', $book->authors) : '';

        return $this->payload([
            'document_key' => $this->documentKey($book::class, (int) $book->getKey()),
            'searchable_type' => 'library_book',
            'searchable_id' => (int) $book->getKey(),
            // The operator who entered it is not its owner in any sense a reader can act
            // on, and the document is public either way.
            'owner_id' => null,
            // The catalogue lists every language behind one filter, so a Russian textbook
            // is reachable from the Uzbek interface; filing its document under its own
            // language hid 272 of 588 books from search there. The URL still points at the
            // book's own language, which is its canonical page.
            'locale' => null,
            'category' => self::CATEGORY_LIBRARY,
            'visibility' => SearchDocument::VISIBILITY_PUBLIC,
            'title' => (string) $book->title,
            'description' => (string) ($book->description ?: $authors),
            'keywords' => $this->plainText(trim($authors.' '.$book->publisher.' '.($book->subject->name ?? '')), 400),
            'url' => Localization::path('/library/'.$book->active_slug, $locale),
            'icon' => 'library',
            'weight' => 700,
            'popularity' => (int) $book->views_count,
            'published_at' => $book->created_at,
            'source_updated_at' => $book->updated_at,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function videoLessonPayload(VideoLesson $lesson): ?array
    {
        if ($lesson->trashed() || ! $lesson->is_published || ! $lesson->published_at || $lesson->published_at->isFuture()) {
            return null;
        }

        $locale = $this->locale($lesson->locale);

        return $this->payload([
            'document_key' => $this->documentKey($lesson::class, (int) $lesson->getKey()),
            'searchable_type' => 'video_lesson',
            'searchable_id' => (int) $lesson->getKey(),
            'owner_id' => (int) $lesson->creator_id,
            'locale' => $locale,
            'category' => self::CATEGORY_VIDEOS,
            'visibility' => SearchDocument::VISIBILITY_PUBLIC,
            'title' => (string) $lesson->title,
            'description' => (string) $lesson->description,
            'keywords' => implode(' ', array_filter([$lesson->oembed_title, $lesson->oembed_author_name, $lesson->youtube_id])),
            'url' => Localization::path('/videos/'.$lesson->slug, $locale),
            'icon' => 'play-circle',
            'weight' => 700,
            'published_at' => $lesson->published_at,
            'source_updated_at' => $lesson->updated_at,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function educationSubjectPayload(EducationSubject $subject): ?array
    {
        if ($this->educationSubjectsHaveIsActive() && ! $subject->is_active) {
            return null;
        }

        return $this->payload([
            'document_key' => $this->documentKey($subject::class, (int) $subject->getKey()),
            'searchable_type' => 'education_subject',
            'searchable_id' => (int) $subject->getKey(),
            'locale' => null,
            'category' => self::CATEGORY_SUBJECTS,
            'visibility' => SearchDocument::VISIBILITY_PUBLIC,
            'title' => (string) $subject->name,
            'description' => (string) ($subject->description_uz ?: $subject->description_ru),
            'keywords' => implode(' ', array_filter([
                $subject->slug,
                $subject->code,
                $subject->category,
                $subject->name_ru,
                $subject->name_en,
                $subject->name_de,
                $subject->name_es,
            ])),
            'url' => Localization::path('/games?subject='.$subject->getKey()),
            'icon' => $subject->icon ?: 'book-open',
            'weight' => 680,
            'source_updated_at' => $subject->updated_at,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function onlineQuizSubjectPayload(OnlineQuizSubject $subject): ?array
    {
        if (! $subject->is_active) {
            return null;
        }

        $locale = $this->locale($subject->language);

        return $this->payload([
            'document_key' => $this->documentKey($subject::class, (int) $subject->getKey()),
            'searchable_type' => 'online_quiz_subject',
            'searchable_id' => (int) $subject->getKey(),
            'owner_id' => (int) $subject->user_id,
            'locale' => $locale,
            'category' => self::CATEGORY_QUIZZES,
            'visibility' => SearchDocument::VISIBILITY_OWNER,
            'title' => (string) $subject->name,
            'description' => (string) $subject->description,
            'keywords' => implode(' ', array_filter([
                ...$this->educationTerms($subject->subject, $subject->grade),
                $subject->visibility,
            ])),
            'url' => Localization::path('/games/online-quiz/subjects/'.$subject->getKey(), $locale),
            'icon' => 'clipboard-list',
            'weight' => 650,
            'source_updated_at' => $subject->updated_at,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function planPayload(Plan $plan): ?array
    {
        if (! $plan->is_public || ! $plan->is_active) {
            return null;
        }

        return $this->payload([
            'document_key' => $this->documentKey($plan::class, (int) $plan->getKey()),
            'searchable_type' => 'plan',
            'searchable_id' => (int) $plan->getKey(),
            'locale' => null,
            'category' => self::CATEGORY_PRICING,
            'visibility' => SearchDocument::VISIBILITY_PUBLIC,
            'title' => (string) $plan->name,
            'description' => (string) $plan->description,
            'keywords' => implode(' ', array_filter([$plan->code, $plan->billing_period, $plan->currency, (string) $plan->price_minor])),
            'url' => Localization::path('/pricing#plan-'.$plan->code),
            'icon' => $plan->is_recommended ? 'crown' : 'credit-card',
            'weight' => $plan->is_recommended ? 900 : 720,
            'popularity' => max(0, 1000 - (int) $plan->sort_order),
            'source_updated_at' => $plan->updated_at,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function staticGamePayloads(string $locale): array
    {
        return collect((array) config('games.catalog', []))
            ->map(function (array $game, string $key) use ($locale): array {
                $routeParams = (array) ($game['route_params'] ?? []);
                $path = $this->gamePath((string) ($game['route_name'] ?? ''), $routeParams, $key);

                return $this->payload([
                    'document_key' => 'static_game:'.$locale.':'.$key,
                    'searchable_type' => 'static_game',
                    'searchable_id' => null,
                    'locale' => $locale,
                    'category' => self::CATEGORY_GAMES,
                    'visibility' => SearchDocument::VISIBILITY_PUBLIC,
                    'title' => __((string) ($game['label'] ?? $key), [], $locale),
                    'description' => __((string) ($game['description'] ?? ''), [], $locale),
                    'keywords' => str_replace('_', ' ', $key),
                    'url' => Localization::path($path, $locale),
                    'icon' => 'game',
                    'weight' => 860,
                    'source_updated_at' => now(),
                ]);
            })
            ->values()
            ->all();
    }

    private function gamePath(string $routeName, array $routeParams, string $key): string
    {
        return match ($routeName) {
            'games.tug-of-war.hub' => '/games/tug-of-war',
            'games.baraban.hub' => '/games/baraban',
            'games.match-pairs.hub' => '/games/match-pairs',
            'games.jeopardy.hub' => '/games/jeopardy',
            'games.tickets.hub' => '/games/tickets',
            'games.true-false.hub' => '/games/true-false',
            'games.online' => '/games/online',
            'games.online-quiz.hub' => '/games/online-quiz',
            'games.free.show' => '/games/'.((string) ($routeParams['game'] ?? $key)),
            default => '/games',
        };
    }

    /**
     * Collect the searchable inner text of a game set — question prompts,
     * answer option labels, jeopardy board categories, and descriptive
     * answer-payload fields — so a set is findable by its actual content and
     * not only its title. Correct answers (answer/accepted_answers) are
     * deliberately excluded so games are not surfaced by typing the solution.
     */
    private function contentSetInnerText(ContentSet $set): string
    {
        $setId = $set->getKey();
        $parts = [];

        // Question prompts + descriptive answer-payload fields. Read via the
        // query builder (plain rows) so no under-typed Eloquent cast/relation
        // is involved. Correct answers are intentionally not read.
        foreach (DB::table('content_items')->where('set_id', $setId)->get(['prompt', 'answer_payload']) as $row) {
            if (is_string($row->prompt)) {
                $parts[] = $row->prompt;
            }

            $answerPayload = is_string($row->answer_payload) ? json_decode($row->answer_payload, true) : null;

            if (is_array($answerPayload)) {
                foreach (['category', 'caption'] as $key) {
                    $value = $answerPayload[$key] ?? null;

                    if (is_string($value)) {
                        $parts[] = $value;
                    }
                }
            }
        }

        // Answer option labels for every question in the set.
        $optionTexts = DB::table('content_item_options')
            ->join('content_items', 'content_item_options.item_id', '=', 'content_items.id')
            ->where('content_items.set_id', $setId)
            ->pluck('content_item_options.text');

        foreach ($optionTexts as $text) {
            if (is_string($text)) {
                $parts[] = $text;
            }
        }

        // Jeopardy board categories live on the set config, not on the items.
        foreach ((array) data_get($set->config, 'categories', []) as $category) {
            if (is_string($category)) {
                $parts[] = $category;
            } elseif (is_array($category)) {
                foreach ($category as $value) {
                    if (is_scalar($value)) {
                        $parts[] = (string) $value;
                    }
                }
            }
        }

        return $this->joinUnique($parts);
    }

    /**
     * Collect the searchable inner text of a saved material. Currently pulls
     * crossword words and clues out of the payload so a crossword is findable
     * by the words and hints it contains. Other material types contribute
     * nothing here (their metadata/topic is already indexed above).
     */
    private function savedItemInnerText(SavedItem $item): string
    {
        $payload = $item->payload;

        $parts = [];

        foreach ((array) data_get($payload, 'data.grid.words', []) as $word) {
            foreach ([data_get($word, 'word'), data_get($word, 'clue')] as $value) {
                if (is_string($value)) {
                    $parts[] = $value;
                }
            }
        }

        foreach (['across', 'down'] as $direction) {
            foreach ((array) data_get($payload, 'data.clues.'.$direction, []) as $clue) {
                foreach ([data_get($clue, 'word'), data_get($clue, 'clue')] as $value) {
                    if (is_string($value)) {
                        $parts[] = $value;
                    }
                }
            }
        }

        return $this->joinUnique($parts);
    }

    /**
     * @param  array<int, string>  $parts
     */
    private function joinUnique(array $parts): string
    {
        $parts = array_filter(
            array_map('trim', $parts),
            static fn (string $value): bool => $value !== '',
        );

        return implode(' ', array_unique($parts));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function payload(array $payload): array
    {
        $payload['title'] = Str::limit($this->plainText((string) ($payload['title'] ?? ''), 255), 255, '');
        $payload['description'] = $this->plainText((string) ($payload['description'] ?? ''), 700) ?: null;
        $payload['keywords'] = $this->plainText((string) ($payload['keywords'] ?? ''), 8000) ?: null;
        $payload['status'] = $payload['status'] ?? 'active';
        $payload['weight'] = max(1, min(1000, (int) ($payload['weight'] ?? 100)));
        $payload['popularity'] = max(0, (int) ($payload['popularity'] ?? 0));
        $payload['published_at'] = $this->timestamp($payload['published_at'] ?? null);
        $payload['source_updated_at'] = $this->timestamp($payload['source_updated_at'] ?? null);

        return $payload;
    }

    private function plainText(string $value, int $limit): string
    {
        $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('/\s+/u', ' ', trim($value)) ?? '';

        return Str::limit($value, $limit, '');
    }

    private function locale(mixed $locale): ?string
    {
        $normalized = Localization::normalize(is_string($locale) ? $locale : null);

        return Localization::isEnabled($normalized) ? $normalized : null;
    }

    private function timestamp(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value;
        }

        return null;
    }

    private function documentKey(string $modelClass, int $modelId): string
    {
        return str_replace('\\', '.', $modelClass).':'.$modelId;
    }

    private function searchDocumentsReady(): bool
    {
        return $this->searchDocumentsTableExists ??= DatabaseReadiness::table('search_documents', 'search_documents');
    }

    private function educationSubjectsHaveIsActive(): bool
    {
        return $this->educationSubjectHasIsActive ??= Schema::hasColumn('education_subjects', 'is_active');
    }

    /**
     * @return list<string>
     */
    private function educationTerms(?EducationSubject $subject, ?EducationGrade $grade): array
    {
        return array_values(array_unique(array_filter([
            $subject?->name,
            $subject?->name_ru,
            $subject?->name_en,
            $subject?->name_de,
            $subject?->name_es,
            $grade?->name,
            $grade?->name_ru,
            $grade?->localizedName('en'),
        ], fn (?string $term): bool => is_string($term) && trim($term) !== '')));
    }
}

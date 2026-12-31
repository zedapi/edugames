<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RedirectsPastLastPage;
use App\Models\ContentSet;
use App\Models\LibraryBook;
use App\Models\LibraryBookSave;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Library\LibraryAccessService;
use App\Services\Library\LibraryCatalogueService;
use App\Support\GradeBadge;
use App\Support\LibrarySupport;
use App\Support\Localization;
use App\Support\MediaAssetUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class LibraryController extends Controller
{
    use RedirectsPastLastPage;

    public function __construct(
        private readonly LibraryCatalogueService $catalogue,
        private readonly LibraryAccessService $access,
    ) {}

    /**
     * The locale is positional: `Request` first, then `string $locale`, then the rest.
     * The wrong order is a runtime 404 or 500 that an API-only test never reaches.
     */
    public function index(Request $request, string $locale): RedirectResponse|View
    {
        $this->ensureEnabled();

        $filters = $this->catalogue->filters($request);
        $books = $this->catalogue->paginate($filters);

        if ($redirect = $this->redirectPastLastPage($books)) {
            return $redirect;
        }

        $pageLocale = Localization::normalize($locale) ?? Localization::defaultLocale();
        // An empty page is not evidence of an empty catalogue: a filter may hide every book.
        $catalogueEmpty = $books->total() === 0 && ! $this->catalogue->hasPublishedBooks();
        $isOwnList = $books->currentPage() === 1 || $filters['language'] === $this->catalogue->defaultLanguage();
        $repeatsAnotherList = $books->currentPage() > 1
            && $isOwnList
            && $filters['language'] === LibraryCatalogueService::ALL_LANGUAGES;

        return view('pages.library.index', [
            'title' => __('library.title'),
            'seo' => [
                'title' => __('library.seo.index_title'),
                'description' => __('library.seo.index_description'),
                'canonical' => url()->current(),
                'page' => $isOwnList ? $books : null,
                'alternates' => $books->currentPage() === 1,
                ...($catalogueEmpty || $repeatsAnotherList ? ['robots' => 'noindex, follow'] : []),
            ],
            'books' => $books,
            'cards' => $books->getCollection()
                ->map(fn (LibraryBook $book): array => $this->catalogue->cardPayload($book, $pageLocale, $request->user()))
                ->all(),
            'filters' => $filters,
            'catalogueEmpty' => $catalogueEmpty,
            'options' => [
                'grades' => $this->catalogue->gradeOptions($filters['language']),
                'subjects' => $this->catalogue->subjectOptions($filters['language']),
                'types' => $this->catalogue->typeOptions(),
                'languages' => $this->catalogue->languageOptions(),
            ],
        ]);
    }

    public function show(Request $request, string $locale, string $slug): View
    {
        $this->ensureEnabled();

        $pageLocale = Localization::normalize($locale) ?? Localization::defaultLocale();

        // Resolved on `active_slug`, never on `slug`: `slug` is frozen and stays on the row
        // after a soft delete, so resolving on it can match a withdrawn book.
        $book = LibraryBook::query()
            ->with(['subject', 'grades.grade', 'coverMedia'])
            ->published()
            ->where('active_slug', $slug)
            ->firstOrFail();

        $card = $this->catalogue->cardPayload($book, $pageLocale, $request->user());
        $image = $this->socialImage($book, $pageLocale);

        if ($request->user() === null && $request->hasSession()) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        return view('pages.library.show', [
            'title' => $book->title,
            'seo' => [
                'title' => $book->title.' - '.__('library.title'),
                'description' => $this->metaDescription($book, $card, $pageLocale),
                'canonical' => route('library.show', [
                    'locale' => Localization::contentLocaleFor($book->language),
                    'slug' => $book->active_slug,
                ]),
                'alternates' => false,
                'type' => 'article',
                'image' => $image,
                'json_ld' => $this->bookJsonLd($book, $image),
            ],
            'book' => $book,
            'card' => $card,
            'isSaved' => $this->isSaved($book, $request->user()),
            'related' => $this->related($book, $pageLocale, $request->user()),
        ]);
    }

    /**
     * The reader is a route on the full-screen layout, not a modal: Back works, the close
     * control is a link to the detail page, and no focus trap is owed.
     */
    public function read(Request $request, string $locale, string $slug): View
    {
        $this->ensureEnabled();

        $pageLocale = Localization::normalize($locale) ?? Localization::defaultLocale();

        $book = LibraryBook::query()
            ->with(['subject', 'pdfMedia', 'grades.grade'])
            ->where('active_slug', $slug)
            ->firstOrFail();

        $previewPages = $this->access->previewPages($request->user(), $book);

        // Publication state is part of entitlement, not a listing filter: a withdrawn book
        // is denied here for every viewer except a `library.manage` holder. A guest with a
        // bounded preview is the one new way past this: `previewPages()` is null for a
        // paid, unpublished or page-less title, so those stay 404 for a guest too — the
        // login redirect is the flag-off answer and lives in `library.preview`.
        if (! $this->access->isReadable($request->user(), $book) && $previewPages === null) {
            throw new NotFoundHttpException;
        }

        return view('pages.library.reader', [
            'title' => $book->title,
            'seo' => [
                'title' => $book->title.' - '.__('library.title'),
                'description' => __('library.seo.index_description'),
            ],
            'book' => $book,
            'locale' => $pageLocale,
            'detailUrl' => Localization::path('/library/'.$book->active_slug, $pageLocale),
            'openUrl' => route('api.library.open', ['book' => $book->public_id]),
            'progressUrl' => route('api.library.progress', ['book' => $book->public_id]),
            'canStoreProgress' => $request->user() !== null,
            'previewPages' => $previewPages,
            'readerContext' => $this->readerContext($book, $pageLocale),
            // The boundary modal reuses the live registration gate, so it needs that
            // gate's own return URLs. `variant` is `preview` rather than a quota variant:
            // there is no spent day to report and no reset line to show.
            'gateState' => $previewPages === null ? null : [
                'variant' => 'preview',
                // Not blocked at paint: the boundary is reached later, and the live gate
                // opens itself on a blocked state — which would put the modal over the
                // first page of the preview.
                'blocked' => false,
                'show_modal' => false,
                'resets_at' => null,
                'google_url' => route('games.guest-gate.google', ['locale' => $pageLocale, 'source' => 'library']),
                'register_url' => route('games.guest-gate.register', ['locale' => $pageLocale, 'source' => 'library']),
                'login_url' => route('games.guest-gate.login', ['locale' => $pageLocale, 'source' => 'library']),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $card
     */
    private function metaDescription(LibraryBook $book, array $card, string $locale): string
    {
        $facts = array_values(array_filter([
            $card['typeLabel'],
            trim((string) $book->subject?->localizedName($locale)),
            GradeBadge::format(array_column($card['grades'], 'number'), $locale),
            (string) ($book->publish_year ?: ''),
            (int) $book->pages_count < 1
                ? null
                : trans_choice('library.seo.pages', $book->pages_count, ['count' => $book->pages_count], $locale),
        ], static fn (?string $fact): bool => filled($fact)));

        for (; $facts !== []; array_pop($facts)) {
            $description = __('library.seo.book_description', [
                'title' => (string) $book->title,
                'facts' => implode(', ', $facts),
            ], $locale);

            if (mb_strlen($description) <= ContentSet::SEO_SUMMARY_LIMIT) {
                return $description;
            }
        }

        return (string) $book->title;
    }

    private function readerContext(LibraryBook $book, string $locale): ?string
    {
        $parts = [];
        $subject = $book->subject?->localizedName($locale);

        if (is_string($subject) && trim($subject) !== '') {
            $parts[] = trim($subject);
        }

        $numbers = [];
        $names = [];

        foreach ($book->grades as $row) {
            $number = $row->grade->number ?? $row->grade_number;

            if ($number !== null) {
                $numbers[] = (int) $number;
            } elseif ($row->grade !== null) {
                $names[] = trim($row->grade->localizedName($locale));
            }
        }

        $grades = implode(', ', array_filter([GradeBadge::format($numbers, $locale), ...$names]));

        if ($grades !== '') {
            $parts[] = $grades;
        }

        $line = implode(' · ', $parts);

        return $line !== '' ? $line : null;
    }

    /**
     * The share card's image. A private cover has no `variants` and no `preview_url`, so
     * the field every other module reads is null for every book — and a minted URL is no
     * substitute, because a preview crawler fetches this long after the mint has expired.
     * The same-origin media route resolves on every fetch and re-checks the book, so the
     * card follows a withdrawal instead of outliving it. Absolute, because the tag is read
     * outside this document.
     */
    private function socialImage(LibraryBook $book, string $locale): ?string
    {
        $asset = $book->coverMedia;

        if (! $asset instanceof MediaAsset || ! MediaAssetUrl::cdnAssetIsServable($asset)) {
            return null;
        }

        return Localization::configuredAbsoluteUrl(route('media.images.show', [
            'locale' => $locale,
            'mediaAsset' => $asset,
        ], false));
    }

    /**
     * @return array<string, mixed>
     */
    private function bookJsonLd(LibraryBook $book, ?string $image): array
    {
        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'Book',
            'name' => (string) $book->title,
            'inLanguage' => (string) $book->language,
        ];

        $authors = is_array($book->authors) ? $book->authors : [];

        if ($authors !== []) {
            $data['author'] = array_map(
                static fn (string $name): array => ['@type' => 'Person', 'name' => $name],
                $authors,
            );
        }

        $publisher = trim((string) $book->publisher);

        if ($publisher !== '') {
            $data['publisher'] = ['@type' => 'Organization', 'name' => $publisher];
        }

        if ($book->pages_count !== null) {
            $data['numberOfPages'] = (int) $book->pages_count;
        }

        if ($image !== null) {
            $data['image'] = $image;
        }

        return $data;
    }

    /**
     * The bookmark is an account feature, so the lookup is skipped entirely for a guest
     * rather than resolved to a guest identity the toggle could never write against.
     */
    private function isSaved(LibraryBook $book, ?User $viewer): bool
    {
        if (! $viewer instanceof User) {
            return false;
        }

        return LibraryBookSave::query()
            ->where('book_id', $book->getKey())
            ->where('identity_key', 'u:'.$viewer->getKey())
            ->exists();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function related(LibraryBook $book, string $locale, ?User $viewer): array
    {
        if ($book->subject_id === null) {
            return [];
        }

        return LibraryBook::query()
            ->with(['subject', 'grades.grade', 'coverMedia'])
            ->published()
            ->where('language', $book->language)
            ->where('subject_id', $book->subject_id)
            ->whereKeyNot($book->getKey())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(4)
            ->get()
            ->map(fn (LibraryBook $related): array => $this->catalogue->cardPayload($related, $locale, $viewer))
            ->all();
    }

    /**
     * The flag is resolved before any query, never after: a gate that ships disabled must
     * cost nothing per request.
     */
    private function ensureEnabled(): void
    {
        if (! LibrarySupport::isEnabled()) {
            throw new NotFoundHttpException;
        }
    }
}

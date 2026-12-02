<?php

namespace App\Http\Controllers\Legal;

use App\Http\Controllers\Controller;
use App\Models\LegalDocumentVersion;
use App\Support\LegalDocuments;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use Illuminate\View\View;

class LegalArchiveController extends Controller
{
    /**
     * The cross-document list is a reference surface, not a feed: it is bounded here so the
     * page can never read the whole archive, and each document's own page holds the rest.
     */
    private const CHANGES_LIMIT = 50;

    public function index(string $locale, string $document): View
    {
        $documentTitle = (string) __('legal.pages.'.$document.'.title');

        return view('pages.legal.archive', [
            'title' => __('legal.archive.title_for', ['document' => $documentTitle]),
            'document' => $document,
            'documentTitle' => $documentTitle,
            'versions' => LegalDocumentVersion::query()
                ->withoutSnapshot()
                ->forDocument($document)
                ->archiveOrder()
                ->get(),
        ]);
    }

    public function show(string $locale, string $document, string $version): View
    {
        $published = LegalDocumentVersion::publishedVersion($document, $version);

        abort_if($published === null, 404);

        $snapshot = $published->contentFor($locale);

        return view('pages.legal.archive-version', [
            // The snapshot title alone is the live document's title, so a tab, a bookmark and a
            // history entry could not tell the archived version from the text in force.
            'title' => __('legal.archive.version_title', [
                'document' => (string) ($snapshot['title'] ?? __('legal.pages.'.$document.'.title')),
                'version' => $published->version,
            ]),
            'document' => $document,
            'documentTitle' => (string) __('legal.pages.'.$document.'.title'),
            'version' => $published,
            'snapshot' => $snapshot,
            'isCurrent' => $published->version === LegalDocuments::version($document),
        ]);
    }

    public function changes(string $locale): View
    {
        return view('pages.legal.changes', [
            'title' => __('legal.archive.changes.title'),
            // A version published without a summary has nothing to say here, and rendering it as
            // "no change summary was published" turns an initial publication into a non-answer.
            // The page is what changed, so a row belongs on it only once a change is described.
            'versions' => $this->withPublishedPage(
                LegalDocumentVersion::query()
                    ->withoutSnapshot()
                    ->whereNotNull('change_summary')
                    ->archiveOrder()
                    ->limit(self::CHANGES_LIMIT)
                    ->get()
            ),
        ]);
    }

    /**
     * A row whose document no longer has published text has no name to show a reader, and a
     * bare column value is not copy; it is left out rather than printed raw.
     *
     * @param  Collection<int, LegalDocumentVersion>  $versions
     * @return Collection<int, LegalDocumentVersion>
     */
    private function withPublishedPage(Collection $versions): Collection
    {
        return $versions
            ->filter(static fn (LegalDocumentVersion $version): bool => Lang::has('legal.pages.'.$version->document.'.title'))
            ->values();
    }
}

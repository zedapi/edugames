<?php

use App\Models\SearchDocument;
use App\Services\Search\SearchService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class);

it('rejects an over-length search query', function (): void {
    getJson('/api/search?q='.str_repeat('a', 150))
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['errors' => ['q']]);
});

it('rejects an unknown search type instead of running an arbitrary column filter', function (): void {
    getJson('/api/search?q=algebra&type='.urlencode('games; DROP TABLE search_documents'))
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['errors' => ['type']]);
});

it('rejects an out-of-range result limit', function (): void {
    getJson('/api/search?q=algebra&limit=999')
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['errors' => ['limit']]);
});

it('safely handles SQL metacharacters in the query without injection or errors', function (): void {
    $seededCount = SearchDocument::query()->count();
    $malicious = "a'; DROP TABLE search_documents;-- %_";

    getJson('/api/search?q='.urlencode($malicious))
        ->assertOk()
        ->assertJsonPath('count', 0)
        ->assertJsonCount(0, 'results');

    // The bound/escaped query must not have executed the injected statement:
    // the table and its rows are untouched.
    expect(Schema::hasTable('search_documents'))->toBeTrue();
    expect(SearchDocument::query()->count())->toBe($seededCount);
});

it('rejects an unsupported locale', function (): void {
    getJson('/api/search?q=algebra&locale=xx')
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['errors' => ['locale']]);
});

it('coerces a blank type to the safe default of all', function (): void {
    getJson('/api/search?q=algebra&type=')
        ->assertOk()
        ->assertJsonPath('type', 'all')
        ->assertJsonPath('count', 0);
});

it('answers 200 for queries that end or start with a full-text operator', function (string $query): void {
    getJson('/api/search?q='.urlencode($query))->assertOk();
})->with([
    'Adabiyot 6-',
    '8-sinf',
    'C++',
    "o'zbek tili",
    '"x" (y) ~z >a <b @3',
    'Математика 5-класс',
]);

function searchDocumentFixture(): void
{
    SearchDocument::query()->create([
        'document_key' => 'test-search:adabiyot',
        'searchable_type' => 'tests',
        'category' => 'games',
        'visibility' => SearchDocument::VISIBILITY_PUBLIC,
        'status' => 'active',
        'title' => 'Adabiyot 6-sinf',
        'description' => 'Adabiyot savollari',
        'keywords' => 'adabiyot',
        'url' => '/uz/games/adabiyot',
        'icon' => 'search',
        'weight' => 100,
        'popularity' => 10,
    ]);
}

function searchServiceRejectingFullText(array $errorInfo): SearchService
{
    return new class($errorInfo) extends SearchService
    {
        private bool $rejected = false;

        public function __construct(private readonly array $errorInfo) {}

        protected function supportsFullText(string $query, string $booleanQuery): bool
        {
            return $booleanQuery !== '';
        }

        protected function fetchDocuments(Builder $builder): EloquentCollection
        {
            if (! $this->rejected) {
                $this->rejected = true;
                $previous = new PDOException('rejected');
                $previous->errorInfo = $this->errorInfo;

                throw new QueryException('mysql', 'select 1', [], $previous);
            }

            return parent::fetchDocuments($builder);
        }
    };
}

it('falls back to the portable search when the database rejects the full-text syntax', function (): void {
    searchDocumentFixture();
    app()->instance(SearchService::class, searchServiceRejectingFullText(['42000', 1064, 'syntax error']));
    Log::spy();

    getJson('/api/search?q='.urlencode('Adabiyot'))
        ->assertOk()
        ->assertJsonFragment(['title' => 'Adabiyot 6-sinf', 'url' => '/uz/games/adabiyot']);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'search.fulltext_rejected'
            && $context['query_hash'] === hash('sha256', '+adabiyot*')
            && ! str_contains(json_encode($context), 'adabiyot'))
        ->once();
});

it('falls back to the portable search when the column carries no full-text index', function (): void {
    searchDocumentFixture();
    // 1191 is the state a reader switched on ahead of its migration answers with; the
    // shared classifier must degrade it, not only the 1064 syntax refusal.
    app()->instance(SearchService::class, searchServiceRejectingFullText(['HY000', 1191, 'no matching key']));
    Log::spy();

    getJson('/api/search?q='.urlencode('Adabiyot'))
        ->assertOk()
        ->assertJsonFragment(['title' => 'Adabiyot 6-sinf']);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'search.fulltext_rejected'
            && $context['driver_code'] === 1191)
        ->once();
});

it('does not hide any other database failure behind the portable search', function (): void {
    searchDocumentFixture();
    app()->instance(SearchService::class, searchServiceRejectingFullText(['HY000', 2006, 'server has gone away']));
    Log::spy();

    getJson('/api/search?q='.urlencode('Adabiyot'))->assertStatus(500);

    Log::shouldNotHaveReceived('warning', fn (string $message): bool => $message === 'search.fulltext_rejected');
});

<?php

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\SavedItem;
use App\Models\SearchDocument;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Search\SearchDocumentIndexer;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('indexes inner game content (prompts, options, categories) but not correct answers', function () {
    $user = User::factory()->create();

    $set = ContentSet::query()->create([
        'public_id' => 'set-inner-1',
        'uuid' => 'uuid-inner-1',
        'owner_id' => $user->id,
        'type' => GameContentService::SET_TYPE,
        'title' => 'Biology quiz',
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    $item = ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'type' => GameContentService::ITEM_TEST,
        'prompt' => 'Which pigment drives photosynthesis?',
        'answer_payload' => ['category' => 'Botany', 'answer' => 'ForbiddenAnswerToken'],
    ]);

    ContentItemOption::query()->create([
        'item_id' => $item->getKey(),
        'text' => 'Chlorophyll',
        'is_correct' => true,
        'sort_order' => 0,
    ]);

    app(SearchDocumentIndexer::class)->indexModel($set);

    $keywords = (string) SearchDocument::query()
        ->where('searchable_type', 'content_set')
        ->where('searchable_id', $set->getKey())
        ->value('keywords');

    // Prompt, option label, and descriptive category are searchable.
    expect($keywords)
        ->toContain('photosynthesis')
        ->toContain('Chlorophyll')
        ->toContain('Botany')
        // The bare correct answer must not be indexed.
        ->not->toContain('ForbiddenAnswerToken');
});

it('indexes crossword words and clues from the saved item payload', function () {
    $user = User::factory()->create();

    $item = SavedItem::query()->create([
        'uuid' => 'crossword-inner-1',
        'user_id' => $user->id,
        'item_type' => 'crossword',
        'visibility' => SavedItem::VISIBILITY_PUBLIC,
        'status' => SavedItem::STATUS_PUBLISHED,
        'title' => 'Animals crossword',
        'language' => 'uz',
        'payload' => [
            'data' => [
                'grid' => [
                    'words' => [
                        ['word' => 'ELEPHANT', 'clue' => 'Largest land animal'],
                    ],
                ],
                'clues' => [
                    'across' => [
                        ['number' => 1, 'word' => 'TIGER', 'clue' => 'Striped big cat'],
                    ],
                    'down' => [],
                ],
            ],
        ],
        'metadata' => ['topic' => 'Animals'],
    ]);

    app(SearchDocumentIndexer::class)->indexModel($item);

    $document = SearchDocument::query()
        ->where('searchable_type', 'saved_item')
        ->where('searchable_id', $item->getKey())
        ->firstOrFail();

    expect((string) $document->keywords)
        ->toContain('ELEPHANT')
        ->toContain('Largest land animal')
        ->toContain('TIGER')
        ->toContain('Striped big cat');

    // A public material must link to the shared /materials/public route
    // (findForViewer), not the per-type owner route which 404s for non-owners.
    expect((string) $document->url)->toContain('/materials/public/crossword-inner-1');
});

it('links a private material to the owner per-type route', function () {
    $user = User::factory()->create();

    $item = SavedItem::query()->create([
        'uuid' => 'crossword-private-1',
        'user_id' => $user->id,
        'item_type' => 'crossword',
        'visibility' => SavedItem::VISIBILITY_PRIVATE,
        'status' => SavedItem::STATUS_PUBLISHED,
        'title' => 'Private crossword',
        'language' => 'uz',
        'payload' => ['data' => ['grid' => ['words' => []], 'clues' => ['across' => [], 'down' => []]]],
    ]);

    app(SearchDocumentIndexer::class)->indexModel($item);

    $url = (string) SearchDocument::query()
        ->where('searchable_type', 'saved_item')
        ->where('searchable_id', $item->getKey())
        ->value('url');

    expect($url)->toContain('/materials/crossword/crossword-private-1');
});

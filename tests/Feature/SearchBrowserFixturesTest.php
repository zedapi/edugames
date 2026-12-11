<?php

use App\Models\SearchDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

it('renders controller-backed search browser fixtures', function (): void {
    $directory = env('SEARCH_BROWSER_FIXTURE_DIR');
    if (! is_string($directory) || $directory === '') {
        test()->markTestSkipped('Browser fixtures are rendered only for the search browser test.');
    }
    config(['edugames.library.enabled' => true, 'search.blob_reads_enabled' => true]);
    foreach (['games' => 24, 'library' => 24, 'materials' => 1] as $category => $count) {
        foreach (range(1, $count) as $index) {
            SearchDocument::query()->create([
                'document_key' => "browser:{$category}:{$index}", 'searchable_type' => 'tests',
                'category' => $category, 'visibility' => 'public', 'status' => 'active',
                'title' => "Fizika {$category} {$index}", 'search_blob' => "fizika {$category} {$index}",
                'description' => 'Fizika', 'url' => "/uz/{$category}/{$index}", 'weight' => $category === 'library' && $index <= 2 ? 1000 - 100 * $index : 700,
                'image_url' => $category === 'library' ? ($index === 1 ? 'http://localhost/broken.webp' : 'http://localhost/cover.webp?id='.$index) : null,
            ]);
        }
    }
    File::ensureDirectoryExists($directory);
    // The worst thumbnail the service can emit, not a blank canvas: a uniform image
    // compresses to a few hundred bytes and would satisfy the page's byte budget whatever
    // the encoder did. Noise plus the service's own quality ladder lands on its 15,000-byte
    // ceiling, so 19 covers measure the sum budget against the real worst case.
    $cover = imagecreatetruecolor(192, 274);
    for ($x = 0; $x < 192; $x++) {
        for ($y = 0; $y < 274; $y++) {
            imagesetpixel($cover, $x, $y, imagecolorallocate($cover, ($x * 37 + $y * 11) % 256, ($x * 101 + $y * 59) % 256, ($x * 7 + $y * 191) % 256));
        }
    }
    foreach ([70, 55, 40, 25, 10, 0] as $quality) {
        ob_start();
        imagewebp($cover, null, $quality);
        $encoded = ob_get_clean();
        if (strlen((string) $encoded) <= 15000) {
            break;
        }
    }
    imagedestroy($cover);
    expect(strlen((string) $encoded))->toBeLessThanOrEqual(15000);
    File::put($directory.'/cover.webp', (string) $encoded);
    foreach ([
        'all' => '/uz/search?q=fizika',
        'games-1' => '/uz/search?q=fizika&type=games&page=1',
        'games-2' => '/uz/search?q=fizika&type=games&page=2',
        'library-1' => '/uz/search?q=fizika&type=library&page=1',
        'empty' => '/uz/search?q=unfindabletopic',
    ] as $name => $url) {
        File::put($directory.'/'.$name.'.html', $this->get($url)->assertOk()->getContent());
    }
    File::put($directory.'/dropdown.json', $this->getJson('/api/search?q=fizika&layout=flat&limit=8')->assertOk()->getContent());
});

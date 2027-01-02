<?php

use App\Models\MediaAsset;
use App\Models\Plan;
use App\Models\ReadingPassage;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\GamePlayStatsService;
use App\Services\Reading\ReadingPassageService;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ReadingPassageEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
    $this->seed([PlansSeeder::class, EducationSeeder::class]);
    $this->owner = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    Subscription::query()->create([
        'user_id' => $this->owner->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => now(),
        'ends_at' => now()->addMonths((int) $plan->duration_months)->endOfDay(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth()->endOfDay(),
    ]);
    $this->actingAs($this->owner);
});

final class PassageSaveRecorder extends SQLiteGrammar
{
    /** @var list<string> */
    public array $statements = [];

    public int $outermost = 0;

    public function compileSelect(QueryBuilder $query): string
    {
        $this->note((new MySqlGrammar($this->connection))->compileSelect($query));

        return parent::compileSelect($query);
    }

    public function compileUpdate(QueryBuilder $query, array $values): string
    {
        $this->note('update '.$query->from);

        return parent::compileUpdate($query, $values);
    }

    public function compileInsert(QueryBuilder $query, array $values): string
    {
        $this->note('insert '.$query->from);

        return parent::compileInsert($query, $values);
    }

    private function note(string $statement): void
    {
        if ($this->connection->transactionLevel() > $this->outermost) {
            $this->statements[] = $statement;
        }
    }
}

function stalePayload(array $values = []): array
{
    return [
        'title' => 'Kuzgi bog',
        'language' => 'uz',
        'grade_id' => '',
        'body' => "Kuzda bog sarg'ayadi va daraxtlar barglarini to'kadi. Bolalar bog ichida yurib, tushgan barglarni yig'ishadi.",
        'syllable_split' => '0',
        'visibility' => 'public',
        ...$values,
    ];
}

function stalePicture(string $name = 'muqova.png'): UploadedFile
{
    return UploadedFile::fake()->image($name, 640, 480);
}

function staleCdn(array $answer = ['status' => 'ready', 'scan_status' => 'clean'], int $status = 200): object
{
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.fail_open', false);
    config()->set('edugames.media.cdn.base_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    config()->set('edugames.media.cdn.poll_ready_attempts', 0);
    $seen = (object) ['levels' => [], 'requests' => []];
    $outermost = DB::transactionLevel();

    Http::fake(function (Request $request) use ($seen, $outermost, $answer, $status) {
        $seen->levels[] = DB::transactionLevel() - $outermost;
        $seen->requests[] = str_ends_with($request->url(), '/upload') ? 'upload' : $request->method();

        return Http::response(['data' => ['uuid' => (string) Str::uuid(), ...$answer]], $status);
    });

    return $seen;
}

function stalePassage(array $values = []): ReadingPassage
{
    test()->post('/uz/games/speed-reading', stalePayload($values))->assertSessionHasNoErrors();

    return ReadingPassage::query()->latest('id')->firstOrFail();
}

function staleUrl(ReadingPassage $passage, string $path = ''): string
{
    return '/uz/games/speed-reading/'.$passage->public_id.$path;
}

function staleEditor(ReadingPassage $passage): string
{
    return test()->get(staleUrl($passage, '/edit'))->assertOk()->getContent();
}

function stalePageRevision(string $html): string
{
    return Str::betweenFirst($html, '<input type="hidden" name="revision" value="', '"');
}

function staleNotice(string $html): string
{
    return Str::betweenFirst($html, 'data-builder-summary', '</a>');
}

it('refuses a save of a passage changed after its page was opened and keeps what was typed', function (Closure $change): void {
    $passage = stalePassage(['cover_image' => stalePicture()]);
    $opened = stalePageRevision(staleEditor($passage));
    $typed = stalePayload(['revision' => $opened, 'title' => 'Birinchi oynada yozilgan sarlavha', 'syllable_split' => '1', 'remove_cover_image' => '1']);

    $this->put(staleUrl($passage), ReadingPassageEdit::opened($passage, $change()))->assertSessionHasNoErrors();
    $stored = $passage->fresh()->getAttributes();
    $files = Storage::disk('local')->allFiles('reading/covers');

    $this->from(staleUrl($passage, '/edit'))
        ->put(staleUrl($passage), $typed)
        ->assertRedirect(staleUrl($passage, '/edit'))
        ->assertSessionHasErrors(['revision' => __('games.changed.passage')])
        ->assertSessionDoesntHaveErrors('cover_image');

    expect($passage->fresh()->getAttributes())->toBe($stored)
        ->and(Storage::disk('local')->allFiles('reading/covers'))->toBe($files)
        ->and(MediaAsset::withTrashed()->count())->toBe(count($files));

    $html = staleEditor($passage);
    $notice = staleNotice($html);

    expect($html)->toContain('value="Birinchi oynada yozilgan sarlavha"')
        ->and($html)->not->toContain('$store.toasts.push')
        ->and($html)->toMatch('/<form method="POST"[^>]*enctype="multipart\/form-data"[^>]*>(?:\s*<input type="hidden"[^>]*>)+\s*<div\s+data-builder-summary/')
        ->and(stalePageRevision($html))->toBe(ReadingPassageEdit::revision($passage))
        ->and($html)->toContain('data-returned="'.$opened.'"')
        ->and($notice)->toContain('role="alert"')
        ->and($notice)->toContain('href="http://localhost'.staleUrl($passage, '/edit').'" target="_blank"')
        ->and($notice)->not->toContain(e(__('games.changed.picture')));

    foreach ([__('games.changed.passage'), __('games.changed.kept'), __('games.changed.replace', ['button' => __('speed_reading.actions.save')]), __('games.changed.open')] as $line) {
        expect($notice)->toContain(e($line));
    }

    $this->put(staleUrl($passage), [...$typed, 'revision' => stalePageRevision($html)])->assertSessionHasNoErrors();

    expect($passage->fresh()->only(['title', 'body', 'syllable_split', 'visibility', 'cover_media_id']))->toBe([
        'title' => 'Birinchi oynada yozilgan sarlavha',
        'body' => $typed['body'],
        'syllable_split' => true,
        'visibility' => 'public',
        'cover_media_id' => null,
    ]);
})->with([
    'text rewritten' => [fn (): array => stalePayload(['body' => stalePayload()['body'].' Yangi gap qoshildi.'])],
    'renamed' => [fn (): array => stalePayload(['title' => 'Boshqa sarlavha'])],
    'made private' => [fn (): array => stalePayload(['visibility' => 'private'])],
    'cover replaced' => [fn (): array => stalePayload(['cover_image' => stalePicture('boshqa.png')])],
    'cover removed' => [fn (): array => stalePayload(['remove_cover_image' => '1'])],
]);

it('stores and deletes no cover on a refused save and says the picture must be chosen again', function (): void {
    $passage = stalePassage(['cover_image' => stalePicture()]);
    $opened = ReadingPassageEdit::revision($passage);
    $this->put(staleUrl($passage), ReadingPassageEdit::opened($passage, stalePayload(['title' => 'Boshqa sarlavha'])))->assertSessionHasNoErrors();
    $stored = $passage->fresh()->getAttributes();
    $assets = MediaAsset::withTrashed()->pluck('path')->all();
    $created = 0;
    MediaAsset::creating(function () use (&$created): void {
        $created++;
    });

    $this->from(staleUrl($passage, '/edit'))
        ->put(staleUrl($passage), stalePayload(['revision' => $opened, 'cover_image' => stalePicture('yangi.png')]))
        ->assertSessionHasErrors(['revision', 'cover_image']);

    expect($created)->toBe(0)
        ->and($passage->fresh()->getAttributes())->toBe($stored)
        ->and(MediaAsset::withTrashed()->pluck('path')->all())->toBe($assets)
        ->and(Storage::disk('local')->allFiles('reading/covers'))->toBe($assets);

    $html = staleEditor($passage);

    expect(staleNotice($html))->toContain(e(__('games.changed.picture')));

    $this->put(staleUrl($passage), stalePayload(['revision' => stalePageRevision($html)]))->assertSessionHasNoErrors();

    expect($passage->fresh()->cover_media_id)->toBe($passage->cover_media_id);
});

it('returns the remove-cover choice the way the next save will read it', function (array $sent, bool $ticked): void {
    $passage = stalePassage(['cover_image' => stalePicture()]);

    $this->from(staleUrl($passage, '/edit'))
        ->put(staleUrl($passage), stalePayload(['title' => 'Yangi', ...$sent]))
        ->assertSessionHasErrors();

    $box = Str::match('/<input type="checkbox" name="remove_cover_image"[^>]*>/', staleEditor($passage));

    expect(str_contains($box, 'checked'))->toBe($ticked);
})->with([
    'refused, ticked' => [['remove_cover_image' => '1'], true],
    'refused, not ticked' => [[], false],
    'invalid title, ticked' => [['title' => '', 'remove_cover_image' => '1'], true],
]);

it('shows the stored cover under an address of its own after another save replaced it', function (): void {
    $passage = stalePassage(['cover_image' => stalePicture()]);
    $address = fn (): string => Str::match('#src="([^"]*/cover-image[^"]*)"#', staleEditor($passage));
    $first = $address();

    $this->put(staleUrl($passage), ReadingPassageEdit::opened($passage, stalePayload(['cover_image' => stalePicture('boshqa.png')])))->assertSessionHasNoErrors();

    expect($first)->toStartWith(staleUrl($passage, '/cover-image'))
        ->and($address())->toStartWith(staleUrl($passage, '/cover-image'))
        ->and($address())->not->toBe($first);

    $this->get($address())->assertOk();
});

it('saves from a fresh page and leaves the fingerprint alone when nothing was changed', function (): void {
    $passage = stalePassage(['grade_id' => DB::table('education_grades')->where('number', 3)->value('id'), 'syllable_split' => '1']);
    $html = staleEditor($passage);
    $opened = stalePageRevision($html);

    expect($opened)->toMatch('/^[a-f0-9]{64}$/')
        ->and($html)->toContain('<input type="hidden" name="revision" value="'.$opened.'" autocomplete="off">')
        ->and($html)->toMatch('/<form method="POST"[^>]*enctype="multipart\/form-data"[^>]* autocomplete="off">/')
        ->and($html)->not->toContain('data-builder-summary');

    $this->put(staleUrl($passage), stalePayload(['revision' => $opened, 'grade_id' => $passage->grade_id, 'syllable_split' => '1']))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status');

    expect(stalePageRevision(staleEditor($passage)))->toBe($opened);
});

it('refuses a save without a usable fingerprint and offers a fresh one', function (array $sent): void {
    $passage = stalePassage();
    $stored = $passage->fresh()->getAttributes();

    $this->from(staleUrl($passage, '/edit'))
        ->put(staleUrl($passage), stalePayload(['title' => 'Yangi sarlavha', ...$sent]))
        ->assertRedirect(staleUrl($passage, '/edit'))
        ->assertSessionHasErrors('revision');

    $html = staleEditor($passage);

    expect($passage->fresh()->getAttributes())->toBe($stored)
        ->and(staleNotice($html))->toContain(e(__('games.changed.passage')))
        ->and(stalePageRevision($html))->toBe(ReadingPassageEdit::revision($passage));

    $this->putJson(staleUrl($passage), stalePayload($sent))->assertUnprocessable()->assertJsonValidationErrorFor('revision');
})->with([
    'absent' => [[]],
    'empty' => [['revision' => '']],
    'another' => [['revision' => str_repeat('a', 64)]],
    'a list' => [['revision' => ['x', ['y']]]],
    'oversized' => [['revision' => str_repeat('a', 200000)]],
]);

it('keeps the fingerprint the page was opened with after another refusal', function (Closure $sent, bool $keeps): void {
    $passage = stalePassage();
    $opened = ReadingPassageEdit::revision($passage);

    $this->from(staleUrl($passage, '/edit'))
        ->put(staleUrl($passage), stalePayload([...$sent($opened), 'title' => '']))
        ->assertSessionHasErrors('title')
        ->assertSessionDoesntHaveErrors('revision');

    DB::table('reading_passages')->update(['visibility' => 'private']);
    $html = staleEditor($passage);

    expect($html)->toContain('$store.toasts.push')
        ->and($html)->not->toContain('data-builder-summary')
        ->and(stalePageRevision($html))->toBe($keeps ? $opened : '')
        ->and($html)->toContain('data-returned="'.($keeps ? $opened : '').'"');

    $this->put(staleUrl($passage), stalePayload(['revision' => stalePageRevision($html)]))->assertSessionHasErrors('revision');

    expect($passage->fresh()->visibility)->toBe('private');
})->with([
    'sent' => [fn (string $opened): array => ['revision' => $opened], true],
    'absent' => [fn (string $opened): array => [], false],
    'a list' => [fn (string $opened): array => ['revision' => ['x']], false],
]);

it('gives a passage one fingerprint however it was loaded', function (): void {
    $passage = stalePassage(['grade_id' => DB::table('education_grades')->where('number', 3)->value('id'), 'syllable_split' => '1', 'cover_image' => stalePicture()]);
    $texts = $passage->fresh();
    $texts->setRawAttributes(array_map(fn (mixed $value): mixed => is_int($value) ? (string) $value : $value, $texts->getAttributes()), true);
    $passages = app(ReadingPassageService::class);

    expect($passages->revision($texts))->toBe($passages->revision($passage))
        ->and($passages->revision($passage->fresh(['coverMedia', 'grade'])))->toBe($passages->revision($passage));
});

it('sees every edited value of a passage in its fingerprint', function (array $values): void {
    $passage = stalePassage();
    $opened = ReadingPassageEdit::revision($passage);
    MediaAsset::query()->forceCreate(['id' => 7, 'disk' => 'local', 'path' => 'a.webp', 'original_name' => 'a.webp', 'mime_type' => 'image/webp', 'size_bytes' => 3, 'kind' => ReadingPassageService::COVER_IMAGE_KIND]);

    DB::table('reading_passages')->where('id', $passage->getKey())->update($values);

    expect(ReadingPassageEdit::revision($passage))->not->toBe($opened);
})->with([
    'title' => [['title' => 'X']],
    'body' => [['body' => 'X']],
    'language' => [['language' => 'ru']],
    'grade' => [['grade_id' => 7]],
    'grade label' => [['grade_label' => 'Tayyorlov']],
    'syllable split' => [['syllable_split' => true]],
    'visibility' => [['visibility' => 'private']],
    'cover' => [['cover_media_id' => 7]],
]);

it('leaves the fingerprint of a passage alone when nothing edited changed', function (): void {
    $passage = stalePassage();
    $opened = ReadingPassageEdit::revision($passage);

    DB::table('reading_passages')->where('id', $passage->getKey())->update(['updated_at' => now()->addHour(), 'word_count' => 999, 'source' => 'ai']);
    app(GamePlayStatsService::class)->tryRecordDemoPlay($passage->public_id, 'speed-reading', DailyAnalyticsService::CONTEXT_READING_PASSAGE, null, 'reader');
    app(ReadingPassageService::class)->storeProbe($passage, $this->owner, [
        'marks' => [], 'words_read' => 5, 'errors_count' => 0, 'correct_count' => 5, 'elapsed_seconds' => 10, 'wcpm' => 30, 'accuracy' => 100,
    ], now()->getTimestamp());

    expect(ReadingPassageEdit::revision($passage))->toBe($opened);
});

it('uploads a new cover before it locks the passage and locks the row before anything else', function (): void {
    $passage = stalePassage(['cover_image' => stalePicture()]);
    $data = ReadingPassageEdit::opened($passage, stalePayload(['cover_image' => stalePicture('yangi.png')]));
    $cdn = staleCdn();
    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();
    $recorder = new PassageSaveRecorder($connection);
    $recorder->outermost = $connection->transactionLevel();
    $connection->setQueryGrammar($recorder);

    try {
        app(ReadingPassageService::class)->update($passage, $this->owner, $data);
    } finally {
        $connection->setQueryGrammar($grammar);
    }

    expect($cdn->requests)->toBe(['upload'])
        ->and($cdn->levels)->toBe([0])
        ->and($recorder->statements[0])->toBe('select * from `reading_passages` where `reading_passages`.`id` = ? and `reading_passages`.`deleted_at` is null limit 1 for update')
        ->and($recorder->statements)->toContain('update reading_passages')
        ->and($recorder->statements)->not->toContain('insert media_assets')
        ->and(MediaAsset::withTrashed()->orderBy('id')->pluck('id')->all())->toBe([$passage->fresh()->cover_media_id])
        ->and($passage->fresh()->coverMedia?->disk)->toBe('cdn')
        ->and(Storage::disk('local')->allFiles('reading/covers'))->toBe([]);
});

it('uploads nothing for an old tab', function (): void {
    $passage = stalePassage();
    $opened = ReadingPassageEdit::revision($passage);
    DB::table('reading_passages')->update(['title' => 'Boshqa sarlavha']);
    $cdn = staleCdn();

    $payload = fn (): array => stalePayload(['revision' => $opened, 'cover_image' => stalePicture()]);

    $this->put(staleUrl($passage), $payload())->assertSessionHasErrors(['revision', 'cover_image']);
    expect(fn () => app(ReadingPassageService::class)->update($passage, $this->owner, $payload()))->toThrow(ValidationException::class);

    expect($cdn->requests)->toBe([])
        ->and(MediaAsset::withTrashed()->count())->toBe(0);
});

it('leaves no new cover behind when the passage changes while the cover travels', function (array $change, bool $missing): void {
    $passage = stalePassage(['cover_image' => stalePicture()]);
    $payload = ReadingPassageEdit::opened($passage, stalePayload(['title' => 'Birinchi oyna', 'cover_image' => stalePicture('yangi.png')]));
    $old = $passage->coverMedia;
    $uploaded = [];
    MediaAsset::created(function (MediaAsset $asset) use ($passage, $change, &$uploaded): void {
        $uploaded[] = Storage::disk('local')->exists($asset->path);
        DB::table('reading_passages')->where('id', $passage->getKey())->update($change);
    });

    $response = $this->put(staleUrl($passage), $payload);
    $missing
        ? $response->assertNotFound()
        : $response->assertSessionHasErrors(['revision' => __('games.changed.passage'), 'cover_image' => __('games.changed.picture')]);

    expect($uploaded)->toBe([true])
        ->and(DB::table('reading_passages')->first(['title', 'cover_media_id']))->toEqual((object) ['title' => $change['title'], 'cover_media_id' => $old->getKey()])
        ->and(MediaAsset::withTrashed()->orderBy('id')->pluck('id')->all())->toBe([$old->getKey()])
        ->and(Storage::disk('local')->allFiles('reading/covers'))->toBe([$old->path]);
})->with([
    'saved by another tab' => [['title' => 'Ikkinchi oyna'], false],
    'deleted' => [['title' => 'Kuzgi bog', 'deleted_at' => '2027-01-02 00:00:00'], true],
]);

it('keeps the old cover and the first reason when the save fails after the upload', function (bool $clearingFails): void {
    $passage = stalePassage(['cover_image' => stalePicture()]);
    $stored = $passage->fresh()->getAttributes();
    $old = $passage->coverMedia;
    $data = ReadingPassageEdit::opened($passage, stalePayload(['title' => 'Yangi sarlavha', 'cover_image' => stalePicture('yangi.png')]));
    $written = null;
    $cleared = [];
    ReadingPassage::saved(function (ReadingPassage $saved) use (&$written): void {
        $written = (int) $saved->cover_media_id;

        throw new RuntimeException('refused');
    });
    MediaAsset::forceDeleting(function (MediaAsset $asset) use ($clearingFails, &$cleared): void {
        $cleared[] = (int) $asset->getKey();

        if ($clearingFails) {
            throw new RuntimeException('clearing failed');
        }
    });

    expect(fn () => app(ReadingPassageService::class)->update($passage, $this->owner, $data))->toThrow(RuntimeException::class, 'refused');

    expect($written)->toBeGreaterThan((int) $old->getKey())
        ->and($cleared)->toBe([$written])
        ->and($passage->fresh()->getAttributes())->toBe($stored)
        ->and(Storage::disk('local')->exists($old->path))->toBeTrue()
        ->and(MediaAsset::withTrashed()->orderBy('id')->pluck('id')->all())->toBe($clearingFails ? [$old->getKey(), $written] : [$old->getKey()])
        ->and(Storage::disk('local')->allFiles('reading/covers'))->toHaveCount($clearingFails ? 2 : 1);
})->with(['cleared' => false, 'clearing fails too' => true]);

it('answers a cover the service refuses or cannot take and writes nothing', function (array $answer, int $status, string $message): void {
    $passage = stalePassage(['cover_image' => stalePicture()]);
    $stored = $passage->fresh()->getAttributes();
    staleCdn($answer, $status);

    $this->from(staleUrl($passage, '/edit'))
        ->put(staleUrl($passage), ReadingPassageEdit::opened($passage, stalePayload(['title' => 'Yangi sarlavha', 'cover_image' => stalePicture('yangi.png')])))
        ->assertRedirect(staleUrl($passage, '/edit'))
        ->assertSessionHasErrors('cover_image')
        ->assertSessionDoesntHaveErrors('revision');

    expect(session('errors')->first('cover_image'))->toContain(__($message))
        ->and($passage->fresh()->getAttributes())->toBe($stored)
        ->and(Storage::disk('local')->exists($passage->coverMedia->path))->toBeTrue();
})->with([
    'undecodable' => [['status' => 'failed', 'unavailable_reason' => 'undecodable'], 200, 'uploads.image_encode_failed'],
    'out of reach' => [[], 503, 'uploads.image_unavailable'],
]);

it('compares and writes the row as it is stored now, not as the request loaded it', function (): void {
    $refused = stalePassage(['cover_image' => stalePicture()]);
    $saved = $refused->fresh('coverMedia');
    $opened = ReadingPassageEdit::revision($refused);
    $passages = app(ReadingPassageService::class);
    $passages->update($refused->fresh(), $this->owner, stalePayload(['revision' => $opened, 'visibility' => 'private', 'cover_image' => stalePicture('boshqa.png')]));

    expect(fn () => $passages->update($refused, $this->owner, stalePayload(['revision' => $opened])))->toThrow(ValidationException::class);

    $passages->update($saved, $this->owner, ReadingPassageEdit::opened($saved, stalePayload(['remove_cover_image' => '1'])));

    expect($saved->fresh()->only(['visibility', 'cover_media_id']))->toBe(['visibility' => 'public', 'cover_media_id' => null])
        ->and(MediaAsset::withTrashed()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles('reading/covers'))->toBe([]);
});

it('answers a save of a passage deleted meanwhile as it answers a missing one', function (): void {
    $passage = stalePassage();
    $payload = ReadingPassageEdit::opened($passage, stalePayload(['title' => 'Yangi sarlavha']));
    $deleted = false;
    DB::listen(function ($query) use ($passage, &$deleted): void {
        if (! $deleted && str_contains($query->sql, 'from "reading_passages" where "public_id"')) {
            $deleted = true;
            DB::table('reading_passages')->where('id', $passage->getKey())->update(['deleted_at' => now()]);
        }
    });

    $this->put(staleUrl($passage), $payload)->assertNotFound();

    expect($deleted)->toBeTrue()
        ->and(DB::table('reading_passages')->value('title'))->toBe('Kuzgi bog');
    $this->put(staleUrl($passage), $payload)->assertNotFound();
});

it('says in plain words that the text changed and the picture must be chosen again', function (string $locale, string $passageLine, string $pictureLine): void {
    $passage = stalePassage();
    $url = '/'.$locale.'/games/speed-reading/'.$passage->public_id;

    $this->from($url.'/edit')
        ->put($url, stalePayload(['revision' => 'eski', 'cover_image' => stalePicture()]))
        ->assertRedirect($url.'/edit')
        ->assertSessionHasErrors(['revision' => $passageLine, 'cover_image' => $pictureLine]);

    $notice = staleNotice($this->get($url.'/edit')->assertOk()->getContent());

    expect($notice)->toContain(e($passageLine))->toContain(e($pictureLine));
})->with([
    'uz' => ['uz', "Bu sahifa ochilgandan keyin matn o'zgartirilgan.", 'Siz tanlagan rasm saqlanmadi va bu sahifada ham qolmadi. Saqlashdan oldin uni qaytadan tanlang.'],
    'ru' => ['ru', 'Текст изменился после того, как была открыта эта страница.', 'Выбранная вами картинка не сохранилась, и на этой странице её больше нет. Выберите её ещё раз перед сохранением.'],
]);

it('asks for no fingerprint when a passage is created', function (): void {
    $html = $this->get('/uz/games/speed-reading/create')->assertOk()->getContent();
    $form = Str::match('/<form method="POST"[^>]*enctype="multipart\/form-data"[^>]*>/', $html);

    expect($form)->toContain('holdRepeatedSubmit')
        ->and($form)->not->toContain('autocomplete')
        ->and($html)->not->toContain('name="revision"')
        ->and($html)->not->toContain('data-builder-summary');

    $this->post('/uz/games/speed-reading', stalePayload(['revision' => ['x']]))->assertSessionHasNoErrors();
    $this->from('/uz/games/speed-reading/create')->post('/uz/games/speed-reading', stalePayload(['title' => '']))->assertSessionHasErrors('title');

    expect(ReadingPassage::query()->count())->toBe(1)
        ->and($this->get('/uz/games/speed-reading/create')->assertOk()->getContent())->toContain('$store.toasts.push')->not->toContain('name="revision"');
});

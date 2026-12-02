<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->originalStorage = storage_path();
    $this->storage = sys_get_temp_dir().'/ledger-prune-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->storage.'/logs');
    app()->useStoragePath($this->storage);

    $this->travelTo(Carbon::parse('2026-11-20 12:00:00'));
});

afterEach(function (): void {
    app()->useStoragePath($this->originalStorage);
    File::deleteDirectory($this->storage);
});

function avatarLedger(string $name, Carbon $modifiedAt): string
{
    $path = storage_path('logs/'.$name);
    file_put_contents($path, "profile_id\tuser_id\tmedia_asset_id\tcdn_uuid\toutcome\tsource_picture\n");
    touch($path, $modifiedAt->getTimestamp());

    return $path;
}

function ledgerName(Carbon $at, string $suffix = ''): string
{
    return 'avatar-cleanup-'.$at->format('Ymd-His').$suffix.'.tsv';
}

it('deletes only cleanup ledgers whose run stamp and file are both older than 30 days', function (): void {
    $old = now()->subDays(31);
    $young = now()->subDays(29);

    $expiredApply = avatarLedger(ledgerName($old), $old);
    $expiredReport = avatarLedger(ledgerName($old, '-report'), $old);
    $youngLedger = avatarLedger(ledgerName($young), $young);
    $oldStampFreshFile = avatarLedger(ledgerName($old->copy()->subMinute()), $young);
    $freshStampOldFile = avatarLedger(ledgerName($young->copy()->subMinute()), $old);
    $others = [
        avatarLedger('laravel.log', $old),
        avatarLedger(ledgerName($old).'.bak', $old),
        avatarLedger('copy-'.ledgerName($old), $old),
        avatarLedger('avatar-cleanup-latest.tsv', $old),
        avatarLedger(str_replace('.tsv', '.csv', ledgerName($old)), $old),
    ];
    File::ensureDirectoryExists(storage_path('logs/'.ledgerName($old->copy()->subHour())));

    $this->artisan('avatars:prune-cleanup-ledgers', ['--apply' => true])
        ->expectsOutputToContain('removed=2')
        ->assertSuccessful();

    expect(file_exists($expiredApply))->toBeFalse()
        ->and(file_exists($expiredReport))->toBeFalse();

    foreach ([$youngLedger, $oldStampFreshFile, $freshStampOldFile, ...$others] as $kept) {
        expect(file_exists($kept))->toBeTrue(basename($kept));
    }

    expect(is_dir(storage_path('logs/'.ledgerName($old->copy()->subHour()))))->toBeTrue();
});

it('only reports without --apply', function (): void {
    $old = now()->subDays(40);
    $ledger = avatarLedger(ledgerName($old), $old);

    $this->artisan('avatars:prune-cleanup-ledgers')
        ->expectsOutputToContain('files=1')
        ->assertSuccessful();

    expect(file_exists($ledger))->toBeTrue();
});

it('keeps a fresh ledger until 30 days have passed and then deletes it', function (): void {
    $ledger = avatarLedger(ledgerName(now()), now());

    $this->travel(29)->days();
    $this->artisan('avatars:prune-cleanup-ledgers', ['--apply' => true])->assertSuccessful();

    expect(file_exists($ledger))->toBeTrue();

    $this->travel(2)->days();
    $this->artisan('avatars:prune-cleanup-ledgers', ['--apply' => true])->assertSuccessful();

    expect(file_exists($ledger))->toBeFalse();
});

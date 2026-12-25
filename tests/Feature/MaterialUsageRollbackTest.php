<?php

use App\Enums\SubscriptionStatus;
use App\Models\FeatureCredit;
use App\Models\FeatureUsage;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Materials\MaterialUsageService;
use Database\Seeders\PlansSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    $this->user = User::factory()->create();
    Subscription::query()->create([
        'user_id' => $this->user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->firstOrFail()->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);
    $this->usage = app(MaterialUsageService::class);
});

function changeUsageAfterFirstRead(array $columns): void
{
    $done = false;

    DB::listen(function (QueryExecuted $query) use (&$done, $columns): void {
        if ($done || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, 'from "feature_usages"')) {
            return;
        }

        $done = true;
        FeatureUsage::query()->update($columns);
    });
}

it('gives a used worksheet back once when another request has just given it back', function (): void {
    $this->usage->consume($this->user, 'worksheet');
    changeUsageAfterFirstRead(['used_count' => 0]);

    expect($this->usage->rollback($this->user, 'worksheet'))->toBeFalse()
        ->and((int) FeatureUsage::query()->value('used_count'))->toBe(0);
});

it('gives a spent credit back once when another request has just given it back', function (): void {
    $this->usage->consume($this->user, 'worksheet');
    FeatureUsage::query()->update(['used_count' => 100, 'credits_used' => 1]);
    FeatureCredit::query()->create([
        'user_id' => $this->user->getKey(),
        'feature_key' => 'worksheet',
        'credits' => 5,
        'consumed' => 3,
    ]);
    changeUsageAfterFirstRead(['credits_used' => 0]);

    expect($this->usage->rollback($this->user, 'worksheet'))->toBeTrue()
        ->and((int) FeatureCredit::query()->value('consumed'))->toBe(3)
        ->and((int) FeatureUsage::query()->value('credits_used'))->toBe(0)
        ->and((int) FeatureUsage::query()->value('used_count'))->toBe(99);
});

it('locks the allowance row before it decides what to give back', function (): void {
    $this->usage->consume($this->user, 'worksheet');
    $connection = DB::connection();
    $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value): string
        {
            return $value === true ? '/* for update */' : '';
        }
    });
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        if (str_contains($query->sql, 'feature_usages')) {
            $statements[] = str_starts_with($query->sql, 'update') ? 'update' : (str_contains($query->sql, '/* for update */') ? 'lock' : 'read');
        }
    });

    expect($this->usage->rollback($this->user, 'worksheet'))->toBeTrue()
        ->and($statements)->toBe(['read', 'lock', 'update']);
});

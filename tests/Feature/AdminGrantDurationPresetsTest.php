<?php

use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\RelationManagers\SubscriptionsRelationManager;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Services\Billing\SubscriptionLifecycleMailService;
use Carbon\CarbonImmutable;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Text;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();

    $this->admin = User::factory()->create();
    $this->admin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($this->admin, 'admin');
    $this->actingAs($this->admin);
});

function durationPresetGrantForms(): array
{
    return [
        'the user page action' => [function (): array {
            $target = User::factory()->create();

            return [
                Livewire::test(ViewUser::class, ['record' => $target->getKey()])->mountAction('grant_subscription'),
                'mountedActions.0.data.',
                '',
            ];
        }],
        'the users table action' => [function (): array {
            $target = User::factory()->create();

            return [
                Livewire::test(ListUsers::class)->mountAction(TestAction::make('grant_subscription')->table($target)),
                'mountedActions.0.data.',
                '',
            ];
        }],
        'the subscriptions relation manager' => [function (): array {
            $target = User::factory()->create();

            return [
                Livewire::test(SubscriptionsRelationManager::class, ['ownerRecord' => $target, 'pageClass' => ViewUser::class])
                    ->mountAction(TestAction::make('create')->table()),
                'mountedActions.0.data.',
                '',
            ];
        }],
        'the create user page' => [function (): array {
            return [
                Livewire::test(CreateUser::class)->fillForm(['subscription_enabled' => true]),
                'data.subscription_',
                'subscription_',
            ];
        }],
    ];
}

function durationPresetStateAt(Testable $form, string $path, string $field): ?CarbonImmutable
{
    $value = $form->get($path.$field);

    return filled($value) ? CarbonImmutable::parse($value) : null;
}

function durationPresetHelperText(DateTimePicker $field): ?string
{
    $text = $field->getChildSchema($field::BELOW_CONTENT_SCHEMA_KEY)?->getComponents()[0] ?? null;

    return $text instanceof Text ? (string) $text->getContent() : null;
}

function durationPresetUserPageForm(): Testable
{
    $target = User::factory()->create();

    return Livewire::test(ViewUser::class, ['record' => $target->getKey()])->mountAction('grant_subscription');
}

it('fills the start with now and the end with the chosen months on every grant form', function (Closure $open): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-18 20:11:37'));

    [$form, $path, $prefix] = $open();

    $this->travelTo(CarbonImmutable::parse('2026-10-18 20:15:12'));

    $form->assertFormFieldVisible($prefix.'duration_preset_months')
        ->fillForm([$prefix.'duration_preset_months' => 3]);

    expect(durationPresetStateAt($form, $path, 'starts_at')?->format('Y-m-d H:i:s'))->toBe('2026-10-18 20:15:00')
        ->and(durationPresetStateAt($form, $path, 'ends_at')?->format('Y-m-d H:i:s'))->toBe('2027-01-18 20:15:00');
})->with(durationPresetGrantForms());

it('ends on the last day of the month when the start day does not exist there', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 10:00:00'));

    $form = durationPresetUserPageForm()->fillForm(['duration_preset_months' => 3]);

    expect(durationPresetStateAt($form, 'mountedActions.0.data.', 'ends_at')?->format('Y-m-d H:i:s'))->toBe('2027-02-28 10:00:00');
});

it('keeps the chosen months when the plan changes afterwards', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-18 20:11:00'));
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();

    $form = durationPresetUserPageForm()
        ->fillForm(['duration_preset_months' => 6])
        ->fillForm(['plan_id' => $plus->getKey()]);

    expect(durationPresetStateAt($form, 'mountedActions.0.data.', 'ends_at')?->format('Y-m-d H:i:s'))->toBe('2027-04-18 20:11:00');
});

it('moves the end with a new start while no plan is chosen', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-18 20:11:00'));

    $form = durationPresetUserPageForm()
        ->fillForm(['duration_preset_months' => 6])
        ->fillForm(['starts_at' => '2026-08-31 09:00']);

    expect($form->get('mountedActions.0.data.plan_id'))->toBeNull()
        ->and(durationPresetStateAt($form, 'mountedActions.0.data.', 'ends_at')?->format('Y-m-d H:i:s'))->toBe('2027-02-28 09:00:00');
});

it('leaves the end alone when the start is cleared after a duration was chosen', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-18 20:11:00'));

    $form = durationPresetUserPageForm()->fillForm(['duration_preset_months' => 6]);

    $this->travelTo(CarbonImmutable::parse('2026-10-25 08:30:00'));
    $form->fillForm(['starts_at' => null]);

    expect(durationPresetStateAt($form, 'mountedActions.0.data.', 'ends_at')?->format('Y-m-d H:i:s'))->toBe('2027-04-18 20:11:00');

    $form->fillForm(['plan_id' => Plan::query()->where('code', 'plus')->value('id')]);

    expect($form->get('mountedActions.0.data.duration_preset_months'))->toEqual(6)
        ->and(durationPresetStateAt($form, 'mountedActions.0.data.', 'ends_at')?->format('Y-m-d H:i:s'))->toBe('2027-04-18 20:11:00');
});

it('applies a duration clicked straight after typing an end in the same request on every grant form', function (bool $durationFirst, Closure $open): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-18 20:11:00'));

    [$form, $path] = $open();

    $this->travelTo(CarbonImmutable::parse('2026-10-18 20:16:00'));
    $updates = [$path.'ends_at' => '2027-02-01 12:00', $path.'duration_preset_months' => 12];
    $form->update(updates: $durationFirst ? array_reverse($updates, true) : $updates);

    expect($form->get($path.'duration_preset_months'))->toEqual(12)
        ->and(durationPresetStateAt($form, $path, 'starts_at')?->format('Y-m-d H:i:s'))->toBe('2026-10-18 20:16:00')
        ->and(durationPresetStateAt($form, $path, 'ends_at')?->format('Y-m-d H:i:s'))->toBe('2027-10-18 20:16:00');
})->with(['end sent first' => [false], 'duration sent first' => [true]])->with(durationPresetGrantForms());

it('keeps a duration clicked together with a plan pick in the same request', function (bool $planFirst): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-18 20:11:00'));
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();

    $form = durationPresetUserPageForm();

    $this->travelTo(CarbonImmutable::parse('2026-10-18 20:16:00'));
    $updates = ['mountedActions.0.data.duration_preset_months' => 6, 'mountedActions.0.data.plan_id' => $plus->getKey()];
    $form->update(updates: $planFirst ? array_reverse($updates, true) : $updates);

    expect($form->get('mountedActions.0.data.duration_preset_months'))->toEqual(6)
        ->and(durationPresetStateAt($form, 'mountedActions.0.data.', 'starts_at')?->format('Y-m-d H:i:s'))->toBe('2026-10-18 20:16:00')
        ->and(durationPresetStateAt($form, 'mountedActions.0.data.', 'ends_at')?->format('Y-m-d H:i:s'))->toBe('2027-04-18 20:16:00');
})->with(['duration sent first' => [false], 'plan sent first' => [true]]);

it('lets a typed end and a plan pick in the same request drop the duration and apply the plan default', function (bool $planFirst): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-18 20:11:00'));
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();

    $form = durationPresetUserPageForm()->fillForm(['duration_preset_months' => 3]);

    $updates = ['mountedActions.0.data.ends_at' => '2027-02-01 12:00', 'mountedActions.0.data.plan_id' => $premium->getKey()];
    $form->update(updates: $planFirst ? array_reverse($updates, true) : $updates);

    expect($form->get('mountedActions.0.data.duration_preset_months'))->toBeNull()
        ->and(durationPresetStateAt($form, 'mountedActions.0.data.', 'ends_at')?->format('Y-m-d H:i:s'))->toBe('2027-01-16 20:11:00');
})->with(['end sent first' => [false], 'plan sent first' => [true]]);

it('leaves both dates alone when the duration choice is emptied', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-18 20:11:00'));

    $form = durationPresetUserPageForm()->fillForm(['duration_preset_months' => 3]);

    $this->travelTo(CarbonImmutable::parse('2026-10-19 07:45:00'));
    $form->fillForm(['duration_preset_months' => null]);

    expect(durationPresetStateAt($form, 'mountedActions.0.data.', 'starts_at')?->format('Y-m-d H:i:s'))->toBe('2026-10-18 20:11:00')
        ->and(durationPresetStateAt($form, 'mountedActions.0.data.', 'ends_at')?->format('Y-m-d H:i:s'))->toBe('2027-01-18 20:11:00');
});

it('labels the five durations in English and Uzbek', function (string $locale, array $labels): void {
    app()->setLocale($locale);

    durationPresetUserPageForm()
        ->assertFormFieldExists('duration_preset_months', fn (ToggleButtons $field): bool => $field->getLabel() === $labels['label']
            && $field->getOptions() === $labels['options']);
})->with([
    'en' => ['en', ['label' => 'Duration', 'options' => [1 => '1 month', 3 => '3 months', 6 => '6 months', 12 => '12 months', 24 => '24 months']]],
    'uz' => ['uz', ['label' => 'Muddat', 'options' => [1 => '1 oy', 3 => '3 oy', 6 => '6 oy', 12 => '12 oy', 24 => '24 oy']]],
]);

it('keeps a hand-edited end, clears the chosen months, and lets the plan default apply again', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-18 20:11:00'));
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();

    $form = durationPresetUserPageForm()
        ->fillForm(['duration_preset_months' => 3])
        ->fillForm(['ends_at' => '2027-02-01 12:00']);

    expect($form->get('mountedActions.0.data.duration_preset_months'))->toBeNull()
        ->and(durationPresetStateAt($form, 'mountedActions.0.data.', 'ends_at')?->format('Y-m-d H:i:s'))->toBe('2027-02-01 12:00:00');

    $form->fillForm(['plan_id' => $plus->getKey()]);

    expect(durationPresetStateAt($form, 'mountedActions.0.data.', 'ends_at')?->format('Y-m-d H:i:s'))->toBe('2026-11-17 20:11:00');
});

it('stores the chosen period and never passes the preset to the service or the user model', function (Closure $open): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-18 20:11:00'));
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();

    $recorder = new class(app(AdminAuditLogService::class), app(SubscriptionLifecycleMailService::class)) extends AdminSubscriptionManagementService
    {
        public array $received = [];

        public function createForUser(User $user, array $data): Subscription
        {
            $this->received[] = $data;

            return parent::createForUser($user, $data);
        }
    };
    app()->instance(AdminSubscriptionManagementService::class, $recorder);

    $discarded = [];
    Model::preventSilentlyDiscardingAttributes();
    Model::handleDiscardedAttributeViolationUsing(function (Model $model, array $keys) use (&$discarded): void {
        array_push($discarded, ...$keys);
    });

    try {
        $target = $open($plus);
    } finally {
        Model::preventSilentlyDiscardingAttributes(false);
        Model::handleDiscardedAttributeViolationUsing(null);
    }

    $subscription = Subscription::query()->where('user_id', $target->getKey())->sole();

    expect($discarded)->not->toContain('duration_preset_months')
        ->and($discarded)->not->toContain('subscription_duration_preset_months')
        ->and($recorder->received)->toHaveCount(1)
        ->and($recorder->received[0])->not->toHaveKey('duration_preset_months')
        ->and(CarbonImmutable::instance($subscription->current_period_starts_at)->equalTo(CarbonImmutable::parse('2026-10-18 20:11:00')))->toBeTrue()
        ->and(CarbonImmutable::instance($subscription->current_period_ends_at)->equalTo(CarbonImmutable::parse('2027-10-18 20:11:00')))->toBeTrue();
})->with([
    'the user page action' => [function (Plan $plan): User {
        $target = User::factory()->create();

        Livewire::test(ViewUser::class, ['record' => $target->getKey()])
            ->mountAction('grant_subscription')
            ->fillForm(['plan_id' => $plan->getKey(), 'status' => SubscriptionStatus::Active->value])
            ->fillForm(['duration_preset_months' => 12])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        return $target;
    }],
    'the create user page' => [function (Plan $plan): User {
        publishLegalArchive();

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Preset Teacher',
                'username' => 'preset_teacher',
                'email' => 'preset-teacher@example.test',
                'password' => 'secret123',
                'roles' => Role::query()->where('name', config('admin.roles.user'))->value('id'),
                'subscription_enabled' => true,
            ])
            ->fillForm(['subscription_plan_id' => $plan->getKey(), 'subscription_status' => SubscriptionStatus::Active->value])
            ->fillForm(['subscription_duration_preset_months' => 12])
            ->call('create')
            ->assertHasNoFormErrors();

        return User::query()->where('email', 'preset-teacher@example.test')->sole();
    }],
]);

it('hides the duration choice on the subscription edit form', function (): void {
    $target = User::factory()->create();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $subscription = $target->subscriptions()->create([
        'plan_id' => $plus->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'admin',
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addDays(30),
    ]);

    Livewire::test(SubscriptionsRelationManager::class, ['ownerRecord' => $target, 'pageClass' => ViewUser::class])
        ->mountAction(TestAction::make('edit')->table($subscription))
        ->assertFormFieldExists('ends_at')
        ->assertFormFieldHidden('duration_preset_months');
});

it('hides the duration choice on the create user page while the subscription toggle is off', function (): void {
    Livewire::test(CreateUser::class)
        ->fillForm(['subscription_enabled' => false])
        ->assertFormFieldHidden('subscription_duration_preset_months')
        ->fillForm(['subscription_enabled' => true])
        ->assertFormFieldVisible('subscription_duration_preset_months');
});

it('explains the end date on the grant forms and keeps the old hint on the edit form', function (string $locale, string $createHint, string $editHint): void {
    app()->setLocale($locale);
    $target = User::factory()->create();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $subscription = $target->subscriptions()->create([
        'plan_id' => $plus->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'admin',
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addDays(30),
    ]);

    Livewire::test(SubscriptionsRelationManager::class, ['ownerRecord' => $target, 'pageClass' => ViewUser::class])
        ->mountAction(TestAction::make('create')->table())
        ->assertFormFieldExists('ends_at', fn (DateTimePicker $field): bool => durationPresetHelperText($field) === $createHint);

    Livewire::test(SubscriptionsRelationManager::class, ['ownerRecord' => $target, 'pageClass' => ViewUser::class])
        ->mountAction(TestAction::make('edit')->table($subscription))
        ->assertFormFieldExists('ends_at', fn (DateTimePicker $field): bool => durationPresetHelperText($field) === $editHint);
})->with([
    'en' => [
        'en',
        'Filled in from the plan or the chosen duration and can still be edited. If the user already has an active or upcoming subscription of their own (not free, not an organization seat) and this grant is active, trialing or past due, it starts when that one ends and keeps the length set here.',
        'The end date is auto-filled from the selected plan and can still be edited.',
    ],
    'uz' => [
        'uz',
        "Tarif yoki tanlangan muddatga ko'ra to'ldiriladi va qo'lda tahrirlash mumkin. Biriktirilayotgan obuna faol, sinov davrida yoki qarzdor holatda bo'lsa va foydalanuvchining amaldagi yoki navbatdagi o'z obunasi (bepul yoki tashkilot o'rni emas) bo'lsa, u o'sha obuna tugagach boshlanadi va shu yerda belgilangan muddat saqlanadi.",
        "Tugash vaqti tanlangan tarifga ko'ra avtomatik to'ldiriladi va xohlasa qo'lda tahrirlanadi.",
    ],
]);

it('shows the grant hint on every grant form', function (string $locale, string $hint, Closure $open): void {
    app()->setLocale($locale);

    [$form, , $prefix] = $open();

    $form->assertFormFieldExists($prefix.'ends_at', fn (DateTimePicker $field): bool => durationPresetHelperText($field) === $hint);
})->with([
    'en' => ['en', 'Filled in from the plan or the chosen duration and can still be edited. If the user already has an active or upcoming subscription of their own (not free, not an organization seat) and this grant is active, trialing or past due, it starts when that one ends and keeps the length set here.'],
    'uz' => ['uz', "Tarif yoki tanlangan muddatga ko'ra to'ldiriladi va qo'lda tahrirlash mumkin. Biriktirilayotgan obuna faol, sinov davrida yoki qarzdor holatda bo'lsa va foydalanuvchining amaldagi yoki navbatdagi o'z obunasi (bepul yoki tashkilot o'rni emas) bo'lsa, u o'sha obuna tugagach boshlanadi va shu yerda belgilangan muddat saqlanadi."],
])->with(durationPresetGrantForms());

it('refuses an end date the subscription cannot store and accepts the last one it can', function (string $locale, string $message): void {
    app()->setLocale($locale);
    $this->travelTo(CarbonImmutable::parse('2026-10-18 20:11:00'));
    $target = User::factory()->create();
    $form = Livewire::test(ViewUser::class, ['record' => $target->getKey()])
        ->mountAction('grant_subscription')
        ->fillForm(['plan_id' => Plan::query()->where('code', 'plus')->value('id'), 'status' => SubscriptionStatus::Active->value]);

    $form->fillForm(['ends_at' => '2038-01-01 00:00'])
        ->callMountedAction()
        ->assertHasFormErrors(['ends_at' => 'before_or_equal']);

    expect($form->errors()->first('mountedActions.0.data.ends_at'))->toBe($message)
        ->and(Subscription::query()->where('user_id', $target->getKey())->exists())->toBeFalse();

    $form->fillForm(['ends_at' => '2037-12-31 23:59'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(Subscription::query()->where('user_id', $target->getKey())->sole()->ends_at->format('Y-m-d H:i'))->toBe('2037-12-31 23:59');
})->with([
    'en' => ['en', 'The end date cannot be later than 31.12.2037.'],
    'uz' => ['uz', "Tugash vaqti 31.12.2037 dan kech bo'lmasligi kerak."],
]);

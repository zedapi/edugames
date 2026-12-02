<?php

use App\Http\Requests\Organizations\StoreOrganizationLeadRequest;
use App\Http\Requests\Organizations\StoreTeamInvoiceRequest;
use App\Http\Requests\Organizations\StoreTeamPurchaseRequest;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;

/**
 * A validation message names the field it rejected. Without an attribute label Laravel
 * prints the raw snake_case key, so a school sees "region label majburiy" — English
 * technical text inside an otherwise localized form.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
});

function attributeLabels(string $requestClass): array
{
    // Constructed directly: resolving a FormRequest through the container runs its
    // authorization and validation, which is not what this test is about.
    return (new $requestClass)->attributes();
}

it('names every organization checkout field in the request locale', function (string $locale): void {
    app()->setLocale($locale);

    $labels = attributeLabels(StoreTeamInvoiceRequest::class);

    foreach (['name', 'type', 'contact_phone', 'legal_name', 'tin', 'bank_name', 'bank_mfo',
        'bank_account', 'legal_address', 'director_name', 'billing_email', 'billing_phone',
        'region_label', 'district_label', 'region_id', 'district_id', 'seats'] as $field) {
        expect($labels)->toHaveKey($field);
        expect($labels[$field])->not->toContain('organization.')
            ->and($labels[$field])->not->toBe(str_replace('_', ' ', $field))
            ->and(trim($labels[$field]))->not->toBe('');
    }
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('renders a localized field name in the rejection message instead of the raw key', function (): void {
    app()->setLocale('uz');

    $request = new StoreTeamInvoiceRequest;
    $validator = Validator::make(
        ['region_label' => '', 'district_label' => ''],
        ['region_label' => ['required'], 'district_label' => ['required']],
        [],
        $request->attributes(),
    );

    $messages = implode(' ', $validator->errors()->all());

    expect($messages)->not->toContain('region label')
        ->and($messages)->not->toContain('district label')
        ->and($messages)->toContain('Viloyat')
        ->and($messages)->toContain('Shahar/Tuman');
});

it('applies the same labels to the card and lead forms', function (): void {
    app()->setLocale('uz');

    foreach ([StoreTeamPurchaseRequest::class, StoreOrganizationLeadRequest::class] as $class) {
        $labels = attributeLabels($class);

        expect($labels['region_label'])->toBe(__('organization.checkout.region'))
            ->and($labels['contact_phone'])->toBe(__('organization.checkout.phone'))
            ->and($labels['legal_name'])->toBe(__('organization.checkout.legal_name'));
    }
});

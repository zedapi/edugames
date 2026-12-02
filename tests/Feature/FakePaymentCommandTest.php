<?php

use App\Models\NotificationRecipient;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\PaymentReceiptService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

it('creates a fake successful payment through the normal billing flow', function () {
    $user = User::factory()->create([
        'email' => 'qobilbek0611@gmail.com',
        'locale' => 'uz',
        'email_verified_at' => now(),
    ]);

    $this->artisan('billing:seed-fake-success', [
        'email' => $user->email,
    ])->assertExitCode(0);

    expect(Payment::query()->where('user_id', $user->getKey())->where('status', 'paid')->count())->toBe(1)
        ->and(Subscription::query()->where('user_id', $user->getKey())->where('status', 'active')->count())->toBe(1)
        ->and(NotificationRecipient::query()->where('user_id', $user->getKey())->count())->toBe(1);
});

it('blocks fake payment seeding in production by default', function () {
    config()->set('app.env', 'production');
    config()->set('edugames.payments.allow_fake_seeding', false);

    $user = User::factory()->create([
        'email' => 'qobilbek0611@gmail.com',
        'locale' => 'uz',
        'email_verified_at' => now(),
    ]);

    $this->artisan('billing:seed-fake-success', [
        'email' => $user->email,
    ])->assertExitCode(1);

    expect(Payment::query()->count())->toBe(0)
        ->and(Subscription::query()->count())->toBe(0)
        ->and(NotificationRecipient::query()->count())->toBe(0);
});

it('keeps seeded paynet test receipts compact while exposing the dashboard cta in mail markup', function () {
    $user = User::factory()->create([
        'email' => 'qobilbek0611@gmail.com',
        'locale' => 'uz',
        'email_verified_at' => now(),
    ]);

    $this->artisan('billing:seed-fake-success', [
        'email' => $user->email,
        '--provider' => 'paynet_test',
    ])->assertExitCode(0);

    $payment = Payment::query()
        ->with(['user.activeSubscription', 'plan', 'provider', 'intent'])
        ->where('user_id', $user->getKey())
        ->latest('id')
        ->firstOrFail();

    $data = app(PaymentReceiptService::class)->data($payment, 'uz');
    $dashboardUrl = 'http://127.0.0.1:8000/uz/dashboard';

    config(['app.url' => 'http://127.0.0.1:8000']);

    $html = view('emails.billing.receipt', [
        'locale' => 'uz',
        'payment' => $payment,
        'user' => $user,
        'receipt' => null,
        'appName' => 'EduGames.uz',
        'logoUrl' => 'http://127.0.0.1:8000/logo.png',
        'subject' => __('billing.receipt.email_subject', [], 'uz'),
        'preheader' => __('billing.receipt.email_preheader', ['plan' => $payment->plan?->name], 'uz'),
        'footerText' => __('auth.mail.footer', [], 'uz'),
        'name' => $user->name,
        'amount' => $data['receipt']['amount'],
        'paymentId' => $payment->displayReference(),
        'planName' => $data['receipt']['plan'],
        'duration' => $data['receipt']['duration'],
        'endDate' => $data['receipt']['end_date'],
        'paymentMethod' => $data['receipt']['payment_method'],
        'paidAt' => $data['receipt']['paid_at'],
        'dashboardUrl' => $dashboardUrl,
        'supportUrl' => 'http://127.0.0.1:8000/uz/support',
        'ctaText' => __('billing.receipt.cta_dashboard', [], 'uz'),
        'brandTagline' => __('billing.receipt.brand_tagline', [], 'uz'),
        'headerCaption' => __('billing.receipt.brand_tagline', [], 'uz'),
        'logoWidth' => 196,
        'receiptTitle' => __('billing.receipt.email_subject', [], 'uz'),
        'receiptSubtitle' => $data['receipt']['plan'],
    ])->render();

    expect($data['isTestMode'])->toBeTrue()
        ->and(data_get($data, 'receipt.is_test_mode'))->toBeTrue()
        ->and(data_get($data, 'receipt.payment_id'))->toBe($payment->displayReference())
        ->and(Payment::isValidPaymentId($payment->displayReference()))->toBeTrue()
        ->and($html)->toContain($dashboardUrl)
        ->and($html)->toContain($payment->displayReference())
        ->and($html)->not->toContain(__('billing.receipt.test_mode_label', [], 'uz'));
});

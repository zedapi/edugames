<?php

namespace App\Console\Commands;

use App\Enums\MailSendResult;
use App\Services\Auth\AuthCodeMailService;
use App\Services\Auth\WelcomeMailService;
use App\Support\BrandAssets;
use App\Support\Localization;
use App\Support\SafeExternalFailure;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Throwable;

class SendTestEmailsCommand extends Command
{
    protected $signature = 'mail:send-test
                            {email : Qabul qiluvchining email manzili}
                            {--name=Ahror : Foydalanuvchi ismi}
                            {--locale=uz : Til (uz, ru, en)}';

    protected $description = "Barcha 3 ta test email xabarini yuborish (welcome, tasdiqlash kodi, to'lov cheki + PDF)";

    public function handle(
        WelcomeMailService $welcomeService,
        AuthCodeMailService $codeService,
    ): int {
        $email = (string) $this->argument('email');
        $name = (string) $this->option('name');
        $locale = (string) $this->option('locale');

        $this->newLine();
        $this->line("  Email  : <comment>{$email}</comment>");
        $this->line("  Ism    : <comment>{$name}</comment>");
        $this->line("  Til    : <comment>{$locale}</comment>");
        $this->newLine();

        $this->sendWelcome($welcomeService, $email, $name, $locale);
        $this->sendCode($codeService, $email, $name, $locale);
        $this->sendReceipt($email, $name, $locale);

        $this->newLine();
        $this->info('  Barcha test emaillar yuborildi.');

        return self::SUCCESS;
    }

    // ── 1. WELCOME ──────────────────────────────────────────────────────────

    private function sendWelcome(WelcomeMailService $service, string $email, string $name, string $locale): void
    {
        $this->line('  <options=bold>1. Welcome email</> yuborilmoqda...');

        $user = new \App\Models\User;
        $user->email = $email;
        $user->name = $name;
        $user->locale = $locale;

        $this->result($service->send($user, $locale));
    }

    // ── 2. VERIFICATION CODE ────────────────────────────────────────────────

    private function sendCode(AuthCodeMailService $service, string $email, string $name, string $locale): void
    {
        $this->line('  <options=bold>2. Tasdiqlash kodi email</> yuborilmoqda...');

        $this->result($service->sendTo(
            email: $email,
            name: $name,
            purpose: 'email_verification',
            code: '903401',
            ttlMinutes: 15,
            locale: $locale,
        ));
    }

    // ── 3. PAYMENT RECEIPT + PDF ────────────────────────────────────────────

    private function sendReceipt(string $email, string $name, string $locale): void
    {
        $this->line("  <options=bold>3. To'lov cheki email (PDF ilova)</> yuborilmoqda...");

        $duration = __('billing.receipt.months', ['count' => 1], $locale);
        $dashboardUrl = Localization::configuredAbsoluteUrl(Localization::path('/dashboard', $locale));
        $supportUrl = Localization::configuredAbsoluteUrl(Localization::path('/support', $locale));
        $logoUrl = BrandAssets::logoBlackUrl();

        $receipt = [
            'amount' => '29 000',
            'payment_id' => 'PAY-20260701-WRT.HG0N',
            'plan' => 'GIFT',
            'duration' => $duration,
            'end_date' => '31.07.2026',
            'payment_method' => 'Admin Grant',
            'paid_at' => '01.07.2026 16:31',
            'status' => __('billing.statuses.paid', [], $locale),
            'amount_meta' => 'GIFT / '.$duration,
            'is_test_mode' => true,
        ];

        // ── Generate PDF ────────────────────────────────────────────────────
        $pdfData = [
            'locale' => $locale,
            'logoPath' => public_path('images/logo/logo-w.svg'),
            'logoAvailable' => is_file(public_path('images/logo/logo-w.svg')),
            'brandTagline' => __('billing.receipt.brand_tagline', [], $locale),
            'dashboardUrl' => $dashboardUrl,
            'supportUrl' => $supportUrl,
            'receiptTitle' => __('billing.receipt.plan_activated', ['plan' => 'GIFT'], $locale),
            'receiptSubtitle' => __('billing.receipt.document_label', [], $locale),
            'heroCopy' => __('billing.receipt.hero_copy', [], $locale),
            'securityTitle' => __('billing.receipt.security_title', [], $locale),
            'securityWarning' => __('billing.receipt.security_warning', [], $locale),
            'securityAction' => __('billing.receipt.security_action', [], $locale),
            'sandboxBadge' => __('billing.receipt.sandbox_badge', [], $locale),
            'isTestMode' => true,
            'receipt' => $receipt,
        ];

        try {
            $pdfBinary = Pdf::loadView('pdf.payment-receipt', $pdfData)
                ->setPaper('a4')
                ->setOption('isRemoteEnabled', false)
                ->setOption('defaultFont', 'DejaVu Sans')
                ->output();
        } catch (Throwable $e) {
            $this->line('     <error>✗ PDF generatsiya xatosi:</error> '.SafeExternalFailure::label($e));

            return;
        }

        $this->line('     <comment>PDF yaratildi ('.(int) (strlen($pdfBinary) / 1024).' KB)</comment>');

        // ── Build email HTML ─────────────────────────────────────────────────
        $emailData = [
            'headerStyle' => 'light',
            'locale' => $locale,
            'appName' => config('app.name', 'EduGames.uz'),
            'logoUrl' => $logoUrl,
            'subject' => __('billing.receipt.email_subject', [], $locale),
            'preheader' => __('billing.receipt.email_preheader', ['plan' => 'GIFT'], $locale),
            'footerText' => __('auth.mail.footer', [], $locale),
            'name' => $name,
            'amount' => $receipt['amount'],
            'paymentId' => $receipt['payment_id'],
            'planName' => $receipt['plan'],
            'duration' => $receipt['duration'],
            'endDate' => $receipt['end_date'],
            'paymentMethod' => $receipt['payment_method'],
            'paidAt' => $receipt['paid_at'],
            'amountMeta' => $receipt['amount_meta'],
            'dashboardUrl' => $dashboardUrl,
            'supportUrl' => $supportUrl,
            'faqUrl' => $dashboardUrl,
            'refundUrl' => $dashboardUrl,
            'privacyUrl' => $dashboardUrl,
            'telegramUrl' => '',
            'supportEmail' => '',
            'ctaText' => __('billing.receipt.cta_dashboard', [], $locale),
            'isTestMode' => true,
            'sandboxBadge' => __('billing.receipt.sandbox_badge', [], $locale),
        ];

        // ── Write PDF to temp file ───────────────────────────────────────────
        $tmpPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'edugames-receipt-test-'.time().'.pdf';
        file_put_contents($tmpPath, $pdfBinary);

        try {
            // ── Try SMTP first (has PDF attachment support) ──────────────────
            $ok = $this->sendViaSmtp(
                toEmail: $email,
                toName: $name,
                subject: (string) $emailData['subject'],
                htmlView: 'emails.billing.receipt',
                textView: 'emails.billing.receipt-text',
                viewData: $emailData,
                pdfPath: $tmpPath,
                pdfFilename: 'edugames-receipt-PAY-20260701.pdf',
            );

            if (! $ok) {
                // ── Fallback: Brevo API with base64 attachment ───────────────
                $ok = $this->sendViaBrevoWithAttachment(
                    toEmail: $email,
                    toName: $name,
                    subject: (string) $emailData['subject'],
                    htmlView: 'emails.billing.receipt',
                    textView: 'emails.billing.receipt-text',
                    viewData: $emailData,
                    pdfBinary: $pdfBinary,
                    pdfFilename: 'edugames-receipt-PAY-20260701.pdf',
                );
            }
        } finally {
            @unlink($tmpPath);
        }

        $this->result($ok);
    }

    // ── SMTP: send with PDF attachment ───────────────────────────────────────

    private function sendViaSmtp(
        string $toEmail,
        string $toName,
        string $subject,
        string $htmlView,
        string $textView,
        array $viewData,
        string $pdfPath,
        string $pdfFilename,
    ): bool {
        try {
            Mail::send(
                ['html' => $htmlView, 'text' => $textView],
                $viewData,
                function ($message) use ($toEmail, $toName, $subject, $pdfPath, $pdfFilename): void {
                    $message->to($toEmail, $toName)
                        ->subject($subject)
                        ->attach($pdfPath, [
                            'as' => $pdfFilename,
                            'mime' => 'application/pdf',
                        ]);
                }
            );
        } catch (Throwable $e) {
            $this->line('     <comment>SMTP: '.SafeExternalFailure::label($e)." — Brevo API sinab ko'rilmoqda...</comment>");

            return false;
        }

        return true;
    }

    // ── Brevo API: send with PDF attachment ─────────────────────────────────

    private function sendViaBrevoWithAttachment(
        string $toEmail,
        string $toName,
        string $subject,
        string $htmlView,
        string $textView,
        array $viewData,
        string $pdfBinary,
        string $pdfFilename,
    ): bool {
        $apiKey = trim((string) config('edugames.brevo.api_key', ''));
        $apiUrl = trim((string) config('edugames.brevo.api_url', ''));
        $fromEmail = trim((string) config('edugames.brevo.smtp.from_address', ''));
        $fromName = trim((string) config('edugames.brevo.smtp.from_name', config('app.name', 'EduGames.uz')));

        if ($apiKey === '' || $apiUrl === '' || $fromEmail === '') {
            $this->line('     <error>Brevo API sozlanmagan (.env tekshiring)</error>');

            return false;
        }

        try {
            $html = View::make($htmlView, $viewData)->render();
            $text = trim(View::make($textView, $viewData)->render());

            $response = Http::timeout(30)
                ->withOptions(['verify' => (bool) config('edugames.mail.http_verify', true)])
                ->acceptJson()
                ->withHeaders(['api-key' => $apiKey, 'content-type' => 'application/json'])
                ->post($apiUrl, [
                    'sender' => ['name' => $fromName ?: config('app.name'), 'email' => $fromEmail],
                    'to' => [['email' => $toEmail, 'name' => $toName]],
                    'subject' => $subject,
                    'htmlContent' => $html,
                    'textContent' => $text,
                    'attachment' => [[
                        'name' => $pdfFilename,
                        'content' => base64_encode($pdfBinary),
                    ]],
                ]);
        } catch (Throwable $e) {
            $this->line('     <error>Brevo API xatosi: '.SafeExternalFailure::label($e).'</error>');

            return false;
        }

        if (! $response->successful()) {
            $this->line('     <error>Brevo API rad etdi (HTTP '.$response->status().')</error>');

            return false;
        }

        return true;
    }

    // ── Helper ───────────────────────────────────────────────────────────────

    private function result(MailSendResult|bool $outcome): void
    {
        $result = $outcome instanceof MailSendResult
            ? $outcome
            : ($outcome ? MailSendResult::Sent : MailSendResult::Failed);

        match ($result) {
            MailSendResult::Sent => $this->line('     <info>✓ Yuborildi</info>'),
            MailSendResult::Blocked => $this->line('     <comment>✗ Manzil xat qabul qilmaydi</comment> (domen bloklangan)'),
            MailSendResult::Failed => $this->line("     <error>✗ Yuborib bo'lmadi</error> (logni tekshiring)"),
        };
    }
}

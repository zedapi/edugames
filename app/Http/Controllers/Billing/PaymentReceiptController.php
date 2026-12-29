<?php

namespace App\Http\Controllers\Billing;

use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\Billing\PaymentReceiptService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentReceiptController extends Controller
{
    public function __invoke(Request $request, string $locale, string $payment, PaymentReceiptService $receipts): StreamedResponse
    {
        $record = Payment::query()
            ->where('public_id', $payment)
            ->where('user_id', $request->user()->getKey())
            ->firstOrFail();

        abort_unless($record->status === PaymentStatus::Paid && ! $record->isEnteredByHand(), 404);

        $receipt = $receipts->generate($record);

        return Storage::disk($receipt->disk)->download(
            $receipt->path,
            $record->receiptFilename(),
            ['Content-Type' => 'application/pdf'],
        );
    }
}

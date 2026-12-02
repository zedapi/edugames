<?php

namespace App\Http\Controllers\Organizations;

use App\Enums\OrganizationInvoiceStatus;
use App\Http\Controllers\Controller;
use App\Models\OrganizationInvoice;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Support\QueryParam;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrganizationInvoiceController extends Controller
{
    public function __construct(
        private readonly OrganizationInvoiceService $invoices,
    ) {}

    /**
     * Streams from the private disk behind the policy; the PDF is never publicly
     * addressable and carries the organization's bank requisites.
     */
    public function __invoke(Request $request, string $locale, string $uuid): StreamedResponse
    {
        $invoice = OrganizationInvoice::query()->where('uuid', $uuid)->firstOrFail();

        Gate::authorize('download', $invoice);

        $document = QueryParam::string($request, 'document', 'invoice');

        // The act states the service was performed and no claims remain. Rendering it
        // for an unpaid invoice publishes that statement before it is true.
        abort_if(
            $document === 'act'
                && OrganizationInvoiceStatus::normalize($invoice->status) !== OrganizationInvoiceStatus::Paid,
            404
        );

        $path = $this->invoices->documentPath($invoice, $document, app()->getLocale());

        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download(
            $path,
            $invoice->number.'-'.$document.'.pdf',
            ['Content-Type' => 'application/pdf'],
        );
    }
}

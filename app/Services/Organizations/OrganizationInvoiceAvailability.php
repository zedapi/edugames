<?php

namespace App\Services\Organizations;

use App\Support\Localization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The one answer to whether a school may pay by bank transfer. It stays no until our own
 * details, the approved contract and its papers are all in place, and no configuration
 * value opens it.
 */
class OrganizationInvoiceAvailability
{
    public function isOpen(): bool
    {
        return false;
    }

    public function closedResponse(Request $request): RedirectResponse|JsonResponse
    {
        $message = __('organization.errors.invoice_unavailable');

        return $request->expectsJson()
            ? response()->json(['message' => $message, 'errors' => ['channel' => [$message]]], 409)
            : redirect()->to(Localization::path('/organizations/enquiry'))->with('info', $message);
    }
}

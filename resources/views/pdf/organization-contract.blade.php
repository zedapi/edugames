@include('pdf.organization-document', [
    'documentTitle' => __('organization.documents.contract_title', [], $locale),
    'documentNumber' => $invoice['contract_number'],
    'bodyText' => null,
    'dueLine' => $invoice['due_at'] !== ''
        ? __('organization.documents.due_at', ['date' => $invoice['due_at']], $locale)
        : null,
])

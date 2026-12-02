@include('pdf.organization-document', [
    'documentTitle' => __('organization.documents.act_title', [], $locale),
    'documentNumber' => $invoice['number'],
    'bodyText' => __('organization.documents.act_body', [], $locale),
    'dueLine' => $invoice['paid_at'] !== ''
        ? __('organization.documents.paid_at', ['date' => $invoice['paid_at']], $locale)
        : null,
])

<?php

return [
    'enabled' => env('ORGANIZATIONS_ENABLED', false),

    'seats_max_online' => 99,
    'seat_rejoin_cooldown_days' => 30,
    'seat_reassign_multiplier' => 2,

    // Shared-account signals are reported, never enforced: a false positive costs a
    // teacher their lesson, which is worse than the rotation it would stop.
    'shared_account_device_threshold' => 6,
    'shared_account_ip_threshold' => 10,
    'shared_account_window_days' => 30,

    'invite_ttl_days' => 14,
    'join_code_ttl_days' => 90,
    'invoice_due_days' => 10,
    'licence_grace_days' => 30,
    'lead_retention_months' => 12,
    'lead_ip_retention_days' => 30,

    'reference_address_countries' => ['UZ'],

    // Every listed price is gross. The quote engine extracts VAT for documents and
    // must never add it on top, so flipping this to false without rewriting the
    // extraction is a charge-amount defect, not a display change.
    'prices_include_vat' => true,
    'vat_rate_bp' => 1200,

    'licence_reminder_days' => [30, 7, 1],

    'invoice_number_prefix' => 'EG',

    // Seller requisites printed on the invoice, contract and act. A bank-transfer
    // invoice the payer cannot pay from is not an invoice, so the buyer block has no
    // counterpart until these are set. Every value is the owner's to supply; the
    // documents fall back to the app name and support URL while any of the four
    // required ones is blank, rather than printing a half-identified seller.
    'seller' => [
        'legal_name' => env('ORG_SELLER_LEGAL_NAME'),
        'tin' => env('ORG_SELLER_TIN'),
        'legal_address' => env('ORG_SELLER_LEGAL_ADDRESS'),
        'bank_name' => env('ORG_SELLER_BANK_NAME'),
        'bank_mfo' => env('ORG_SELLER_BANK_MFO'),
        'bank_account' => env('ORG_SELLER_BANK_ACCOUNT'),
        'director_name' => env('ORG_SELLER_DIRECTOR_NAME'),
    ],

    'types' => [
        'school',
        'lyceum',
        'college',
        'technicum',
        'university',
        'training_center',
        'other',
    ],
];

<?php

namespace App\Enums;

enum OrganizationInvoiceStatus: string
{
    case Draft = 'draft';
    case Issued = 'issued';
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    public static function normalize(self|string|null $status): self
    {
        if ($status instanceof self) {
            return $status;
        }

        return match (strtolower(trim((string) $status))) {
            'draft' => self::Draft,
            'paid' => self::Paid,
            'cancelled', 'canceled' => self::Cancelled,
            default => self::Issued,
        };
    }

    public function labelKey(): string
    {
        return 'organization.invoice_statuses.'.$this->value;
    }
}

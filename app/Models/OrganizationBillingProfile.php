<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $organization_id
 * @property string $legal_name
 * @property string $tin
 * @property string|null $oked
 * @property bool $vat_registered
 * @property string|null $vat_code
 * @property string $bank_name
 * @property string $bank_mfo
 * @property string $bank_account
 * @property string $legal_address
 * @property string $director_name
 * @property string $contact_phone
 * @property string $contact_email
 * @property-read Organization $organization
 */
class OrganizationBillingProfile extends Model
{
    protected $fillable = [
        'organization_id',
        'legal_name',
        'tin',
        'oked',
        'vat_registered',
        'vat_code',
        'bank_name',
        'bank_mfo',
        'bank_account',
        'legal_address',
        'director_name',
        'contact_phone',
        'contact_email',
    ];

    /**
     * Commercial requisites: never serialized into a log line or an API payload
     * reachable by a non-admin member.
     *
     * @var list<string>
     */
    protected $hidden = [
        'tin',
        'oked',
        'vat_code',
        'bank_mfo',
        'bank_account',
        'director_name',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'vat_registered' => 'boolean',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}

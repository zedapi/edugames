<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $uuid
 * @property string $organization_name
 * @property string $organization_type
 * @property int|null $country_id
 * @property int|null $region_id
 * @property int|null $district_id
 * @property string $region_label
 * @property string $district_label
 * @property string $contact_name
 * @property string $contact_job_title
 * @property string $contact_email
 * @property string $contact_phone
 * @property int $teacher_count
 * @property int|null $student_count
 * @property string|null $note
 * @property string $status
 * @property int|null $assigned_admin_id
 * @property int|null $converted_organization_id
 * @property string $locale
 * @property string|null $submitted_ip
 * @property string|null $consent_document
 * @property string|null $consent_version
 * @property \Illuminate\Support\Carbon|null $consent_accepted_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class OrganizationLead extends Model
{
    public const STATUS_NEW = 'new';

    public const STATUS_CONTACTED = 'contacted';

    public const STATUS_QUALIFIED = 'qualified';

    public const STATUS_WON = 'won';

    public const STATUS_LOST = 'lost';

    protected $fillable = [
        'uuid',
        'organization_name',
        'organization_type',
        'country_id',
        'region_id',
        'district_id',
        'region_label',
        'district_label',
        'contact_name',
        'contact_job_title',
        'contact_email',
        'contact_phone',
        'teacher_count',
        'student_count',
        'note',
        'status',
        'assigned_admin_id',
        'converted_organization_id',
        'locale',
        'submitted_ip',
        'consent_document',
        'consent_version',
        'consent_accepted_at',
    ];

    protected function casts(): array
    {
        return [
            'country_id' => 'integer',
            'region_id' => 'integer',
            'district_id' => 'integer',
            'teacher_count' => 'integer',
            'student_count' => 'integer',
            'assigned_admin_id' => 'integer',
            'converted_organization_id' => 'integer',
            'consent_accepted_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function assignedAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_admin_id');
    }

    public function convertedOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'converted_organization_id');
    }

    /**
     * @return array<int, string>
     */
    public static function statuses(): array
    {
        return [
            self::STATUS_NEW,
            self::STATUS_CONTACTED,
            self::STATUS_QUALIFIED,
            self::STATUS_WON,
            self::STATUS_LOST,
        ];
    }
}

<?php

namespace App\Http\Requests\Organizations\Concerns;

/**
 * Validation messages name the field, and the default is the raw snake_case key, so
 * every organization form reuses the same labels the form itself renders. `name` and
 * `type` are included deliberately: the global `validation.attributes` reads them as a
 * person's name, which is wrong on an organization form.
 */
trait NamesOrganizationAttributes
{
    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $labels = [];

        foreach ([
            'name', 'type', 'job_title', 'student_count', 'legal_name', 'tin',
            'oked', 'vat_code', 'bank_name', 'bank_mfo', 'bank_account',
            'legal_address', 'director_name', 'billing_email', 'billing_phone',
        ] as $field) {
            $labels[$field] = __('organization.checkout.'.$field);
        }

        $labels['contact_phone'] = __('organization.checkout.phone');
        $labels['region_id'] = __('organization.checkout.region');
        $labels['district_id'] = __('organization.checkout.district');
        $labels['region_label'] = __('organization.checkout.region');
        $labels['district_label'] = __('organization.checkout.district');
        $labels['country_id'] = __('validation.attributes.country_id');
        $labels['seats'] = __('organization.pricing.seats_label');

        return $labels;
    }
}

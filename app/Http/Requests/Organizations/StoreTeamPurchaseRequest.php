<?php

namespace App\Http\Requests\Organizations;

use App\Http\Requests\Organizations\Concerns\NamesOrganizationAttributes;
use App\Http\Requests\Organizations\Concerns\ValidatesOrganizationAddress;
use App\Services\Billing\CheckoutService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTeamPurchaseRequest extends FormRequest
{
    use NamesOrganizationAttributes;
    use ValidatesOrganizationAddress;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge([
            'seats' => ['required', 'integer', 'min:1', 'max:9999'],
            'name' => ['required', 'string', 'max:160'],
            'type' => ['required', 'string', Rule::in((array) config('organizations.types', []))],
            'contact_phone' => ['required', 'string', 'max:32'],
            'student_count' => ['nullable', 'integer', 'min:0', 'max:16777215'],
            'job_title' => ['nullable', 'string', 'max:120'],
            'payment_method' => ['required', 'string', Rule::in(array_keys(app(CheckoutService::class)->oneTimeProviderOptions()))],
        ], $this->addressRules());
    }
}

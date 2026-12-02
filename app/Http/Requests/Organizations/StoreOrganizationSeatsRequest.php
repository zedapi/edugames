<?php

namespace App\Http\Requests\Organizations;

use App\Services\Billing\CheckoutService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOrganizationSeatsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'added_seats' => ['required_without:seats_next', 'nullable', 'integer', 'min:1', 'max:9999'],
            'seats_next' => ['required_without:added_seats', 'nullable', 'integer', 'min:1', 'max:9999'],
            // A seat top-up is charged once, on a rail the seat form names: an absent code
            // must not resolve to whichever rail the platform defaults to, which may renew.
            // `seats_next` takes no payment, so the field is only demanded beside `added_seats`.
            'payment_method' => [
                'required_with:added_seats',
                'nullable',
                'string',
                Rule::in(array_keys(app(CheckoutService::class)->oneTimeProviderOptions())),
            ],
        ];
    }
}

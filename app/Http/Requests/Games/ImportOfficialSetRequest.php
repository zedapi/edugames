<?php

namespace App\Http\Requests\Games;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\ValidationException;

class ImportOfficialSetRequest extends StoreGameContentSetRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new ValidationException($validator);
    }
}

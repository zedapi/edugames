<?php

namespace App\Http\Requests\Baraban;

use App\Models\BarabanRoster;
use Illuminate\Foundation\Http\FormRequest;

class DivideBarabanRosterRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $roster = $this->route('roster');

        return $user !== null
            && ! $user->isBanned()
            && $roster instanceof BarabanRoster
            && (int) $roster->user_id === (int) $user->getKey();
    }

    public function rules(): array
    {
        return [
            'groups_count' => ['required', 'integer', 'min:2', 'max:10'],
        ];
    }
}

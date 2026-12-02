<?php

namespace App\Http\Requests\Baraban;

use App\Models\BarabanRoster;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateBarabanRosterRequest extends FormRequest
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
        /** @var BarabanRoster|null $roster */
        $roster = $this->route('roster');

        return [
            'name' => [
                'required',
                'string',
                'min:2',
                'max:120',
                Rule::unique('baraban_rosters', 'name')
                    ->ignore($roster?->getKey())
                    ->where(fn ($query) => $query->where('user_id', $this->user()?->getKey())),
            ],
            'students' => ['required', 'array', 'min:1', 'max:300'],
            'students.*.name' => ['required', 'string', 'max:120'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => __('baraban.roster_name_required'),
            'name.min' => __('baraban.roster_name_min'),
            'name.unique' => __('baraban.roster_name_unique'),
            'students.required' => __('baraban.students_required'),
            'students.min' => __('baraban.students_required'),
            'students.*.name.required' => __('baraban.students_required'),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $students = collect((array) $this->input('students', []))
                ->map(fn ($student): string => trim((string) data_get($student, 'name', '')))
                ->filter()
                ->values();

            if ($students->isEmpty()) {
                $validator->errors()->add('students', __('baraban.students_required'));
            }
        });
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'name' => trim((string) $this->input('name')),
            'students' => collect((array) $this->input('students', []))
                ->map(fn ($student) => ['name' => trim((string) data_get($student, 'name', ''))])
                ->values()
                ->all(),
        ]);
    }
}

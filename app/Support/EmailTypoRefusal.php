<?php

namespace App\Support;

use Illuminate\Validation\Validator;

final class EmailTypoRefusal
{
    public static function refuse(Validator $validator, string $field, ?string $email): bool
    {
        $email = strtolower(trim((string) $email));
        $at = strrpos($email, '@');

        if ($at === false || $at === 0 || ! EmailTypoSuggester::isKnownTypo(substr($email, $at + 1))) {
            return false;
        }

        $validator->errors()->add($field, __('auth.validation.email_typo_refused', [
            'suggestion' => EmailTypoSuggester::correction($email) ?? EmailTypoSuggester::DOMAINS[0],
        ]));

        return true;
    }
}

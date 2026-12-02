<?php

namespace App\Rules;

use App\Support\NotificationLink;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class SafeNotificationLink implements ValidationRule
{
    public function validate(string $_attribute, mixed $value, Closure $fail): void
    {
        if (NotificationLink::isValid($value)) {
            return;
        }

        $fail(__('admin.validation.notification_link_invalid'));
    }
}

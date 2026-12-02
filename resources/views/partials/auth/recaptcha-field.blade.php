@if ((bool) config('edugames.recaptcha.enabled', false))
    <input type="hidden" name="g-recaptcha-response" data-recaptcha-token>
@endif

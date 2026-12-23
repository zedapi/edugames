@php
    $clientId = \App\Support\GoogleOneTap::clientId();
    $context = \App\Support\GoogleOneTap::context($context ?? 'signin');
    $nonce = $clientId !== '' && ! auth()->check() ? \App\Support\GoogleOneTap::createNonce() : '';
@endphp

@if ($clientId !== '' && $nonce !== '')
    <div
        id="g_id_onload"
        data-client_id="{{ $clientId }}"
        data-callback="handleGoogleOneTapCredential"
        data-auto_prompt="{{ session('google_one_tap_paused') ? 'false' : 'true' }}"
        data-cancel_on_tap_outside="false"
        data-context="{{ $context }}"
        data-itp_support="true"
        data-nonce="{{ $nonce }}"
        data-privacy_policy_url="{{ route('legal.privacy', ['locale' => app()->getLocale()]) }}"
        data-terms_of_service_url="{{ route('legal.terms', ['locale' => app()->getLocale()]) }}"
    ></div>

    @once
        <script nonce="{{ $cspNonce }}">
            (function () {
                const endpoint = @json(route('auth.google.one-tap'));
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                const locale = @json(app()->getLocale());

                window.handleGoogleOneTapCredential = function (response) {
                    if (!response?.credential || window.__googleOneTapSubmitting) {
                        return;
                    }

                    window.__googleOneTapSubmitting = true;

                    fetch(endpoint, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: JSON.stringify({
                            credential: response.credential,
                            locale,
                        }),
                    })
                        .then(async function (result) {
                            const payload = await result.json().catch(function () {
                                return {};
                            });

                            if (result.ok && payload.redirect) {
                                window.location.assign(payload.redirect);
                                return;
                            }

                            const redirectCodes = ['registration_closed', 'registration_required', 'registration_unavailable', 'google_identity_mismatch', 'email_not_verified'];

                            if (result.status === 403 && redirectCodes.includes(payload.code) && payload.redirect) {
                                window.location.assign(payload.redirect);
                                return;
                            }

                            window.__googleOneTapSubmitting = false;
                        })
                        .catch(function () {
                            window.__googleOneTapSubmitting = false;
                        });
                };
            })();
        </script>
        <script src="https://accounts.google.com/gsi/client?hl={{ app()->getLocale() }}" async defer></script>
    @endonce
@endif

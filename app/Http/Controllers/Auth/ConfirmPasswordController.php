<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\Localization;
use App\Support\RecentAuthentication;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ConfirmPasswordController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        if (! RecentAuthentication::canConfirmWithPassword($request->user())) {
            return redirect()
                ->to(Localization::path('/profile', Localization::detect($request)))
                ->withErrors(['recent_auth' => __('auth.messages.recent_auth_sign_in_again')]);
        }

        return view('pages.auth.confirm-password', [
            'title' => __('auth.confirm_password_title'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (! RecentAuthentication::canConfirmWithPassword($user)) {
            return redirect()
                ->to(Localization::path('/profile', Localization::detect($request)))
                ->withErrors(['recent_auth' => __('auth.messages.recent_auth_sign_in_again')]);
        }

        $validated = $request->validate(['password' => ['required', 'string']]);

        if (! Hash::check($validated['password'], (string) $user->password)) {
            RecentAuthentication::recordFailure($request, 'confirm_password');

            throw ValidationException::withMessages([
                'password' => __('auth.messages.confirm_password_invalid'),
            ]);
        }

        RecentAuthentication::stamp($request);

        return redirect()
            ->intended(Localization::path('/profile', Localization::detect($request)))
            ->with('recent_auth_confirmed', true);
    }
}

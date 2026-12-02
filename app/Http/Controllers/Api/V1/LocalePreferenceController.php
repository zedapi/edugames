<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Localization\UpdateLocalePreferenceRequest;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\App;

class LocalePreferenceController extends Controller
{
    public function update(UpdateLocalePreferenceRequest $request): JsonResponse
    {
        $locale = (string) $request->validated('locale');

        // This is the sanctioned write: a guest's cookie is their only store, and `SetLocale` records
        // a choice only where the reader navigated to it, which a JSON response never is.
        App::setLocale($locale);

        return ApiResponse::success('locale_updated', 'profile.locale_updated', ['locale' => $locale])
            ->withCookie(cookie('locale', $locale, 60 * 24 * 365));
    }
}

<?php

// Loaded from routes/web.php under the web stack with the /api/v1 prefix and `auth`.
// These routes authenticate by session cookie, so moving them to routes/api.php
// removes the session the `auth` guard reads and the CSRF the browser.api guard assumes.

use App\Http\Controllers\Api\V1\AnnouncementDismissalController;
use App\Http\Controllers\Api\V1\BrowserPushSubscriptionController;
use App\Http\Controllers\Api\V1\MaterialController as ApiMaterialController;
use App\Http\Controllers\Api\V1\Organizations\GeoController;
use App\Http\Controllers\Api\V1\Organizations\OrganizationInviteApiController;
use App\Http\Controllers\Api\V1\Organizations\OrganizationMemberApiController;
use App\Http\Controllers\Api\V1\Organizations\TeamQuoteController;
use App\Http\Controllers\Api\V1\PresentationDeckController;
use App\Http\Controllers\Api\V1\ProfileAvatarController;
use App\Http\Controllers\Api\V1\ProfileSettingsController;
use App\Http\Controllers\Api\V1\ReadingPassageController;
use App\Http\Controllers\Api\V1\TelegramConnectionController;
use App\Http\Controllers\Api\V1\UserDeviceController;
use App\Http\Controllers\Api\V1\UserLoginHistoryController;
use App\Http\Controllers\Api\V1\UserRecentSearchController;
use Illuminate\Support\Facades\Route;

Route::get('/me/devices', [UserDeviceController::class, 'index'])
    ->middleware(['browser.api', 'throttle:30,1'])
    ->name('api.me.devices.index');

Route::delete('/me/devices', [UserDeviceController::class, 'destroyOthers'])
    ->middleware(['browser.api', 'impersonation.critical', 'auth.recent', 'throttle:20,1'])
    ->name('api.me.devices.destroy-others');

Route::delete('/me/devices/{device}', [UserDeviceController::class, 'destroy'])
    ->middleware(['browser.api', 'impersonation.critical', 'auth.recent', 'throttle:20,1'])
    ->whereNumber('device')
    ->name('api.me.devices.destroy');

Route::post('/me/announcements/{announcement}/dismiss', [AnnouncementDismissalController::class, 'store'])
    ->middleware(['browser.api', 'throttle:30,1'])
    ->whereNumber('announcement')
    ->name('api.me.announcements.dismiss');

Route::get('/me/login-history', [UserLoginHistoryController::class, 'index'])
    ->middleware(['browser.api', 'throttle:30,1'])
    ->name('api.me.login-history.index');

Route::post('/me/browser-push/subscriptions', [BrowserPushSubscriptionController::class, 'store'])
    ->middleware(['browser.api', 'throttle:notifications.browser-push', 'impersonation.critical'])
    ->name('api.me.browser-push.subscriptions.store');

Route::delete('/me/browser-push/subscriptions', [BrowserPushSubscriptionController::class, 'destroy'])
    ->middleware(['browser.api', 'throttle:notifications.browser-push', 'impersonation.critical'])
    ->name('api.me.browser-push.subscriptions.destroy');

Route::get('/me/telegram', [TelegramConnectionController::class, 'show'])
    ->middleware(['browser.api', 'throttle:notifications.telegram'])
    ->name('api.me.telegram.show');

Route::post('/me/telegram/challenge', [TelegramConnectionController::class, 'challenge'])
    ->middleware(['browser.api', 'throttle:notifications.telegram', 'impersonation.critical', 'auth.recent'])
    ->name('api.me.telegram.challenge');

Route::delete('/me/telegram', [TelegramConnectionController::class, 'destroy'])
    ->middleware(['browser.api', 'throttle:notifications.telegram', 'impersonation.critical', 'auth.recent'])
    ->name('api.me.telegram.destroy');

// The avatar body is a cropped image blob, so this is the one browser API route
// that must stay multipart; `browser.api:multipart` keeps every other trusted
// browser check and only swaps the required request content type.
Route::post('/me/avatar', [ProfileAvatarController::class, 'store'])
    ->middleware(['browser.api:multipart', 'throttle:profile.avatar.update'])
    ->name('api.me.avatar.store');

Route::delete('/me/avatar', [ProfileAvatarController::class, 'destroy'])
    ->middleware(['browser.api', 'throttle:profile.avatar.delete'])
    ->name('api.me.avatar.destroy');

Route::get('/users/{user}/avatar-url', [ProfileAvatarController::class, 'show'])
    ->middleware('throttle:profile.avatar.resolve')
    ->whereNumber('user')
    ->name('api.users.avatar.show');

Route::patch('/me/profile', [ProfileSettingsController::class, 'update'])
    ->middleware(['browser.api', 'throttle:profile.update', 'impersonation.critical'])
    ->name('api.me.profile.update');

Route::patch('/me/profile/country', [ProfileSettingsController::class, 'updateCountry'])
    ->middleware(['browser.api', 'throttle:profile.update'])
    ->name('api.me.profile.country.update');

Route::post('/me/profile/username-availability', [ProfileSettingsController::class, 'usernameAvailability'])
    ->middleware(['browser.api', 'throttle:profile.username-availability'])
    ->name('api.me.profile.username-availability');

Route::patch('/me/locale', [ProfileSettingsController::class, 'updateLocale'])
    ->middleware(['browser.api', 'throttle:profile.update'])
    ->name('api.me.locale.update');

Route::get('/me/search-history', [UserRecentSearchController::class, 'index'])
    ->middleware(['browser.api', 'throttle:search'])
    ->name('api.me.search-history.index');

Route::post('/me/search-history', [UserRecentSearchController::class, 'store'])
    ->middleware(['browser.api', 'throttle:search'])
    ->name('api.me.search-history.store');

Route::delete('/me/search-history', [UserRecentSearchController::class, 'destroy'])
    ->middleware(['browser.api', 'throttle:search'])
    ->name('api.me.search-history.destroy');

// Rebinding the account address is the strongest takeover primitive there is:
// the verification code goes to the new address, so a live stolen session alone
// must never be enough. Recent authentication is required, as for revocation.
Route::post('/me/profile/email-change', [ProfileSettingsController::class, 'requestEmailChange'])
    ->middleware(['browser.api', 'throttle:profile.email-change.request', 'impersonation.critical', 'auth.recent'])
    ->name('api.me.profile.email-change.request');

Route::post('/me/profile/email-change/verify', [ProfileSettingsController::class, 'verifyEmailChange'])
    ->middleware(['browser.api', 'throttle:profile.email-change.verify', 'impersonation.critical', 'auth.recent'])
    ->name('api.me.profile.email-change.verify');

// Setting the first password on a Google-only account needs no current password
// (UpdatePasswordRequest::requiresCurrentPassword), and the call revokes every other
// session — so without this guard a live stolen session alone locks the owner out.
Route::put('/me/profile/password', [ProfileSettingsController::class, 'updatePassword'])
    ->middleware(['browser.api', 'throttle:profile.password.update', 'impersonation.critical', 'auth.recent'])
    ->name('api.me.profile.password.update');

Route::delete('/me/account', [ProfileSettingsController::class, 'destroyAccount'])
    ->middleware(['browser.api', 'throttle:profile.account-delete.confirm', 'impersonation.critical'])
    ->name('api.me.account.destroy');

Route::get('/materials/saved-items', [ApiMaterialController::class, 'index'])
    ->middleware(['browser.api', 'throttle:materials.saved'])
    ->name('api.materials.saved.index');

Route::get('/materials/saved-items/{savedItem}', [ApiMaterialController::class, 'show'])
    ->middleware(['browser.api', 'throttle:materials.saved'])
    ->whereUuid('savedItem')
    ->name('api.materials.saved.show');

Route::post('/materials/saved-items', [ApiMaterialController::class, 'store'])
    ->middleware(['browser.api', 'subscription.active', 'throttle:materials.saved'])
    ->name('api.materials.saved.store');

Route::patch('/materials/saved-items/{savedItem}', [ApiMaterialController::class, 'update'])
    ->middleware(['browser.api', 'throttle:materials.saved'])
    ->whereUuid('savedItem')
    ->name('api.materials.saved.update');

Route::post('/materials/saved-items/bulk', [ApiMaterialController::class, 'bulk'])
    ->middleware(['browser.api', 'throttle:materials.saved'])
    ->name('api.materials.saved.bulk');

Route::post('/materials/saved-items/{savedItem}/share-link', [ApiMaterialController::class, 'shareLink'])
    ->middleware(['browser.api', 'throttle:materials.saved'])
    ->whereUuid('savedItem')
    ->name('api.materials.saved.share');

Route::post('/materials/saved-items/export', [ApiMaterialController::class, 'export'])
    ->middleware(['browser.api', 'throttle:materials.saved'])
    ->name('api.materials.saved.export');

Route::delete('/materials/saved-items/{savedItem}', [ApiMaterialController::class, 'destroy'])
    ->middleware(['browser.api', 'throttle:materials.saved'])
    ->whereUuid('savedItem')
    ->name('api.materials.saved.destroy');

Route::post('/materials/crossword/generate', [ApiMaterialController::class, 'generateCrossword'])
    ->middleware(['browser.api', 'throttle:materials.crossword.generate'])
    ->name('api.materials.crossword.generate');

Route::post('/materials/worksheet/generate', [ApiMaterialController::class, 'generateWorksheet'])
    ->middleware(['browser.api', 'throttle:materials.crossword.generate'])
    ->name('api.materials.worksheet.generate');

Route::post('/materials/math-crossword/generate', [ApiMaterialController::class, 'generateMathCrossword'])
    ->middleware(['browser.api', 'throttle:materials.crossword.generate'])
    ->name('api.materials.math-crossword.generate');

Route::post('/materials/topic/generate', [ApiMaterialController::class, 'generateTopic'])
    ->middleware(['browser.api', 'throttle:materials.crossword.generate'])
    ->name('api.materials.topic.generate');

Route::post('/presentation/deck', PresentationDeckController::class)
    ->middleware(['browser.api', 'throttle:materials.presentation.generate'])
    ->name('api.presentation.deck.generate');

Route::post('/reading/passages/generate', ReadingPassageController::class)
    ->middleware(['browser.api', 'subscription.active', 'throttle:materials.reading.generate'])
    ->name('api.reading.passages.generate');

Route::patch('/materials/presentation/{savedItem}', [\App\Http\Controllers\Api\V1\PresentationMaterialController::class, 'update'])
    ->middleware(['browser.api', 'throttle:materials.saved'])
    ->whereUuid('savedItem')
    ->name('api.materials.presentation.update');

Route::get('/materials/attempts/{attempt}', [ApiMaterialController::class, 'attemptStatus'])
    ->middleware(['browser.api', 'throttle:materials.attempt.status'])
    ->name('api.materials.attempts.show');

Route::get('/materials/education-catalog', [ApiMaterialController::class, 'educationCatalog'])
    ->middleware(['browser.api', 'throttle:materials.saved'])
    ->name('api.materials.education-catalog');

Route::post('/materials/education-topics', [ApiMaterialController::class, 'storeEducationTopic'])
    ->middleware(['browser.api', 'throttle:materials.saved'])
    ->name('api.materials.education-topic.store');

// The seat stepper and the address selects are read-only and must answer before the
// visitor signs in, so they opt out of `auth` while keeping the feature flag.
Route::get('/pricing/team/quote', TeamQuoteController::class)
    ->withoutMiddleware('auth')
    ->middleware(['organizations.enabled', 'throttle:org.quote'])
    ->name('api.pricing.team.quote');

Route::get('/geo/regions', [GeoController::class, 'regions'])
    ->withoutMiddleware('auth')
    ->middleware(['organizations.enabled', 'throttle:60,1'])
    ->name('api.geo.regions');

Route::get('/geo/regions/{region}/districts', [GeoController::class, 'districts'])
    ->withoutMiddleware('auth')
    ->whereNumber('region')
    ->middleware(['organizations.enabled', 'throttle:60,1'])
    ->name('api.geo.districts');

Route::get('/organizations/{organization}/members', [OrganizationMemberApiController::class, 'index'])
    ->whereUuid('organization')
    ->middleware(['browser.api', 'organizations.enabled', 'throttle:30,1'])
    ->name('api.organizations.members.index');

Route::get('/organizations/{organization}/usage', [OrganizationMemberApiController::class, 'usage'])
    ->whereUuid('organization')
    ->middleware(['browser.api', 'organizations.enabled', 'throttle:30,1'])
    ->name('api.organizations.usage');

Route::get('/organizations/{organization}/seats/quote', [OrganizationMemberApiController::class, 'seatQuote'])
    ->whereUuid('organization')
    ->middleware(['browser.api', 'organizations.enabled', 'throttle:30,1'])
    ->name('api.organizations.seats.quote');

Route::post('/organizations/{organization}/invites', [OrganizationInviteApiController::class, 'store'])
    ->whereUuid('organization')
    ->middleware(['browser.api', 'organizations.enabled', 'impersonation.critical', 'throttle:org.invites'])
    ->name('api.organizations.invites.store');

Route::delete('/organizations/{organization}/invites/{invite}', [OrganizationInviteApiController::class, 'destroy'])
    ->whereUuid('organization')
    ->whereNumber('invite')
    ->middleware(['browser.api', 'organizations.enabled', 'impersonation.critical', 'throttle:20,1'])
    ->name('api.organizations.invites.destroy');

Route::patch('/organizations/{organization}/members/{member}', [OrganizationMemberApiController::class, 'update'])
    ->whereUuid('organization')
    ->whereNumber('member')
    ->middleware(['browser.api', 'organizations.enabled', 'impersonation.critical', 'auth.recent', 'throttle:20,1'])
    ->name('api.organizations.members.update');

Route::delete('/organizations/{organization}/members/{member}', [OrganizationMemberApiController::class, 'destroy'])
    ->whereUuid('organization')
    ->whereNumber('member')
    ->middleware(['browser.api', 'organizations.enabled', 'impersonation.critical', 'auth.recent', 'throttle:20,1'])
    ->name('api.organizations.members.destroy');

<?php

use App\Support\LegacyUsernameRecoverer;

/*
|--------------------------------------------------------------------------
| Recovered legacy usernames
|--------------------------------------------------------------------------
|
| Usernames the legacy site overwrote in place and that `legacy_redirects`
| still resolves through. Handing one to a new account would point every
| recovered `/{name}/{slug}` redirect at whoever took the name, so they join
| the fixed block list in `UsernameService` (owner row O-128).
|
| The list is data, not code: `php artisan legacy:recover-usernames --apply`
| writes `path` from the live rows, and retiring a row drops the name on the
| next run. It is read once at boot and never per request, so no sign-up path
| queries `legacy_usernames` and the migrations carry no ordering constraint.
| Re-run `php artisan config:clear` after a rebuild.
|
*/

$path = env('LEGACY_BLOCK_LIST_PATH', storage_path(LegacyUsernameRecoverer::BLOCK_LIST_PATH));
$names = is_string($path) && is_file($path)
    ? json_decode((string) file_get_contents($path), true)
    : [];

return [
    'path' => $path,
    'reserved' => is_array($names) ? array_values(array_filter($names, 'is_string')) : [],
];

<?php

use App\Support\UploadPolicy;

// Must sort before edugames/games/support config: those files seed their upload
// ceilings from UploadPolicy::configuredImageMaxKb() at load time, which reads
// the value below.
return [
    'image_max_kb' => env(UploadPolicy::IMAGE_MAX_KB_ENV),
];

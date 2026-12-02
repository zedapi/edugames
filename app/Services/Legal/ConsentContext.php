<?php

namespace App\Services\Legal;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ConsentContext
{
    /**
     * @param  array<int, string>|null  $documents  null accepts every configured consent document
     */
    public function __construct(
        public readonly string $acceptedVia,
        public readonly string $locale,
        public readonly ?string $ip = null,
        public readonly ?string $userAgent = null,
        public readonly ?array $documents = null,
    ) {}

    /**
     * @param  array<int, string>|null  $documents
     */
    public static function fromRequest(Request $request, string $acceptedVia, ?array $documents = null): self
    {
        $userAgent = trim((string) $request->userAgent());

        return new self(
            $acceptedVia,
            app()->getLocale(),
            $request->ip(),
            $userAgent === '' ? null : Str::limit($userAgent, 255, ''),
            $documents,
        );
    }
}

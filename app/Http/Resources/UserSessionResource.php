<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserSessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) data_get($this->resource, 'id'),
            'name' => data_get($this->resource, 'name'),
            'platform' => data_get($this->resource, 'platform'),
            'platformLabel' => data_get($this->resource, 'platformLabel'),
            'browser' => data_get($this->resource, 'browser'),
            'browserLabel' => data_get($this->resource, 'browserLabel'),
            'type' => data_get($this->resource, 'type'),
            'isCurrent' => (bool) data_get($this->resource, 'isCurrent'),
            'signedInAt' => data_get($this->resource, 'signedInAt'),
            'signedInLabel' => data_get($this->resource, 'signedInLabel'),
            'lastActiveAt' => data_get($this->resource, 'lastUsedAt'),
            'lastActiveLabel' => data_get($this->resource, 'lastSeenLabel'),
            'lastActiveFullLabel' => data_get($this->resource, 'lastUsedLabel'),
            'locationLabel' => data_get($this->resource, 'locationLabel'),
            'ipAddress' => data_get($this->resource, 'ipAddress'),
        ];
    }
}

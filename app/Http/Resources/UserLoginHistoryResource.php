<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserLoginHistoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'successful' => (bool) data_get($this->resource, 'successful'),
            'statusLabel' => data_get($this->resource, 'statusLabel'),
            'methodLabel' => data_get($this->resource, 'methodLabel'),
            'reasonLabel' => data_get($this->resource, 'reasonLabel'),
            'deviceLabel' => data_get($this->resource, 'deviceLabel'),
            'locationLabel' => data_get($this->resource, 'locationLabel'),
            'isCurrentSession' => (bool) data_get($this->resource, 'isCurrentSession'),
            'createdAt' => data_get($this->resource, 'createdAt'),
            'createdAtLabel' => data_get($this->resource, 'createdAtLabel'),
        ];
    }
}

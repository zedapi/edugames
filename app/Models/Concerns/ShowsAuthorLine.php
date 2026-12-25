<?php

namespace App\Models\Concerns;

trait ShowsAuthorLine
{
    public function authorLine(): string
    {
        $label = $this->authorLabel();

        return $this->owner === null ? $label : (string) __('games.by_author', ['name' => $label]);
    }
}

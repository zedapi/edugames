<?php

use App\Models\AiMaterialAttempt;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('users.{id}.notifications', function (User $user, int $id) {
    return $user->getKey() === $id;
});

Broadcast::channel('support.ticket.{publicId}', function (User $user, string $publicId) {
    $ticket = SupportTicket::query()
        ->where('public_id', $publicId)
        ->first();

    return $ticket && $user->can('view', $ticket);
});

Broadcast::channel('materials.attempt.{publicId}', function (User $user, string $publicId) {
    return AiMaterialAttempt::query()
        ->where('public_id', $publicId)
        ->where('user_id', $user->getKey())
        ->exists();
});

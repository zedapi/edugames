<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\UsernameService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UsernameSuggestionController extends Controller
{
    public function __invoke(Request $request, UsernameService $usernames): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'string', 'max:191'],
        ]);

        $name = trim((string) ($validated['name'] ?? ''));
        $email = trim((string) ($validated['email'] ?? ''));

        if ($name === '' && $email === '') {
            return ApiResponse::success(
                'username_suggested',
                'profile.username_checked',
                [
                    'username' => null,
                ],
            );
        }

        return ApiResponse::success(
            'username_suggested',
            'profile.username_checked',
            [
                'username' => $usernames->suggest($email !== '' ? $email : $name, $name !== '' ? $name : $email),
            ],
        );
    }
}

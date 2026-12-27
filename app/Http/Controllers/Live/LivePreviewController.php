<?php

namespace App\Http\Controllers\Live;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Live\LiveBroadcastService;
use App\Services\Live\LiveSupervisorClient;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class LivePreviewController extends Controller
{
    public function __invoke(Request $request, LiveBroadcastService $broadcast, LiveSupervisorClient $supervisor): Response
    {
        $actor = $request->user();

        abort_unless(
            $actor instanceof User && $actor->hasAdminPermission((string) config('admin.permissions.live_manage')),
            403,
        );
        abort_if($broadcast->active() === null, 404);

        $picture = $supervisor->preview();

        abort_if($picture === null, 404);

        return response($picture, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

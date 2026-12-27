<?php

namespace App\Http\Controllers\Live;

use App\Http\Controllers\Controller;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\Live\LiveBroadcastService;
use App\Services\Live\LiveSupervisorClient;
use App\Support\QueryParam;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class LivePreviewController extends Controller
{
    private const CARD_FILE = 'realtime/live/card.png';

    public function __invoke(Request $request, LiveBroadcastService $broadcast, LiveSupervisorClient $supervisor): Response
    {
        $actor = $request->user();

        abort_unless(
            $actor instanceof User && $actor->hasAdminPermission((string) config('admin.permissions.live_manage')),
            403,
        );
        abort_if($broadcast->active() === null, 404);

        if (QueryParam::string($request, 'shown') === LiveSession::SHOWN_CARD) {
            abort_unless(is_file(base_path(self::CARD_FILE)), 404);

            return $this->picture((string) file_get_contents(base_path(self::CARD_FILE)), 'image/png');
        }

        $picture = $supervisor->preview();

        abort_if($picture === null, 404);

        return $this->picture($picture, 'image/jpeg');
    }

    private function picture(string $bytes, string $type): Response
    {
        return response($bytes, 200, [
            'Content-Type' => $type,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Services\Announcements\AnnouncementService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnnouncementDismissalController extends Controller
{
    public function store(Request $request, Announcement $announcement, AnnouncementService $announcements): JsonResponse
    {
        if (! $announcement->is_dismissible || ! $announcement->isPublished()) {
            return ApiResponse::error(
                'announcement_not_dismissible',
                'dashboard.announcement_dismiss_failed',
                403,
            );
        }

        $announcements->dismiss($request->user(), $announcement);

        return ApiResponse::success(
            'announcement_dismissed',
            'dashboard.announcement_dismissed',
        );
    }
}

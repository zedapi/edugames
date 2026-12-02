<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Baraban\DivideBarabanRosterRequest;
use App\Http\Requests\Baraban\StoreBarabanRosterRequest;
use App\Http\Requests\Baraban\UpdateBarabanRosterRequest;
use App\Models\BarabanRoster;
use App\Services\Audit\UserAuditLogService;
use App\Services\Games\BarabanRosterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BarabanRosterController extends Controller
{
    public function __construct(
        private readonly BarabanRosterService $service,
        private readonly UserAuditLogService $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $rosters = $this->service->rostersForUser($request->user())
            ->map(fn (BarabanRoster $roster): array => $this->service->payload($roster))
            ->values()
            ->all();

        return response()->json([
            'data' => $rosters,
        ]);
    }

    public function store(StoreBarabanRosterRequest $request): JsonResponse
    {
        $roster = $this->service->save($request->user(), $request->validated());
        $this->audit->recordAction($request->user(), 'game.baraban_roster.created', $request, $this->rosterAuditMetadata($roster));

        return response()->json([
            'message' => __('baraban.roster_saved'),
            'data' => $this->service->payload($roster),
        ], 201);
    }

    public function update(UpdateBarabanRosterRequest $request, string $locale, BarabanRoster $roster): JsonResponse
    {
        abort_unless($this->service->canManage($request->user(), $roster), 403);

        $roster = $this->service->save($request->user(), $request->validated(), $roster);
        $this->audit->recordAction($request->user(), 'game.baraban_roster.updated', $request, $this->rosterAuditMetadata($roster));

        return response()->json([
            'message' => __('baraban.roster_saved'),
            'data' => $this->service->payload($roster),
        ]);
    }

    public function destroy(Request $request, string $locale, BarabanRoster $roster): JsonResponse
    {
        abort_unless($this->service->canManage($request->user(), $roster), 403);

        $this->service->delete($roster);
        $this->audit->recordAction($request->user(), 'game.baraban_roster.deleted', $request, $this->rosterAuditMetadata($roster));

        return response()->json([
            'message' => __('baraban.roster_deleted'),
        ]);
    }

    public function divide(DivideBarabanRosterRequest $request, string $locale, BarabanRoster $roster): JsonResponse
    {
        abort_unless($this->service->canManage($request->user(), $roster), 403);

        $groups = $this->service->divide($roster, (int) $request->validated('groups_count'));

        return response()->json([
            'data' => [
                'roster' => $this->service->payload($roster),
                'groups' => $groups,
            ],
        ]);
    }

    private function rosterAuditMetadata(BarabanRoster $roster): array
    {
        return [
            'entity_type' => 'baraban_roster',
            'entity_id' => $roster->getKey(),
            'items_count' => $roster->students_count ?? $roster->students()->count(),
        ];
    }
}

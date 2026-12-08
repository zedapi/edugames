<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Materials\UpdatePresentationMaterialRequest;
use App\Models\SavedItem;
use App\Services\Materials\SavedMaterialService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

class PresentationMaterialController extends Controller
{
    public function __construct(private readonly SavedMaterialService $savedMaterials) {}

    public function update(UpdatePresentationMaterialRequest $request, SavedItem $savedItem): JsonResponse
    {
        $record = $this->savedMaterials->findForUser($request->user(), $savedItem);
        abort_unless($record->item_type === 'presentation', 404);

        $clientTime = Carbon::parse((string) $request->validated('updated_at'))->utc()->startOfSecond();
        $storedTime = $record->updated_at?->copy()->utc()->startOfSecond();
        if ($storedTime === null || ! $clientTime->equalTo($storedTime)) {
            return response()->json([
                'success' => false,
                'message' => __('materials.presentation_conflict'),
                'updated_at' => $record->updated_at?->toIso8601String(),
            ], 409);
        }

        $payload = $this->savedMaterials->rewritePresentationAnswers(
            (array) $record->payload,
            (array) $request->validated('payload'),
        );
        $title = (string) data_get($payload, 'data.deck.slides.0.title', data_get($payload, 'data.title', $record->title));

        $saved = $this->savedMaterials->save(
            $request->user(),
            'presentation',
            $title,
            $payload,
            $record,
            ['visibility' => 'private', 'status' => $record->status],
        );

        return response()->json([
            'success' => true,
            'updated_at' => $saved->updated_at?->toIso8601String(),
            'data' => data_get($saved->payload, 'data'),
        ]);
    }
}

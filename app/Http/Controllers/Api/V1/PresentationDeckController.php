<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use DeckUpstreamException;
use DeckValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class PresentationDeckController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $input = $request->validate([
            'topic' => ['required', 'string', 'max:200'],
            'subject' => ['nullable', 'string', 'max:100'],
            'grade' => ['nullable', 'string', 'max:80'],
            'level' => ['nullable', 'in:school,college,university'],
            'lang' => ['nullable', 'in:uz,ru,en,kg'],
            'brief' => ['nullable', 'string', 'max:600'],
            'theme' => ['nullable', 'string', 'max:40'],
            'images' => ['nullable', 'integer', 'min:0', 'max:10'],
            'slide_count' => ['nullable', 'integer', 'min:8', 'max:20'],
        ]);

        require_once app_path('Services/Presentation/DeckEngine.php');

        try {
            $normalized = deck_normalize_request($input);

            return response()->json(deck_generate($normalized));
        } catch (DeckValidationException $exception) {
            return response()->json([
                'status' => 'error',
                'error_code' => 'VALIDATION_ERROR',
                'error' => $exception->getMessage(),
            ], 422);
        } catch (DeckUpstreamException $exception) {
            report($exception);

            return response()->json([
                'status' => 'error',
                'error_code' => 'UPSTREAM_ERROR',
                'error' => __('materials.errors.ai_failed'),
            ], 502);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'status' => 'error',
                'error_code' => 'INTERNAL_ERROR',
                'error' => __('materials.errors.unexpected'),
            ], 500);
        }
    }
}

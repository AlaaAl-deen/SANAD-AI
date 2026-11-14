<?php

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| All application API routes are versioned under /api/v1. Future modules
| should register their routes inside this versioned group so that the
| version prefix and API middleware remain centralized.
|
*/

Route::prefix('v1')
    ->name('api.v1.')
    ->group(function (): void {
        Route::get('/health', function (): JsonResponse {
            return response()->json([
                'status' => 'ok',
                'version' => 'v1',
            ]);
        })->name('health');
    });

Route::fallback(function (): JsonResponse {
    return response()->json([
        'message' => 'Not Found.',
    ], 404);
});

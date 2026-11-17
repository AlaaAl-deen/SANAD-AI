<?php

use App\Modules\UserManagement\Http\Controllers\CaregiverProfileController;
use App\Modules\UserManagement\Http\Controllers\PatientProfileController;
use App\Modules\UserManagement\Http\Controllers\PersonalProfileController;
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

        Route::middleware(['auth:sanctum', 'account.active', 'profile.complete'])
            ->prefix('me')
            ->name('usermanagement.profile.')
            ->group(function (): void {
                Route::get('/profile', [PersonalProfileController::class, 'show'])->name('show');
                Route::put('/profile', [PersonalProfileController::class, 'update'])->name('update');
                Route::post('/profile/phones', [PersonalProfileController::class, 'addPhone'])->name('phones.store');
                Route::put('/profile/phones/{phoneNumber}', [PersonalProfileController::class, 'updatePhone'])->whereNumber('phoneNumber')->name('phones.update');
                Route::delete('/profile/phones/{phoneNumber}', [PersonalProfileController::class, 'deletePhone'])->whereNumber('phoneNumber')->name('phones.destroy');
            });

        Route::middleware(['auth:sanctum', 'account.active', 'profile.complete'])
            ->prefix('patient-profiles')
            ->name('usermanagement.patients.')
            ->group(function (): void {
                Route::get('/', [PatientProfileController::class, 'index'])->name('index');
                Route::post('/', [PatientProfileController::class, 'storeSelf'])->name('store-self');
                Route::post('/others', [PatientProfileController::class, 'storeOther'])->name('store-other');
                Route::get('/{patientProfile}', [PatientProfileController::class, 'show'])->whereNumber('patientProfile')->name('show');
                Route::put('/{patientProfile}', [PatientProfileController::class, 'update'])->whereNumber('patientProfile')->name('update');
            });

        Route::middleware(['auth:sanctum', 'account.active', 'profile.complete'])
            ->prefix('me/caregiver-profile')
            ->name('usermanagement.caregiver-profile.')
            ->group(function (): void {
                Route::get('/', [CaregiverProfileController::class, 'show'])->name('show');
                Route::post('/', [CaregiverProfileController::class, 'store'])->name('store');
            });
    });

Route::fallback(function (): JsonResponse {
    return response()->json([
        'message' => 'Not Found.',
    ], 404);
});

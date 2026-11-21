<?php

use App\Modules\HealthData\Http\Controllers\HealthDataController;
use Illuminate\Support\Facades\Route;

// PatientDataAccessContract enforces current active-account status for every
// read and write. Avoid account.active here because its session logout flow is
// incompatible with Sanctum's stateless RequestGuard.
Route::prefix('api/v1/patient-profiles/{patientProfile}/health-data')->whereNumber('patientProfile')->name('api.v1.health-data.')->middleware(['auth:sanctum', 'profile.complete'])->group(function (): void {
    Route::get('/', [HealthDataController::class, 'index'])->name('index');
    Route::get('/{type}', [HealthDataController::class, 'history'])->name('history');
    Route::post('/blood-pressure', [HealthDataController::class, 'storePressure'])->name('pressure.store');
    Route::post('/blood-glucose', [HealthDataController::class, 'storeGlucose'])->name('glucose.store');
    Route::get('/{type}/{reading}', [HealthDataController::class, 'show'])->whereNumber('reading')->name('show');
    Route::put('/{type}/{reading}', [HealthDataController::class, 'correct'])->whereNumber('reading')->name('correct');
});

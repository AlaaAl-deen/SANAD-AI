<?php

use App\Modules\HealthData\Http\Controllers\HealthDataController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'account.active', 'profile.complete'])->prefix('patients/{patientProfile}/health-data')->whereNumber('patientProfile')->name('health-data.')->group(function (): void {
    Route::get('/', [HealthDataController::class, 'index'])->name('index');
    Route::get('/{type}', [HealthDataController::class, 'history'])->name('history');
    Route::post('/blood-pressure', [HealthDataController::class, 'storePressure'])->name('pressure.store');
    Route::post('/blood-glucose', [HealthDataController::class, 'storeGlucose'])->name('glucose.store');
    Route::get('/{type}/{reading}', [HealthDataController::class, 'show'])->whereNumber('reading')->name('show');
    Route::put('/{type}/{reading}', [HealthDataController::class, 'correct'])->whereNumber('reading')->name('correct');
});

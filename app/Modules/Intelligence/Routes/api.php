<?php

use App\Modules\Intelligence\Http\Controllers\AnalyticsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', 'auth:sanctum', 'profile.complete'])
    ->prefix('api/v1/patient-profiles/{patientProfile}/analytics')
    ->whereNumber('patientProfile')
    ->name('api.v1.intelligence.analytics.')
    ->post('/', AnalyticsController::class)
    ->name('analyze');

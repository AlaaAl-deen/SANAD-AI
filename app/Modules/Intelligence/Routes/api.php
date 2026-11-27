<?php

use App\Modules\Intelligence\Http\Controllers\AnalyticsController;
use App\Modules\Intelligence\Http\Controllers\AnalyticsReportController;
use App\Modules\Intelligence\Http\Controllers\AssistantConversationController;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', 'auth:sanctum', 'profile.complete'])
    ->prefix('api/v1/patient-profiles/{patientProfile}/analytics')
    ->whereNumber('patientProfile')
    ->name('api.v1.intelligence.analytics.')
    ->post('/', AnalyticsController::class)
    ->name('analyze');

Route::middleware(['api', 'auth:sanctum', 'profile.complete'])
    ->prefix('api/v1/patient-profiles/{patientProfile}/analytics')
    ->whereNumber('patientProfile')
    ->name('api.v1.intelligence.analytics.')
    ->post('/report', AnalyticsReportController::class)
    ->name('report');

Route::middleware(['api', 'auth:sanctum', 'account.active', 'profile.complete'])
    ->prefix('api/v1/patient-profiles/{patientProfile}/assistant')
    ->whereNumber('patientProfile')
    ->name('api.v1.intelligence.assistant.')
    ->post('/', AssistantConversationController::class)
    ->name('conversation');

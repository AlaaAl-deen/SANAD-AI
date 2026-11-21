<?php

use App\Modules\MedicationAdherence\Http\Controllers\DoseOccurrenceController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'account.active', 'profile.complete'])->prefix('api/v1/patient-profiles/{patientProfile}/adherence')->whereNumber('patientProfile')->name('api.v1.adherence.')->group(function (): void {
    Route::get('/doses', [DoseOccurrenceController::class, 'index'])->name('doses.index');
    Route::post('/doses/{dose}/action', [DoseOccurrenceController::class, 'act'])->whereNumber('dose')->name('doses.action');
});

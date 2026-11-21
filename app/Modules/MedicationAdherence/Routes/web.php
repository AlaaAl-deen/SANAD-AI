<?php

use App\Modules\MedicationAdherence\Http\Controllers\DoseOccurrenceController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'account.active', 'profile.complete'])->prefix('patients/{patientProfile}/adherence')->whereNumber('patientProfile')->name('medication-adherence.')->group(function (): void {
    Route::get('/doses', [DoseOccurrenceController::class, 'index'])->name('doses.index');
    Route::post('/doses/{dose}/action', [DoseOccurrenceController::class, 'act'])->whereNumber('dose')->name('doses.action');
});

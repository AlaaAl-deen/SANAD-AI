<?php

use App\Modules\MedicationManagement\Http\Controllers\MedicationController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'account.active', 'profile.complete'])
    ->prefix('patients/{patientProfile}/medications')->whereNumber('patientProfile')->name('medication-management.')
    ->group(function (): void {
        Route::get('/', [MedicationController::class, 'index'])->name('index');
        Route::get('/create', [MedicationController::class, 'create'])->name('create');
        Route::post('/', [MedicationController::class, 'store'])->name('store');
        Route::get('/{medication}/edit', [MedicationController::class, 'edit'])->whereNumber('medication')->name('edit');
        Route::get('/{medication}/history', [MedicationController::class, 'history'])->whereNumber('medication')->name('history');
        Route::get('/{medication}', [MedicationController::class, 'show'])->whereNumber('medication')->name('show');
        Route::put('/{medication}', [MedicationController::class, 'update'])->whereNumber('medication')->name('update');
        Route::put('/{medication}/schedule', [MedicationController::class, 'updateSchedule'])->whereNumber('medication')->name('schedule.update');
        Route::post('/{medication}/complete', [MedicationController::class, 'complete'])->whereNumber('medication')->name('complete');
        Route::post('/{medication}/discontinue', [MedicationController::class, 'discontinue'])->whereNumber('medication')->name('discontinue');
        Route::post('/{medication}/hold', [MedicationController::class, 'hold'])->whereNumber('medication')->name('hold');
        Route::post('/{medication}/resume', [MedicationController::class, 'resume'])->whereNumber('medication')->name('resume');
    });

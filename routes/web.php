<?php

use App\Modules\Identity\Http\Controllers\LoginController;
use App\Modules\Identity\Http\Controllers\PasswordController;
use App\Modules\Identity\Http\Controllers\RegistrationController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'create'])->name('identity.login');
    Route::post('/login', [LoginController::class, 'store'])->name('identity.login.store');
    Route::get('/register', [RegistrationController::class, 'create'])->name('identity.register');
    Route::post('/register', [RegistrationController::class, 'store'])->middleware('throttle:identity-registration')->name('identity.register.store');
    Route::get('/verify-email/{token}', [RegistrationController::class, 'show'])->name('identity.verification.show');
    Route::post('/verify-email/{token}', [RegistrationController::class, 'confirm'])->name('identity.verification.confirm');
    Route::get('/verification-notice', [RegistrationController::class, 'notice'])->name('identity.verification.notice');
    Route::get('/registration/password', [RegistrationController::class, 'passwordCreate'])->name('identity.registration.password.create');
    Route::post('/registration/password', [RegistrationController::class, 'passwordStore'])->name('identity.registration.password.store');
    Route::get('/forgot-password', [PasswordController::class, 'forgotCreate'])->name('identity.password.request');
    Route::post('/forgot-password', [PasswordController::class, 'forgotStore'])->name('identity.password.email');
    Route::get('/reset-password/{token}', [PasswordController::class, 'resetCreate'])->name('identity.password.reset');
    Route::post('/reset-password/{token}', [PasswordController::class, 'resetStore'])->name('identity.password.update');
});

Route::middleware(['auth', 'account.active'])->group(function (): void {
    Route::get('/app', fn () => view('identity::home'))->name('identity.home');
    Route::post('/logout', [LoginController::class, 'destroy'])->name('identity.logout');
    Route::put('/account/password', [PasswordController::class, 'change'])->name('identity.password.change');
    Route::post('/account/logout-all', [PasswordController::class, 'logoutAll'])->name('identity.logout-all');
});

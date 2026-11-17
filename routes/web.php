<?php

use App\Modules\Identity\Http\Controllers\LoginController;
use App\Modules\Identity\Http\Controllers\PasswordController;
use App\Modules\Identity\Http\Controllers\RegistrationController;
use App\Modules\Audit\Http\Controllers\AdministrativeAuditHistoryController;
use App\Modules\UserManagement\Http\Controllers\AdministrativeProfileController;
use App\Modules\UserManagement\Http\Controllers\CaregiverProfileController;
use App\Modules\UserManagement\Http\Controllers\PatientProfileController;
use App\Modules\UserManagement\Http\Controllers\PersonalProfileController;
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

Route::middleware(['auth', 'account.active', 'profile.complete'])->group(function (): void {
    Route::get('/app', fn () => view('identity::home'))->name('identity.home');
    Route::post('/logout', [LoginController::class, 'destroy'])->name('identity.logout');
    Route::put('/account/password', [PasswordController::class, 'change'])->name('identity.password.change');
    Route::post('/account/logout-all', [PasswordController::class, 'logoutAll'])->name('identity.logout-all');

    Route::get('/profile', [PersonalProfileController::class, 'show'])->name('usermanagement.profile.show');
    Route::put('/profile', [PersonalProfileController::class, 'update'])->name('usermanagement.profile.update');
    Route::get('/profile/completion', [PersonalProfileController::class, 'show'])->name('usermanagement.profile.completion.show');
    Route::post('/profile/phones', [PersonalProfileController::class, 'addPhone'])->name('usermanagement.profile.phones.store');
    Route::put('/profile/phones/{phoneNumber}', [PersonalProfileController::class, 'updatePhone'])->whereNumber('phoneNumber')->name('usermanagement.profile.phones.update');
    Route::delete('/profile/phones/{phoneNumber}', [PersonalProfileController::class, 'deletePhone'])->whereNumber('phoneNumber')->name('usermanagement.profile.phones.destroy');

    Route::get('/patients', [PatientProfileController::class, 'index'])->name('usermanagement.patients.index');
    Route::get('/patients/create', [PatientProfileController::class, 'createSelf'])->name('usermanagement.patients.create-self');
    Route::post('/patients', [PatientProfileController::class, 'storeSelf'])->name('usermanagement.patients.store-self');
    Route::get('/patients/others/create', [PatientProfileController::class, 'createOther'])->name('usermanagement.patients.create-other');
    Route::post('/patients/others', [PatientProfileController::class, 'storeOther'])->name('usermanagement.patients.store-other');
    Route::get('/patients/{patientProfile}', [PatientProfileController::class, 'show'])->whereNumber('patientProfile')->name('usermanagement.patients.show');
    Route::put('/patients/{patientProfile}', [PatientProfileController::class, 'update'])->whereNumber('patientProfile')->name('usermanagement.patients.update');

    Route::get('/caregiver-profile', [CaregiverProfileController::class, 'show'])->name('usermanagement.caregiver-profile.show');
    Route::post('/caregiver-profile', [CaregiverProfileController::class, 'store'])->name('usermanagement.caregiver-profile.store');
});

Route::middleware(['auth', 'account.active'])->prefix('admin')->group(function (): void {
    Route::get('/personal-profiles', [AdministrativeProfileController::class, 'searchPersonal'])->name('usermanagement.admin.personal-profiles.index');
    Route::get('/personal-profiles/{profile}', [AdministrativeProfileController::class, 'showPersonal'])->whereNumber('profile')->name('usermanagement.admin.personal-profiles.show');
    Route::delete('/personal-profiles/{profile}/phone-numbers/{phoneNumber}', [AdministrativeProfileController::class, 'deletePhone'])
        ->whereNumber('profile')->whereNumber('phoneNumber')->name('usermanagement.admin.personal-profiles.phones.destroy');

    Route::get('/patient-profiles', [AdministrativeProfileController::class, 'searchPatients'])->name('usermanagement.admin.patient-profiles.index');
    Route::get('/patient-profiles/{patientProfile}', [AdministrativeProfileController::class, 'showPatient'])->whereNumber('patientProfile')->name('usermanagement.admin.patient-profiles.show');

    Route::get('/caregiver-profiles', [AdministrativeProfileController::class, 'searchCaregivers'])->name('usermanagement.admin.caregiver-profiles.index');
    Route::get('/caregiver-profiles/{caregiverProfile}', [AdministrativeProfileController::class, 'showCaregiver'])->whereNumber('caregiverProfile')->name('usermanagement.admin.caregiver-profiles.show');

    Route::get('/audit-history', [AdministrativeAuditHistoryController::class, 'index'])->name('audit.admin.history.index');
});

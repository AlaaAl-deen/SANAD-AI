<?php

use App\Modules\Audit\Http\Controllers\AdministrativeAuditHistoryController;
use App\Modules\CareNetwork\Http\Controllers\CaregiverRequestController;
use App\Modules\CareNetwork\Http\Controllers\CareInvitationController;
use App\Modules\CareNetwork\Http\Controllers\CareRelationshipController;
use App\Modules\Identity\Http\Controllers\LoginController;
use App\Modules\Identity\Http\Controllers\PasswordController;
use App\Modules\Identity\Http\Controllers\RegistrationController;
use App\Modules\Telegram\Http\Controllers\TelegramAccountLinkController;
use App\Modules\Notifications\Http\Controllers\InAppNotificationController;
use App\Modules\UserManagement\Http\Controllers\AdministrativeProfileController;
use App\Modules\UserManagement\Http\Controllers\CaregiverProfileController;
use App\Modules\UserManagement\Http\Controllers\PatientProfileController;
use App\Modules\UserManagement\Http\Controllers\PersonalProfileController;
use App\Application\PatientDirectory\PatientDirectoryController;
use App\Application\CareNetwork\CareNetworkDashboardController;
use App\Application\PatientWorkspace\PatientWorkspaceController;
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
    Route::post('/verify-email/{token}', [RegistrationController::class, 'confirm'])->middleware('throttle:identity-verification')->name('identity.verification.confirm');
    Route::get('/verification-notice', [RegistrationController::class, 'notice'])->name('identity.verification.notice');
    Route::get('/registration/password', [RegistrationController::class, 'passwordCreate'])->name('identity.registration.password.create');
    Route::post('/registration/password', [RegistrationController::class, 'passwordStore'])->middleware('throttle:identity-registration-password')->name('identity.registration.password.store');
    Route::get('/forgot-password', [PasswordController::class, 'forgotCreate'])->name('identity.password.request');
    Route::post('/forgot-password', [PasswordController::class, 'forgotStore'])->middleware('throttle:identity-password-reset')->name('identity.password.email');
    Route::get('/reset-password/{token}', [PasswordController::class, 'resetCreate'])->name('identity.password.reset');
    Route::post('/reset-password/{token}', [PasswordController::class, 'resetStore'])->middleware('throttle:identity-password-reset-confirm')->name('identity.password.update');
});

Route::middleware(['auth', 'account.active', 'profile.complete'])->group(function (): void {
    Route::get('/app', fn () => view('identity::home'))->name('identity.home');
    Route::post('/logout', [LoginController::class, 'destroy'])->name('identity.logout');
    Route::put('/account/password', [PasswordController::class, 'change'])->name('identity.password.change');
    Route::post('/account/logout-all', [PasswordController::class, 'logoutAll'])->name('identity.logout-all');
    Route::get('/notifications', [InAppNotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/{notification}/read', [InAppNotificationController::class, 'markRead'])->whereNumber('notification')->name('notifications.read');
    Route::post('/notifications/read-all', [InAppNotificationController::class, 'markAllRead'])->name('notifications.read-all');

    Route::get('/profile', [PersonalProfileController::class, 'show'])->name('usermanagement.profile.show');
    Route::post('/profile/telegram/link', [TelegramAccountLinkController::class, 'start'])->middleware('throttle:identity-password-reset')->name('telegram.link.start');
    Route::post('/profile/telegram/link/cancel', [TelegramAccountLinkController::class, 'cancel'])->name('telegram.link.cancel');
    Route::delete('/profile/telegram/link', [TelegramAccountLinkController::class, 'unlink'])->name('telegram.link.destroy');
    Route::put('/profile', [PersonalProfileController::class, 'update'])->name('usermanagement.profile.update');
    Route::get('/profile/completion', [PersonalProfileController::class, 'show'])->name('usermanagement.profile.completion.show');
    Route::post('/profile/phones', [PersonalProfileController::class, 'addPhone'])->name('usermanagement.profile.phones.store');
    Route::put('/profile/phones/{phoneNumber}', [PersonalProfileController::class, 'updatePhone'])->whereNumber('phoneNumber')->name('usermanagement.profile.phones.update');
    Route::delete('/profile/phones/{phoneNumber}', [PersonalProfileController::class, 'deletePhone'])->whereNumber('phoneNumber')->name('usermanagement.profile.phones.destroy');

    Route::get('/patients', [PatientDirectoryController::class, 'index'])->middleware('throttle:patient-lookup')->name('usermanagement.patients.index');
    Route::get('/patients/create', [PatientProfileController::class, 'createSelf'])->name('usermanagement.patients.create-self');
    Route::post('/patients', [PatientProfileController::class, 'storeSelf'])->name('usermanagement.patients.store-self');
    Route::get('/patients/others/create', [PatientProfileController::class, 'createOther'])->name('usermanagement.patients.create-other');
    Route::post('/patients/others', [PatientProfileController::class, 'storeOther'])->name('usermanagement.patients.store-other');
    Route::get('/patients/{patientProfile}/workspace', [PatientWorkspaceController::class, 'show'])->whereNumber('patientProfile')->middleware('throttle:patient-lookup')->name('patient-workspace.show');
    Route::get('/patients/{patientProfile}', [PatientProfileController::class, 'show'])->whereNumber('patientProfile')->middleware('throttle:patient-lookup')->name('usermanagement.patients.show');
    Route::put('/patients/{patientProfile}', [PatientProfileController::class, 'update'])->whereNumber('patientProfile')->name('usermanagement.patients.update');

    Route::get('/caregiver-profile', [CaregiverProfileController::class, 'show'])->name('usermanagement.caregiver-profile.show');
    Route::post('/caregiver-profile', [CaregiverProfileController::class, 'store'])->name('usermanagement.caregiver-profile.store');

    Route::get('/care-network/invitations', [CareInvitationController::class, 'incoming'])->middleware('throttle:patient-lookup')->name('care-network.invitations.incoming');
    Route::get('/care-network/relationships', [CareRelationshipController::class, 'index'])->middleware('throttle:patient-lookup')->name('care-network.relationships.index');
    Route::post('/care-network/relationships/{relationship}/terminate', [CareRelationshipController::class, 'terminate'])->whereNumber('relationship')->middleware('throttle:care-network-write')->name('care-network.relationships.terminate');
    Route::get('/care-network/patients', [CareNetworkDashboardController::class, 'index'])->middleware('throttle:patient-lookup')->name('care-network.patients.index');
    Route::get('/care-network/patients/{patientProfile}/invitations', [CareInvitationController::class, 'outgoing'])->whereNumber('patientProfile')->middleware('throttle:patient-lookup')->name('care-network.invitations.outgoing');
    Route::get('/care-network/patients/{patientProfile}/invitations/create', [CareInvitationController::class, 'create'])->whereNumber('patientProfile')->middleware('throttle:patient-lookup')->name('care-network.invitations.create');
    Route::post('/care-network/patients/{patientProfile}/invitations/preview', [CareInvitationController::class, 'preview'])->whereNumber('patientProfile')->middleware('throttle:care-network-create')->name('care-network.invitations.preview');
    Route::get('/care-network/patients/{patientProfile}/invitations/confirm', [CareInvitationController::class, 'confirm'])->whereNumber('patientProfile')->middleware('throttle:patient-lookup')->name('care-network.invitations.confirm');
    Route::post('/care-network/patients/{patientProfile}/invitations', [CareInvitationController::class, 'store'])->whereNumber('patientProfile')->middleware('throttle:care-network-create')->name('care-network.invitations.store');
    Route::post('/care-network/invitations/{invitation}/accept', [CareInvitationController::class, 'accept'])->whereNumber('invitation')->middleware('throttle:care-network-write')->name('care-network.invitations.accept');
    Route::post('/care-network/invitations/{invitation}/reject', [CareInvitationController::class, 'reject'])->whereNumber('invitation')->middleware('throttle:care-network-write')->name('care-network.invitations.reject');
    Route::post('/care-network/invitations/{invitation}/cancel', [CareInvitationController::class, 'cancel'])->whereNumber('invitation')->middleware('throttle:care-network-write')->name('care-network.invitations.cancel');

    Route::get('/care-network/requests/create', [CaregiverRequestController::class, 'create'])->middleware('throttle:patient-lookup')->name('care-network.requests.create');
    Route::post('/care-network/requests', [CaregiverRequestController::class, 'store'])->middleware('throttle:care-network-create')->name('care-network.requests.store');
    Route::get('/care-network/requests/incoming', [CaregiverRequestController::class, 'incoming'])->middleware('throttle:patient-lookup')->name('care-network.requests.incoming');
    Route::post('/care-network/requests/{connectionRequest}/accept', [CaregiverRequestController::class, 'accept'])->whereNumber('connectionRequest')->middleware('throttle:care-network-write')->name('care-network.requests.accept');
    Route::post('/care-network/requests/{connectionRequest}/reject', [CaregiverRequestController::class, 'reject'])->whereNumber('connectionRequest')->middleware('throttle:care-network-write')->name('care-network.requests.reject');
    Route::post('/care-network/requests/cancel', [CaregiverRequestController::class, 'cancel'])->middleware('throttle:care-network-write')->name('care-network.requests.cancel');
});

Route::middleware(['auth', 'account.active'])->prefix('admin')->group(function (): void {
    Route::get('/personal-profiles', [AdministrativeProfileController::class, 'searchPersonal'])->middleware('throttle:patient-lookup')->name('usermanagement.admin.personal-profiles.index');
    Route::get('/personal-profiles/{profile}', [AdministrativeProfileController::class, 'showPersonal'])->whereNumber('profile')->middleware('throttle:patient-lookup')->name('usermanagement.admin.personal-profiles.show');
    Route::delete('/personal-profiles/{profile}/phone-numbers/{phoneNumber}', [AdministrativeProfileController::class, 'deletePhone'])
        ->whereNumber('profile')->whereNumber('phoneNumber')->name('usermanagement.admin.personal-profiles.phones.destroy');

    Route::get('/patient-profiles', [AdministrativeProfileController::class, 'searchPatients'])->middleware('throttle:patient-lookup')->name('usermanagement.admin.patient-profiles.index');
    Route::get('/patient-profiles/{patientProfile}', [AdministrativeProfileController::class, 'showPatient'])->whereNumber('patientProfile')->middleware('throttle:patient-lookup')->name('usermanagement.admin.patient-profiles.show');

    Route::get('/caregiver-profiles', [AdministrativeProfileController::class, 'searchCaregivers'])->middleware('throttle:patient-lookup')->name('usermanagement.admin.caregiver-profiles.index');
    Route::get('/caregiver-profiles/{caregiverProfile}', [AdministrativeProfileController::class, 'showCaregiver'])->whereNumber('caregiverProfile')->middleware('throttle:patient-lookup')->name('usermanagement.admin.caregiver-profiles.show');

    Route::get('/audit-history', [AdministrativeAuditHistoryController::class, 'index'])->name('audit.admin.history.index');
});

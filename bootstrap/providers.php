<?php

use App\Modules\AccessControl\Providers\AccessControlServiceProvider;
use App\Modules\Audit\Providers\AuditServiceProvider;
use App\Modules\CareNetwork\Providers\CareNetworkServiceProvider;
use App\Modules\HealthData\Providers\HealthDataServiceProvider;
use App\Modules\Identity\Providers\IdentityServiceProvider;
use App\Modules\Intelligence\Providers\IntelligenceServiceProvider;
use App\Modules\MedicationAdherence\Providers\MedicationAdherenceServiceProvider;
use App\Modules\MedicationManagement\Providers\MedicationManagementServiceProvider;
use App\Modules\Notifications\Providers\NotificationsServiceProvider;
use App\Modules\Telegram\Providers\TelegramServiceProvider;
use App\Modules\UserManagement\Providers\UserManagementServiceProvider;
use App\Providers\AppServiceProvider;
use App\Shared\UI\Providers\SharedUiServiceProvider;

return [
    AppServiceProvider::class,
    SharedUiServiceProvider::class,
    AuditServiceProvider::class,
    AccessControlServiceProvider::class,
    NotificationsServiceProvider::class,
    TelegramServiceProvider::class,
    IdentityServiceProvider::class,
    UserManagementServiceProvider::class,
    CareNetworkServiceProvider::class,
    HealthDataServiceProvider::class,
    IntelligenceServiceProvider::class,
    MedicationManagementServiceProvider::class,
    MedicationAdherenceServiceProvider::class,
];

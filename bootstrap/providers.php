<?php

use App\Modules\AccessControl\Providers\AccessControlServiceProvider;
use App\Modules\Audit\Providers\AuditServiceProvider;
use App\Modules\CareNetwork\Providers\CareNetworkServiceProvider;
use App\Modules\Identity\Providers\IdentityServiceProvider;
use App\Modules\Notifications\Providers\NotificationsServiceProvider;
use App\Modules\UserManagement\Providers\UserManagementServiceProvider;
use App\Providers\AppServiceProvider;
use App\Shared\UI\Providers\SharedUiServiceProvider;

return [
    AppServiceProvider::class,
    SharedUiServiceProvider::class,
    AuditServiceProvider::class,
    AccessControlServiceProvider::class,
    NotificationsServiceProvider::class,
    IdentityServiceProvider::class,
    UserManagementServiceProvider::class,
    CareNetworkServiceProvider::class,
];

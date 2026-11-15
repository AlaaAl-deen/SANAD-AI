<?php

use App\Modules\Audit\Providers\AuditServiceProvider;
use App\Modules\Identity\Providers\IdentityServiceProvider;
use App\Modules\Notifications\Providers\NotificationsServiceProvider;
use App\Providers\AppServiceProvider;
use App\Shared\UI\Providers\SharedUiServiceProvider;

return [
    AppServiceProvider::class,
    SharedUiServiceProvider::class,
    AuditServiceProvider::class,
    NotificationsServiceProvider::class,
    IdentityServiceProvider::class,
];

<?php

namespace Tests\Feature\UserManagement;

use App\Modules\UserManagement\Providers\UserManagementServiceProvider;
use Tests\TestCase;

class UserManagementFoundationTest extends TestCase
{
    public function test_module_provider_is_registered_and_loaded(): void
    {
        $providers = require base_path('bootstrap/providers.php');

        $this->assertContains(UserManagementServiceProvider::class, $providers);
        $this->assertTrue($this->app->providerIsLoaded(UserManagementServiceProvider::class));
    }
}

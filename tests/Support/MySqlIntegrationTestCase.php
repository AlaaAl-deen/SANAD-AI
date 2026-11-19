<?php

namespace Tests\Support;

use Illuminate\Foundation\Application;
use Tests\TestCase;

abstract class MySqlIntegrationTestCase extends TestCase
{
    public function createApplication(): Application
    {
        $application = parent::createApplication();
        if (env('SANAD_MYSQL_TESTING') === '1' || config('database.default') !== 'sqlite') {
            MySqlTestDatabaseGuard::assertApplicationConfiguration();
        }

        return $application;
    }
}

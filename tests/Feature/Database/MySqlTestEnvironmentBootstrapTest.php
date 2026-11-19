<?php

namespace Tests\Feature\Database;

use Tests\Support\MySqlIntegrationTestCase;

class MySqlTestEnvironmentBootstrapTest extends MySqlIntegrationTestCase
{
    public function test_laravel_bootstraps_the_named_isolated_connection_without_opening_it(): void
    {
        if (config('database.default') !== 'mysql_testing') {
            $this->markTestSkipped('Run with phpunit.mysql.xml to validate the isolated MySQL connection bootstrap.');
        }

        $this->assertSame('mysql_testing', config('database.default'));
        $this->assertSame('mysql', config('database.connections.mysql_testing.driver'));
        $this->assertSame('sanad_ai_test', config('database.connections.mysql_testing.database'));
        $this->assertNotSame('sanad_ai_dev', config('database.connections.mysql_testing.database'));
    }
}

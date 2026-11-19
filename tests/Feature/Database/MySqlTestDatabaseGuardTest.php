<?php

namespace Tests\Feature\Database;

use LogicException;
use Tests\Support\MySqlTestDatabaseGuard;
use Tests\TestCase;

class MySqlTestDatabaseGuardTest extends TestCase
{
    public function test_default_phpunit_suite_uses_sqlite_in_memory(): void
    {
        if (config('database.default') === 'mysql_testing') {
            $this->markTestSkipped('The dedicated MySQL configuration intentionally selects mysql_testing.');
        }

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    public function test_guard_accepts_only_the_explicit_isolated_mysql_test_configuration(): void
    {
        MySqlTestDatabaseGuard::assertSafeConfiguration(
            defaultConnection: 'mysql_testing',
            connection: [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => '3306',
                'database' => 'sanad_ai_test',
                'username' => 'sanad_ai_test_runner',
                'password' => 'TEST_ONLY_NOT_A_CREDENTIAL',
            ],
            normalMysqlDatabase: 'sanad_ai_dev',
            environment: [
                'SANAD_MYSQL_TESTING' => '1',
                'MYSQL_TEST_DB_HOST' => '127.0.0.1',
                'MYSQL_TEST_DB_PORT' => '3306',
                'MYSQL_TEST_DB_DATABASE' => 'sanad_ai_test',
                'MYSQL_TEST_DB_USERNAME' => 'sanad_ai_test_runner',
                'MYSQL_TEST_DB_PASSWORD' => 'TEST_ONLY_NOT_A_CREDENTIAL',
            ],
        );

        $this->assertTrue(true);
    }

    public function test_guard_rejects_development_database_and_incomplete_configuration(): void
    {
        $connection = [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => '3306',
            'database' => 'sanad_ai_dev',
            'username' => 'test-user',
            'password' => 'TEST_ONLY_NOT_A_CREDENTIAL',
        ];
        $environment = [
            'SANAD_MYSQL_TESTING' => '1',
            'MYSQL_TEST_DB_HOST' => '127.0.0.1',
            'MYSQL_TEST_DB_PORT' => '3306',
            'MYSQL_TEST_DB_DATABASE' => 'sanad_ai_dev',
            'MYSQL_TEST_DB_USERNAME' => 'test-user',
            'MYSQL_TEST_DB_PASSWORD' => 'TEST_ONLY_NOT_A_CREDENTIAL',
        ];

        try {
            MySqlTestDatabaseGuard::assertSafeConfiguration('mysql_testing', $connection, 'sanad_ai_dev', $environment);
            $this->fail('The guard must reject the development database name.');
        } catch (LogicException $exception) {
            $this->assertSame('Unsafe MySQL test database configuration.', $exception->getMessage());
        }

        $connection['database'] = 'sanad_ai_test';
        $environment['MYSQL_TEST_DB_DATABASE'] = 'sanad_ai_test';
        unset($environment['MYSQL_TEST_DB_PASSWORD']);

        try {
            MySqlTestDatabaseGuard::assertSafeConfiguration('mysql_testing', $connection, 'sanad_ai_dev', $environment);
            $this->fail('The guard must fail closed when required credentials are absent.');
        } catch (LogicException $exception) {
            $this->assertSame('Required isolated MySQL test configuration is missing or inconsistent.', $exception->getMessage());
        }
    }

    public function test_guard_rejects_an_unexpected_database_name(): void
    {
        $connection = [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => '3306',
            'database' => 'sanad_ai_other',
            'username' => 'test-user',
            'password' => 'TEST_ONLY_NOT_A_CREDENTIAL',
        ];
        $environment = [
            'SANAD_MYSQL_TESTING' => '1',
            'MYSQL_TEST_DB_HOST' => '127.0.0.1',
            'MYSQL_TEST_DB_PORT' => '3306',
            'MYSQL_TEST_DB_DATABASE' => 'sanad_ai_other',
            'MYSQL_TEST_DB_USERNAME' => 'test-user',
            'MYSQL_TEST_DB_PASSWORD' => 'TEST_ONLY_NOT_A_CREDENTIAL',
        ];

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Unsafe MySQL test database configuration.');

        MySqlTestDatabaseGuard::assertSafeConfiguration('mysql_testing', $connection, 'sanad_ai_dev', $environment);
    }

    public function test_guard_rejects_a_non_local_database_host(): void
    {
        $connection = [
            'driver' => 'mysql',
            'host' => 'db.example.test',
            'port' => '3306',
            'database' => 'sanad_ai_test',
            'username' => 'test-user',
            'password' => 'TEST_ONLY_NOT_A_CREDENTIAL',
        ];
        $environment = [
            'SANAD_MYSQL_TESTING' => '1',
            'MYSQL_TEST_DB_HOST' => 'db.example.test',
            'MYSQL_TEST_DB_PORT' => '3306',
            'MYSQL_TEST_DB_DATABASE' => 'sanad_ai_test',
            'MYSQL_TEST_DB_USERNAME' => 'test-user',
            'MYSQL_TEST_DB_PASSWORD' => 'TEST_ONLY_NOT_A_CREDENTIAL',
        ];

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The MySQL integration test target is not permitted.');

        MySqlTestDatabaseGuard::assertSafeConfiguration('mysql_testing', $connection, 'sanad_ai_dev', $environment);
    }
}

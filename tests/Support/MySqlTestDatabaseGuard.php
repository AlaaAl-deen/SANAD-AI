<?php

namespace Tests\Support;

use LogicException;

final class MySqlTestDatabaseGuard
{
    public const DATABASE = 'sanad_ai_test';

    /**
     * @param  array<string, mixed>  $connection
     * @param  array<string, mixed>  $environment
     */
    public static function assertSafeConfiguration(
        string $defaultConnection,
        array $connection,
        ?string $normalMysqlDatabase,
        array $environment,
    ): void {
        if (($environment['SANAD_MYSQL_TESTING'] ?? null) !== '1'
            || $defaultConnection !== 'mysql_testing'
            || ($connection['driver'] ?? null) !== 'mysql'
            || ($connection['database'] ?? null) !== self::DATABASE
            || $normalMysqlDatabase === self::DATABASE) {
            throw new LogicException('Unsafe MySQL test database configuration.');
        }

        foreach ([
            'MYSQL_TEST_DB_HOST' => 'host',
            'MYSQL_TEST_DB_PORT' => 'port',
            'MYSQL_TEST_DB_DATABASE' => 'database',
            'MYSQL_TEST_DB_USERNAME' => 'username',
            'MYSQL_TEST_DB_PASSWORD' => 'password',
        ] as $environmentKey => $connectionKey) {
            $value = $environment[$environmentKey] ?? null;
            if (! is_string($value) || trim($value) === '' || (string) ($connection[$connectionKey] ?? '') !== $value) {
                throw new LogicException('Required isolated MySQL test configuration is missing or inconsistent.');
            }
        }

        if (! ctype_digit((string) $environment['MYSQL_TEST_DB_PORT'])
            || (int) $environment['MYSQL_TEST_DB_PORT'] < 1
            || (int) $environment['MYSQL_TEST_DB_PORT'] > 65535
            || $environment['MYSQL_TEST_DB_DATABASE'] !== self::DATABASE
            || ! in_array(strtolower((string) $environment['MYSQL_TEST_DB_HOST']), ['127.0.0.1', 'localhost', '::1'], true)) {
            throw new LogicException('The MySQL integration test target is not permitted.');
        }
    }

    public static function assertApplicationConfiguration(): void
    {
        $environment = [];
        foreach ([
            'SANAD_MYSQL_TESTING',
            'MYSQL_TEST_DB_HOST',
            'MYSQL_TEST_DB_PORT',
            'MYSQL_TEST_DB_DATABASE',
            'MYSQL_TEST_DB_USERNAME',
            'MYSQL_TEST_DB_PASSWORD',
        ] as $key) {
            $value = env($key);
            $environment[$key] = is_string($value) ? $value : null;
        }

        self::assertSafeConfiguration(
            defaultConnection: (string) config('database.default'),
            connection: (array) config('database.connections.mysql_testing', []),
            normalMysqlDatabase: config('database.connections.mysql.database'),
            environment: $environment,
        );
    }

    public static function assertConnectionUsesTestingConfiguration(string $connectionName): void
    {
        self::assertApplicationConfiguration();

        $connection = (array) config("database.connections.{$connectionName}", []);
        $testingConnection = (array) config('database.connections.mysql_testing', []);

        foreach (['driver', 'host', 'port', 'database', 'username', 'password'] as $key) {
            if (($connection[$key] ?? null) !== ($testingConnection[$key] ?? null)) {
                throw new LogicException('Auxiliary MySQL test connection does not match the isolated test connection.');
            }
        }

        if (($connection['url'] ?? null) !== null || ($connection['unix_socket'] ?? null) !== null) {
            throw new LogicException('Auxiliary MySQL test connection contains an alternate connection target.');
        }
    }
}

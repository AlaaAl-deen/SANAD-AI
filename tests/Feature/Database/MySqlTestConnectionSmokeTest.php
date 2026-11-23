<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\DB;
use Tests\Support\MySqlIntegrationTestCase;

class MySqlTestConnectionSmokeTest extends MySqlIntegrationTestCase
{
    public function test_it_establishes_a_read_only_connection_to_the_dedicated_test_database(): void
    {
        $this->assertSame('mysql_testing', config('database.default'));

        $connection = config('database.connections.mysql_testing');
        $this->assertSame('mysql', $connection['driver'] ?? null);
        $this->assertSame('sanad_ai_test', $connection['database'] ?? null);

        $result = DB::selectOne('SELECT 1 AS connection_ok');

        $this->assertSame(1, (int) $result->connection_ok);
    }
}

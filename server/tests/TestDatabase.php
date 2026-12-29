<?php

namespace Tests;

use Illuminate\Foundation\Application;
use RuntimeException;

final class TestDatabase
{
    public static function verify(Application $app): void
    {
        $mysql = $app['config']['database.connections.mysql'];

        if ($app->configurationIsCached() || ! $app->environment('testing') || $app['config']['app.env'] !== 'testing'
            || $app['config']['database.default'] !== 'mysql' || $mysql['driver'] !== 'mysql'
            || filled($mysql['url']) || filled($mysql['unix_socket'])
            || $mysql['host'] !== '127.0.0.1' || ! ctype_digit((string) $mysql['port'])
            || $mysql['username'] !== 'riders_test'
            || $mysql['database'] !== 'riders_testing') {
            throw new RuntimeException('Unsafe test database configuration. Use uncached testing settings and the dedicated riders_test account on loopback MySQL (riders_testing only).');
        }

        // Check the write connection, including any overrides applied by the driver.
        $target = $app['db']->connection()->selectOne(
            'SELECT DATABASE() AS db, VERSION() AS version, @@session.time_zone AS tz', [], false
        );
        if ($target->db !== 'riders_testing' || ! str_starts_with($target->version, '8.4.') || $target->tz !== '+00:00') {
            throw new RuntimeException('Tests require the disposable riders_testing schema on MySQL 8.4 in UTC.');
        }
    }
}

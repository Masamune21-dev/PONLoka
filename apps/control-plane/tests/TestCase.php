<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        $db = $app['db']->connection();
        $safe = ($db->getDriverName() === 'sqlite' && $db->getDatabaseName() === ':memory:')
           || ($db->getDriverName() === 'pgsql' && $db->getDatabaseName() === 'kv_test' && str_starts_with($db->getConfig('host'), '/tmp/kvtestdb'));
        if (! $app->environment('testing') || ! $safe) {
            throw new \LogicException('Use an isolated test database.');
        }

        return $app;
    }
}

<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Stop the run before any test touches data it does not own. The tests must use the in-memory database
     * (phpunit.xml), never the dev database file that the local app on port 8101 uses. This runs before the
     * RefreshDatabase trait migrates anything.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $connection = (string) $app['config']->get('database.default');
        $database = (string) $app['config']->get('database.connections.'.$connection.'.database');
        if ($connection !== 'sqlite' || $database !== ':memory:') {
            throw new \RuntimeException('Tests must use the in-memory SQLite database, not "'.$database.'". Check phpunit.xml.');
        }

        return $app;
    }
}

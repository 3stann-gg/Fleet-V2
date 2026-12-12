<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Create the application and apply the test-isolation safeguards before any
     * test trait (such as RefreshDatabase) can open a database connection.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $this->protectTestEnvironment($app);

        return $app;
    }

    /**
     * Apply the ordinary suite's in-memory SQLite safeguards. Only the disposable MySQL
     * concurrency base case overrides this, with TestEnvironmentGuard::protectDisposableMySql().
     */
    protected function protectTestEnvironment(Application $app): void
    {
        TestEnvironmentGuard::protect($app);
    }
}

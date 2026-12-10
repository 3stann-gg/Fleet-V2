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

        TestEnvironmentGuard::protect($app);

        return $app;
    }
}

<?php

namespace Tests;

use App\Models\Driver;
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
     * Drivers created through the model are compliant with the driver criteria unless a test
     * sets the attribute itself, including to null. Tests of the criteria pass explicit values.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Driver::creating(function (Driver $driver): void {
            $attributes = $driver->getAttributes();

            if (! array_key_exists('medical_certificate_expiry', $attributes)) {
                $driver->medical_certificate_expiry = now()->addYears(5)->toDateString();
            }

            if (! array_key_exists('driving_since', $attributes)) {
                $driver->driving_since = now()->subYears(10)->toDateString();
            }
        });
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

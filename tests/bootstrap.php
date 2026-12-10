<?php

use Tests\TestEnvironmentGuard;

$cachePrefix = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fleet-pest-'.bin2hex(random_bytes(8));

$_SERVER['APP_CONFIG_CACHE'] = $cachePrefix.'-config.php';
$_SERVER['APP_ROUTES_CACHE'] = $cachePrefix.'-routes.php';

require_once dirname(__DIR__).'/vendor/autoload.php';

// PHPUnit has already applied phpunit.xml at this point. Stop the ordinary suite
// before Laravel boots or any database is opened if the environment is unsafe.
TestEnvironmentGuard::assertProcessEnvironment($_SERVER);
TestEnvironmentGuard::recordRunStart();

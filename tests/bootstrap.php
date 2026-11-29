<?php

$cachePrefix = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fleet-pest-'.bin2hex(random_bytes(8));

$_SERVER['APP_CONFIG_CACHE'] = $cachePrefix.'-config.php';
$_SERVER['APP_ROUTES_CACHE'] = $cachePrefix.'-routes.php';

require_once dirname(__DIR__).'/vendor/autoload.php';

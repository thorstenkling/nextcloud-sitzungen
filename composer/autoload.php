<?php

declare(strict_types=1);

// Nextcloud core automatically includes <app>/composer/autoload.php when
// loading the app (see OC\App\AppManager::registerAutoloading). This file
// pulls in the composer vendor autoloader (e.g. dompdf) when the
// dependencies have been installed via `composer install`.
$vendorAutoload = __DIR__ . '/../vendor/autoload.php';
if (file_exists($vendorAutoload)) {
	require_once $vendorAutoload;
}

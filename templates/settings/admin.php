<?php

declare(strict_types=1);

use OCP\Util;

Util::addScript(OCA\Sitzungen\AppInfo\Application::APP_ID, OCA\Sitzungen\AppInfo\Application::APP_ID . '-settings');
Util::addStyle(OCA\Sitzungen\AppInfo\Application::APP_ID, OCA\Sitzungen\AppInfo\Application::APP_ID . '-settings');

?>

<div id="sitzungen-settings"></div>

<?php

declare(strict_types=1);

use OCP\Util;

Util::addScript(OCA\Sitzungen\AppInfo\Application::APP_ID, OCA\Sitzungen\AppInfo\Application::APP_ID . '-main');
Util::addStyle(OCA\Sitzungen\AppInfo\Application::APP_ID, OCA\Sitzungen\AppInfo\Application::APP_ID . '-main');

?>

<div id="sitzungen"></div>

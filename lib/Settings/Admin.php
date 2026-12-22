<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Settings;

use OCA\Sitzungen\AppInfo\Application;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Settings\ISettings;

class Admin implements ISettings {
	#[\Override]
	public function getForm(): TemplateResponse {
		return new TemplateResponse(Application::APP_ID, 'settings/admin');
	}

	#[\Override]
	public function getSection(): string {
		return 'sitzungen';
	}

	#[\Override]
	public function getPriority(): int {
		return 10;
	}
}

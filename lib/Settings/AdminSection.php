<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Settings;

use OCA\Sitzungen\AppInfo\Application;
use OCP\IURLGenerator;
use OCP\Settings\IIconSection;

class AdminSection implements IIconSection {
	public function __construct(
		private IURLGenerator $urlGenerator,
	) {
	}

	#[\Override]
	public function getID(): string {
		return 'sitzungen';
	}

	#[\Override]
	public function getName(): string {
		return 'Sitzungen';
	}

	#[\Override]
	public function getPriority(): int {
		return 75;
	}

	#[\Override]
	public function getIcon(): string {
		return $this->urlGenerator->imagePath(Application::APP_ID, 'app.svg');
	}
}

<?php

declare(strict_types=1);

namespace OCA\Sitzungen\AppInfo;

use OCA\Sitzungen\Notification\Notifier;
use OCA\Sitzungen\Service\ProtocolPdfService;
use OCA\Sitzungen\Service\RoleService;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\IAppConfig;

class Application extends App implements IBootstrap {
	public const APP_ID = 'sitzungen';

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerNotifierService(Notifier::class);
	}

	public function boot(IBootContext $context): void {
		$context->injectFn(function (IAppConfig $appConfig): void {
			// Persist the default role group IDs so admins can see and change them
			if (!$appConfig->hasKey(self::APP_ID, RoleService::CONFIG_CHAIR_GROUP)) {
				$appConfig->setValueString(self::APP_ID, RoleService::CONFIG_CHAIR_GROUP, RoleService::DEFAULT_CHAIR_GROUP);
			}
			if (!$appConfig->hasKey(self::APP_ID, RoleService::CONFIG_MEMBER_GROUP)) {
				$appConfig->setValueString(self::APP_ID, RoleService::CONFIG_MEMBER_GROUP, RoleService::DEFAULT_MEMBER_GROUP);
			}
			if (!$appConfig->hasKey(self::APP_ID, ProtocolPdfService::CONFIG_PDF_FOLDER)) {
				$appConfig->setValueString(self::APP_ID, ProtocolPdfService::CONFIG_PDF_FOLDER, ProtocolPdfService::FOLDER_NAME);
			}
		});
	}
}

<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Notification;

use OCA\Sitzungen\AppInfo\Application;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;

/**
 * Translates sitzungen notifications into displayable form.
 */
class Notifier implements INotifier {
	public function __construct(
		private IFactory $l10nFactory,
	) {
	}

	#[\Override]
	public function getID(): string {
		return Application::APP_ID;
	}

	#[\Override]
	public function getName(): string {
		return 'Sitzungen';
	}

	#[\Override]
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw new \InvalidArgumentException('Notification is not from sitzungen');
		}

		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);

		switch ($notification->getSubject()) {
			case 'agenda_finalized':
				$parameters = $notification->getSubjectParameters();
				$notification->setParsedSubject(
					$l->t('The agenda for the meeting "%s" has been finalized', [
						$parameters['title'] ?? '',
					])
				);
				break;
			default:
				throw new \InvalidArgumentException('Unknown subject');
		}

		return $notification;
	}
}

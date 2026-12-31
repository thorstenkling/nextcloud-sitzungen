<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\AppInfo\Application;
use OCA\Sitzungen\Db\MeetingMapper;
use OCA\Sitzungen\Db\MeetingType;
use OCA\Sitzungen\Db\MeetingTypeMapper;
use OCA\Sitzungen\Db\TypeItem;
use OCA\Sitzungen\Db\TypeItemMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use OCP\IGroupManager;

/**
 * Configuration of the app: board groups, PDF folder, agenda e-mail
 * template and meeting types with their default agenda items and
 * default location.
 *
 * Permission checks happen in the controllers: the scalar settings
 * (groups, PDF folder, agenda e-mail) are admin-only, the meeting type
 * configuration is additionally available to chair group members
 * (in-app "Einstellungen" page); the board-facing type list is gated
 * via RoleService.
 */
class SettingsService {
	public const CONFIG_AGENDA_MAIL_SUBJECT = 'agendaMailSubject';
	public const CONFIG_AGENDA_MAIL_BODY = 'agendaMailBody';

	public const DEFAULT_AGENDA_MAIL_SUBJECT = 'Tagesordnung der Sitzung „{title}“';
	public const DEFAULT_AGENDA_MAIL_BODY = "Hallo {name},\n\ndie Tagesordnung der Sitzung „{title}“ wurde versendet.\n\nBeginn: {date}\n{locationLine}\n\nSitzung öffnen: {url}\n\n— Diese E-Mail wurde automatisch vom Nextcloud-Modul „Sitzungen“ versendet.";

	/** Placeholders usable in the agenda mail subject and body */
	public const AGENDA_MAIL_PLACEHOLDERS = ['name', 'sendername', 'title', 'date', 'location', 'locationLine', 'url'];

	public function __construct(
		private IAppConfig $appConfig,
		private IGroupManager $groupManager,
		private MeetingTypeMapper $meetingTypeMapper,
		private TypeItemMapper $typeItemMapper,
		private MeetingMapper $meetingMapper,
		private RoleService $roleService,
		private RichTextSanitizer $richTextSanitizer,
	) {
	}

	public function getPdfFolder(): string {
		$folder = trim($this->appConfig->getValueString(
			Application::APP_ID,
			ProtocolPdfService::CONFIG_PDF_FOLDER,
			ProtocolPdfService::FOLDER_NAME,
		));

		return $folder !== '' ? trim($folder, '/') : ProtocolPdfService::FOLDER_NAME;
	}

	public function getAgendaMailSubject(): string {
		$subject = trim($this->appConfig->getValueString(
			Application::APP_ID,
			self::CONFIG_AGENDA_MAIL_SUBJECT,
			'',
		));

		return $subject !== '' ? $subject : self::DEFAULT_AGENDA_MAIL_SUBJECT;
	}

	public function getAgendaMailBody(): string {
		$body = $this->appConfig->getValueString(
			Application::APP_ID,
			self::CONFIG_AGENDA_MAIL_BODY,
			'',
		);

		return trim($body) !== '' ? $body : self::DEFAULT_AGENDA_MAIL_BODY;
	}

	/**
	 * Saves the agenda e-mail template (subject + plain-text body).
	 * Admin-only, enforced in the controller.
	 *
	 * @return array<string, mixed> the full settings array
	 * @throws \InvalidArgumentException
	 * @throws \OCP\DB\Exception
	 */
	public function saveAgendaMail(string $subject, string $body): array {
		$subject = trim($subject);
		$body = trim($body);
		if ($subject === '' || mb_strlen($subject) > 256) {
			throw new \InvalidArgumentException('Ungültiger E-Mail-Betreff');
		}
		if ($body === '' || mb_strlen($body) > 8192) {
			throw new \InvalidArgumentException('Ungültiger E-Mail-Text');
		}
		foreach ([$subject, $body] as $text) {
			if (preg_match_all('/\{([a-zA-Z]+)\}/', $text, $matches) > 0) {
				$unknown = array_diff(array_unique($matches[1]), self::AGENDA_MAIL_PLACEHOLDERS);
				if ($unknown !== []) {
					throw new \InvalidArgumentException(
						'Unbekannte Platzhalter: '
						. implode(', ', array_map(static fn (string $p): string => '{' . $p . '}', $unknown))
						. '. Erlaubt sind: '
						. implode(', ', array_map(static fn (string $p): string => '{' . $p . '}', self::AGENDA_MAIL_PLACEHOLDERS))
					);
				}
			}
		}

		$this->appConfig->setValueString(Application::APP_ID, self::CONFIG_AGENDA_MAIL_SUBJECT, $subject);
		$this->appConfig->setValueString(Application::APP_ID, self::CONFIG_AGENDA_MAIL_BODY, $body);

		return $this->getSettings();
	}

	/**
	 * @return array{chairGroup: string, memberGroup: string, pdfFolder: string, agendaMailSubject: string, agendaMailBody: string, groups: array<int, array{id: string, displayName: string}>, types: array<int, array<string, mixed>>}
	 * @throws \OCP\DB\Exception
	 */
	public function getSettings(): array {
		$groups = [];
		foreach ($this->groupManager->search('') as $group) {
			$groups[] = [
				'id' => $group->getGID(),
				'displayName' => $group->getDisplayName(),
			];
		}

		return [
			'chairGroup' => $this->roleService->getChairGroupId(),
			'memberGroup' => $this->roleService->getMemberGroupId(),
			'pdfFolder' => $this->getPdfFolder(),
			'agendaMailSubject' => $this->getAgendaMailSubject(),
			'agendaMailBody' => $this->getAgendaMailBody(),
			'groups' => $groups,
			'types' => $this->listTypes(),
		];
	}

	/**
	 * @return array{chairGroup: string, memberGroup: string, pdfFolder: string, agendaMailSubject: string, agendaMailBody: string, groups: array<int, array{id: string, displayName: string}>, types: array<int, array<string, mixed>>}
	 * @throws \InvalidArgumentException
	 * @throws \OCP\DB\Exception
	 */
	public function saveScalars(string $chairGroup, string $memberGroup, string $pdfFolder): array {
		$chairGroup = trim($chairGroup);
		$memberGroup = trim($memberGroup);
		if ($this->groupManager->get($chairGroup) === null) {
			throw new \InvalidArgumentException('Unbekannte Gruppe für die Sitzungsleitung: ' . $chairGroup);
		}
		if ($this->groupManager->get($memberGroup) === null) {
			throw new \InvalidArgumentException('Unbekannte Mitgliedergruppe: ' . $memberGroup);
		}

		$pdfFolder = trim($pdfFolder);
		$pdfFolder = trim($pdfFolder, '/');
		if ($pdfFolder === '' || mb_strlen($pdfFolder) > 256
			|| in_array('..', explode('/', $pdfFolder), true)) {
			throw new \InvalidArgumentException('Ungültiger PDF-Ordner');
		}

		$this->appConfig->setValueString(Application::APP_ID, RoleService::CONFIG_CHAIR_GROUP, $chairGroup);
		$this->appConfig->setValueString(Application::APP_ID, RoleService::CONFIG_MEMBER_GROUP, $memberGroup);
		$this->appConfig->setValueString(Application::APP_ID, ProtocolPdfService::CONFIG_PDF_FOLDER, $pdfFolder);

		return $this->getSettings();
	}

	/**
	 * Types with their default items, for the settings pages
	 * (admin settings and the in-app "Einstellungen" page).
	 *
	 * @return array<int, array<string, mixed>>
	 * @throws \OCP\DB\Exception
	 */
	public function listTypes(): array {
		$types = [];
		foreach ($this->meetingTypeMapper->findAll() as $type) {
			$types[] = $this->typeToArray($type);
		}

		return $types;
	}

	/**
	 * Types with their default items, for the meeting creation dialog.
	 *
	 * @return array<int, array<string, mixed>>
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\DB\Exception
	 */
	public function listTypesForBoard(): array {
		$this->roleService->requireBoardMember();

		return $this->listTypes();
	}

	/**
	 * @return array<string, mixed>
	 * @throws \OCP\DB\Exception
	 */
	private function typeToArray(MeetingType $type): array {
		$data = $type->jsonSerialize();
		$data['items'] = array_map(
			static fn (TypeItem $item): array => $item->jsonSerialize(),
			$this->typeItemMapper->findByTypeId($type->getId()),
		);

		return $data;
	}

	/**
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException
	 * @throws \OCP\DB\Exception
	 */
	public function createType(string $name, ?string $defaultLocation, ?string $defaultTime = null): array {
		$name = $this->validateName($name);
		$defaultLocation = $this->validateLocation($defaultLocation);
		$defaultTime = $this->validateTime($defaultTime);

		$now = new \DateTime('now');
		$type = new MeetingType();
		$type->setName($name);
		$type->setDefaultLocation($defaultLocation);
		$type->setDefaultTime($defaultTime);
		$type->setPosition($this->meetingTypeMapper->getMaxPosition() + 1);
		$type->setCreatedAt($now);
		$type->setUpdatedAt($now);

		return $this->typeToArray($this->meetingTypeMapper->insert($type));
	}

	/**
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException
	 * @throws DoesNotExistException
	 * @throws \OCP\DB\Exception
	 */
	public function updateType(int $id, string $name, ?string $defaultLocation, ?string $defaultTime = null): array {
		$type = $this->meetingTypeMapper->findById($id);
		$type->setName($this->validateName($name));
		$type->setDefaultLocation($this->validateLocation($defaultLocation));
		$type->setDefaultTime($this->validateTime($defaultTime));
		$type->setUpdatedAt(new \DateTime('now'));

		return $this->typeToArray($this->meetingTypeMapper->update($type));
	}

	/**
	 * Deletes the type, its default items and detaches all meetings that
	 * used this type.
	 *
	 * @throws DoesNotExistException
	 * @throws \OCP\DB\Exception
	 */
	public function deleteType(int $id): void {
		$type = $this->meetingTypeMapper->findById($id);
		$this->typeItemMapper->deleteByTypeId($id);
		$this->meetingMapper->clearTypeId($id);
		$this->meetingTypeMapper->delete($type);
	}

	/**
	 * @param int[] $ids exact permutation of all type ids, in the new order
	 * @return array<int, array<string, mixed>>
	 * @throws \InvalidArgumentException
	 * @throws \OCP\DB\Exception
	 */
	public function reorderTypes(array $ids): array {
		$types = $this->meetingTypeMapper->findAll();
		$this->assertPermutation($ids, array_map(static fn (MeetingType $t): int => $t->getId(), $types));

		$byId = [];
		foreach ($types as $type) {
			$byId[$type->getId()] = $type;
		}
		$position = 0;
		foreach ($ids as $id) {
			$type = $byId[$id];
			$type->setPosition($position++);
			$type->setUpdatedAt(new \DateTime('now'));
			$this->meetingTypeMapper->update($type);
		}

		return $this->listTypes();
	}

	/**
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException
	 * @throws DoesNotExistException
	 * @throws \OCP\DB\Exception
	 */
	public function createItem(int $typeId, string $title): array {
		$this->meetingTypeMapper->findById($typeId);
		$title = $this->validateName($title);

		$now = new \DateTime('now');
		$item = new TypeItem();
		$item->setTypeId($typeId);
		$item->setTitle($title);
		$item->setPosition($this->typeItemMapper->getMaxPosition($typeId) + 1);
		$item->setCreatedAt($now);
		$item->setUpdatedAt($now);

		return $this->typeItemMapper->insert($item)->jsonSerialize();
	}

	/**
	 * @throws DoesNotExistException
	 * @throws \OCP\DB\Exception
	 */
	public function deleteItem(int $id): void {
		$item = $this->typeItemMapper->findById($id);
		$this->typeItemMapper->delete($item);
	}

	/**
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException
	 * @throws DoesNotExistException
	 * @throws \OCP\DB\Exception
	 */
	public function updateItem(int $id, ?string $title, ?string $details = null): array {
		$item = $this->typeItemMapper->findById($id);
		if ($title !== null) {
			$item->setTitle($this->validateName($title));
		}
		if ($details !== null) {
			$sanitized = trim($this->richTextSanitizer->sanitize($details));
			$item->setDetails($sanitized === '' ? null : $sanitized);
		}
		$item->setUpdatedAt(new \DateTime('now'));

		return $this->typeItemMapper->update($item)->jsonSerialize();
	}

	/**
	 * @param int[] $ids exact permutation of the type's item ids, in the new order
	 * @return array<int, array<string, mixed>>
	 * @throws \InvalidArgumentException
	 * @throws DoesNotExistException
	 * @throws \OCP\DB\Exception
	 */
	public function reorderItems(int $typeId, array $ids): array {
		$this->meetingTypeMapper->findById($typeId);
		$items = $this->typeItemMapper->findByTypeId($typeId);
		$this->assertPermutation($ids, array_map(static fn (TypeItem $i): int => $i->getId(), $items));

		$byId = [];
		foreach ($items as $item) {
			$byId[$item->getId()] = $item;
		}
		$position = 0;
		foreach ($ids as $id) {
			$item = $byId[$id];
			$item->setPosition($position++);
			$item->setUpdatedAt(new \DateTime('now'));
			$this->typeItemMapper->update($item);
		}

		return array_map(
			static fn (TypeItem $item): array => $item->jsonSerialize(),
			$this->typeItemMapper->findByTypeId($typeId),
		);
	}

	/**
	 * @param int[] $ids
	 * @param int[] $expected
	 * @throws \InvalidArgumentException
	 */
	private function assertPermutation(array $ids, array $expected): void {
		if (count($ids) !== count($expected)
			|| count($ids) !== count(array_unique($ids))
			|| array_diff($ids, $expected) !== []) {
			throw new \InvalidArgumentException('Die ID-Liste muss exakt den vorhandenen IDs entsprechen');
		}
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	private function validateName(string $name): string {
		$name = trim($name);
		if ($name === '' || mb_strlen($name) > 256) {
			throw new \InvalidArgumentException('Ungültiger Name');
		}

		return $name;
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	private function validateLocation(?string $defaultLocation): ?string {
		if ($defaultLocation === null) {
			return null;
		}
		$defaultLocation = trim($defaultLocation);
		if ($defaultLocation === '') {
			return null;
		}
		if (mb_strlen($defaultLocation) > 256) {
			throw new \InvalidArgumentException('Ungültiger Ort');
		}

		return $defaultLocation;
	}

	/**
	 * Normalizes an optional default time to 'HH:MM:SS'.
	 *
	 * @throws \InvalidArgumentException
	 */
	private function validateTime(?string $defaultTime): ?string {
		if ($defaultTime === null) {
			return null;
		}
		$defaultTime = trim($defaultTime);
		if ($defaultTime === '') {
			return null;
		}
		if (!preg_match('/^([01]?\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $defaultTime, $matches)) {
			throw new \InvalidArgumentException('Ungültige Standard-Uhrzeit');
		}
		$parts = array_map('intval', explode(':', $defaultTime));

		return sprintf('%02d:%02d:%02d', $parts[0], $parts[1], $parts[2] ?? 0);
	}
}

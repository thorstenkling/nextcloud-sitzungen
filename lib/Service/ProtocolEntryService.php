<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\AuditLog;
use OCA\Sitzungen\Db\Meeting;
use OCA\Sitzungen\Db\MeetingMapper;
use OCA\Sitzungen\Db\ProtocolEntry;
use OCA\Sitzungen\Db\ProtocolEntryMapper;
use OCA\Sitzungen\Exception\ConflictException;
use OCA\Sitzungen\Exception\ForbiddenException;

/**
 * Protocol entry use cases. All permission checks happen here,
 * not in controllers.
 */
class ProtocolEntryService {
	public function __construct(
		private ProtocolEntryMapper $protocolEntryMapper,
		private AgendaItemMapper $agendaItemMapper,
		private MeetingMapper $meetingMapper,
		private RoleService $roleService,
		private AuditLogService $auditLogService,
		private RichTextSanitizer $richTextSanitizer,
		private ImageService $imageService,
	) {
	}

	/**
	 * Any board member can write protocol entries — also after the
	 * meeting has ended, but not once its protocol is approved.
	 *
	 * @throws ForbiddenException
	 * @throws ConflictException if the meeting's protocol is already approved
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the agenda item does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function createEntry(int $agendaItemId, string $content): ProtocolEntry {
		$userId = $this->roleService->requireBoardMember();
		$item = $this->agendaItemMapper->findById($agendaItemId);
		$meeting = $this->meetingMapper->findById($item->getMeetingId());
		$this->checkProtocolNotLocked($meeting);

		$now = new \DateTime('now');
		$entry = new ProtocolEntry();
		$entry->setAgendaItemId($agendaItemId);
		$entry->setAuthor($userId);
		$entry->setContent($this->richTextSanitizer->sanitize($content));
		$entry->setCreatedAt($now);
		$entry->setUpdatedAt($now);
		$entry = $this->protocolEntryMapper->insert($entry);

		$this->auditLogService->log(
			$item->getMeetingId(),
			$userId,
			'created',
			AuditLog::ENTITY_PROTOCOL_ENTRY,
			$entry->getId(),
			(string)json_encode(['agendaItemId' => $agendaItemId]),
		);

		return $entry;
	}

	/**
	 * The author, the meeting's minute-taker (if a board member) or the
	 * chair can edit an entry.
	 *
	 * @throws ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function updateEntry(int $id, string $content): ProtocolEntry {
		$userId = $this->requireUserId();
		$entry = $this->protocolEntryMapper->findById($id);
		$meeting = $this->getMeetingForEntry($entry);
		$this->checkManagePermission($entry, $meeting, $userId);
		$this->checkProtocolNotLocked($meeting);

		$entry->setContent($this->richTextSanitizer->sanitize($content));
		$entry->setUpdatedAt(new \DateTime('now'));
		$entry = $this->protocolEntryMapper->update($entry);

		$this->auditLogService->log(
			$meeting->getId(),
			$userId,
			'updated',
			AuditLog::ENTITY_PROTOCOL_ENTRY,
			$entry->getId(),
			(string)json_encode(['agendaItemId' => $entry->getAgendaItemId()]),
		);

		return $entry;
	}

	/**
	 * Uploads an image attached to a protocol entry. Same permissions as
	 * editing the entry (author, board-member minute-taker or chair).
	 *
	 * @param array{name?: string, type?: string, tmp_name?: string, error?: int, size?: int} $file uploaded file info from IRequest::getUploadedFile()
	 * @return array{image: \OCA\Sitzungen\Db\Image, url: string}
	 * @throws ForbiddenException
	 * @throws ConflictException if the meeting's protocol is already approved
	 * @throws \InvalidArgumentException on invalid/unsupported upload
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function uploadImage(int $id, array $file): array {
		$userId = $this->requireUserId();
		$entry = $this->protocolEntryMapper->findById($id);
		$meeting = $this->getMeetingForEntry($entry);
		$this->checkManagePermission($entry, $meeting, $userId);
		$this->checkProtocolNotLocked($meeting);

		$result = $this->imageService->storeUpload($file, $userId, $entry->getId());

		$this->auditLogService->log(
			$meeting->getId(),
			$userId,
			'image_uploaded',
			AuditLog::ENTITY_PROTOCOL_ENTRY,
			$entry->getId(),
			(string)json_encode(['imageId' => $result['image']->getId()]),
		);

		return $result;
	}

	/**
	 * The author, the meeting's minute-taker (if a board member) or the
	 * chair can delete an entry.
	 *
	 * @throws ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function deleteEntry(int $id): ProtocolEntry {
		$userId = $this->requireUserId();
		$entry = $this->protocolEntryMapper->findById($id);
		$meeting = $this->getMeetingForEntry($entry);
		$this->checkManagePermission($entry, $meeting, $userId);
		$this->checkProtocolNotLocked($meeting);

		// remove attached images (files + rows) before the entry itself
		$this->imageService->deleteForEntry($id);

		$deleted = $this->protocolEntryMapper->delete($entry);

		$this->auditLogService->log(
			$meeting->getId(),
			$userId,
			'deleted',
			AuditLog::ENTITY_PROTOCOL_ENTRY,
			$entry->getId(),
			(string)json_encode(['agendaItemId' => $entry->getAgendaItemId()]),
		);

		return $deleted;
	}

	/**
	 * @throws ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	private function getMeetingForEntry(ProtocolEntry $entry): Meeting {
		$item = $this->agendaItemMapper->findById($entry->getAgendaItemId());
		return $this->meetingMapper->findById($item->getMeetingId());
	}

	/**
	 * Protocol entries of an approved meeting are locked.
	 *
	 * @throws ConflictException
	 */
	private function checkProtocolNotLocked(Meeting $meeting): void {
		if ($meeting->getProtocolStatus() === Meeting::PROTOCOL_STATUS_APPROVED) {
			throw new ConflictException('Das Protokoll einer genehmigten Sitzung ist gesperrt');
		}
	}

	/**
	 * @throws ForbiddenException
	 */
	private function checkManagePermission(ProtocolEntry $entry, Meeting $meeting, string $userId): void {
		if ($entry->getAuthor() === $userId) {
			return;
		}
		if ($meeting->getMinuteTaker() !== null
			&& $meeting->getMinuteTaker() === $userId
			&& $this->roleService->isBoardMember()
		) {
			return;
		}
		if ($this->roleService->isChair()) {
			return;
		}
		throw new ForbiddenException('Nur der Autor, ein Vorstandsmitglied als Schriftführer oder die Sitzungsleitung kann diesen Protokolleintrag ändern');
	}

	/**
	 * @throws ForbiddenException
	 */
	private function requireUserId(): string {
		$userId = $this->roleService->getCurrentUserId();
		if ($userId === null) {
			throw new ForbiddenException('Anmeldung erforderlich');
		}
		return $userId;
	}
}

<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\Db\AgendaItem;
use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\Meeting;
use OCA\Sitzungen\Db\MeetingMapper;
use OCA\Sitzungen\Exception\ConflictException;
use OCA\Sitzungen\Exception\ForbiddenException;

/**
 * Agenda item (TOP) use cases. All permission checks happen here,
 * not in controllers.
 */
class AgendaItemService {
	public function __construct(
		private AgendaItemMapper $agendaItemMapper,
		private MeetingMapper $meetingMapper,
		private RoleService $roleService,
		private RichTextSanitizer $richTextSanitizer,
		private ImageService $imageService,
	) {
	}

	/**
	 * @throws ConflictException if the meeting is approved or its agenda is
	 *                           finalized (read-only)
	 */
	private function requireEditableAgenda(Meeting $meeting): void {
		if ($meeting->getProtocolStatus() === Meeting::PROTOCOL_STATUS_APPROVED) {
			throw new ConflictException('Eine genehmigte Sitzung ist schreibgeschützt');
		}
		if ($meeting->getAgendaFinalized()) {
			throw new ConflictException('Die Tagesordnung ist genehmigt und schreibgeschützt');
		}
	}

	/**
	 * Records that the TOP list was modified. Compared against
	 * agenda_sent_at this re-enables "Tagesordnung verschicken" when the
	 * agenda is changed after it was sent.
	 */
	private function touchAgendaChanged(Meeting $meeting): void {
		$meeting->setAgendaChangedAt(new \DateTime('now'));
		$this->meetingMapper->update($meeting);
	}

	/**
	 * @throws ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the meeting does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function createItem(int $meetingId, string $title, ?int $position = null): AgendaItem {
		$userId = $this->roleService->requireBoardMember();
		// 404 if the meeting does not exist
		$meeting = $this->meetingMapper->findById($meetingId);
		$this->requireEditableAgenda($meeting);

		// without an explicit position the new item is appended at the end
		if ($position === null) {
			$position = $this->agendaItemMapper->getMaxPosition($meetingId) + 1;
		}

		$now = new \DateTime('now');
		$item = new AgendaItem();
		$item->setMeetingId($meetingId);
		$item->setTitle($title);
		$item->setPosition($position);
		$item->setCreatedBy($userId);
		$item->setCreatedAt($now);
		$item->setUpdatedAt($now);

		$item = $this->agendaItemMapper->insert($item);
		$this->touchAgendaChanged($meeting);

		return $item;
	}

	/**
	 * Edit title, details and/or position. The item's creator can edit the
	 * title and details of their own items, the chair can edit any item.
	 * Position changes are chair only.
	 *
	 * @throws ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function updateItem(int $id, ?string $title, ?int $position, ?string $details = null): AgendaItem {
		$userId = $this->roleService->getCurrentUserId();
		if ($userId === null) {
			throw new ForbiddenException('Anmeldung erforderlich');
		}

		$item = $this->agendaItemMapper->findById($id);
		$meeting = $this->meetingMapper->findById($item->getMeetingId());
		$this->requireEditableAgenda($meeting);
		$isChair = $this->roleService->isChair();

		if ($position !== null && !$isChair) {
			throw new ForbiddenException('Nur die Sitzungsleitung kann die Position ändern');
		}
		if (($title !== null || $details !== null) && !$isChair && $item->getCreatedBy() !== $userId) {
			throw new ForbiddenException('Nur der Ersteller des Punktes oder die Sitzungsleitung kann diesen Punkt bearbeiten');
		}

		if ($title !== null) {
			$item->setTitle($title);
		}
		if ($details !== null) {
			$sanitized = trim($this->richTextSanitizer->sanitize($details));
			$item->setDetails($sanitized === '' ? null : $sanitized);
		}
		if ($position !== null) {
			$item->setPosition($position);
		}
		$item->setUpdatedAt(new \DateTime('now'));

		$item = $this->agendaItemMapper->update($item);
		$this->touchAgendaChanged($meeting);

		return $item;
	}

	/**
	 * Uploads an image attached to an agenda item's details. Same
	 * permissions as editing the item's details: the item's creator or the
	 * chair, and the agenda must not be finalized or approved.
	 *
	 * @param array{name?: string, type?: string, tmp_name?: string, error?: int, size?: int} $file uploaded file info from IRequest::getUploadedFile()
	 * @return array{image: \OCA\Sitzungen\Db\Image, url: string}
	 * @throws ForbiddenException
	 * @throws ConflictException if the meeting is approved or its agenda is finalized
	 * @throws \InvalidArgumentException on invalid/unsupported upload
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function uploadImage(int $id, array $file): array {
		$userId = $this->roleService->getCurrentUserId();
		if ($userId === null) {
			throw new ForbiddenException('Anmeldung erforderlich');
		}

		$item = $this->agendaItemMapper->findById($id);
		$meeting = $this->meetingMapper->findById($item->getMeetingId());
		$this->requireEditableAgenda($meeting);

		if (!$this->roleService->isChair() && $item->getCreatedBy() !== $userId) {
			throw new ForbiddenException('Nur der Ersteller des Punktes oder die Sitzungsleitung kann Bilder hochladen');
		}

		return $this->imageService->storeUpload($file, $userId, null, $item->getId());
	}

	/**
	 * The item's creator can delete their own items, the chair can delete
	 * any item.
	 *
	 * @throws ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function deleteItem(int $id): AgendaItem {
		$userId = $this->roleService->getCurrentUserId();
		if ($userId === null) {
			throw new ForbiddenException('Anmeldung erforderlich');
		}

		$item = $this->agendaItemMapper->findById($id);
		$meeting = $this->meetingMapper->findById($item->getMeetingId());
		$this->requireEditableAgenda($meeting);

		if (!$this->roleService->isChair() && $item->getCreatedBy() !== $userId) {
			throw new ForbiddenException('Nur der Ersteller des Punktes oder die Sitzungsleitung kann diesen Punkt löschen');
		}

		$this->imageService->deleteForAgendaItem($item->getId());
		$deleted = $this->agendaItemMapper->delete($item);
		$this->touchAgendaChanged($meeting);

		return $deleted;
	}

	/**
	 * Reorder the agenda items of a meeting (drag & drop). Chair only.
	 * The id list must contain exactly the meeting's item ids, each once;
	 * positions are assigned by list index.
	 *
	 * @param int[] $itemIds
	 * @return AgendaItem[]
	 * @throws ForbiddenException
	 * @throws \InvalidArgumentException if the id list does not match the meeting's items
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the meeting does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function reorder(int $meetingId, array $itemIds): array {
		$this->roleService->requireChair();
		// 404 if the meeting does not exist
		$meeting = $this->meetingMapper->findById($meetingId);
		$this->requireEditableAgenda($meeting);

		$itemIds = array_map('intval', $itemIds);
		$items = $this->agendaItemMapper->findByMeetingId($meetingId);

		if (count($itemIds) !== count($items) || count(array_unique($itemIds)) !== count($itemIds)) {
			throw new \InvalidArgumentException('Die ID-Liste muss jeden Tagesordnungspunkt der Sitzung genau einmal enthalten');
		}

		$byId = [];
		foreach ($items as $item) {
			$byId[$item->getId()] = $item;
		}
		foreach ($itemIds as $itemId) {
			if (!isset($byId[$itemId])) {
				throw new \InvalidArgumentException('Tagesordnungspunkt gehört nicht zu dieser Sitzung: ' . $itemId);
			}
		}

		$now = new \DateTime('now');
		$position = 0;
		foreach ($itemIds as $itemId) {
			$item = $byId[$itemId];
			$item->setPosition($position++);
			$item->setUpdatedAt($now);
			$this->agendaItemMapper->update($item);
		}
		$this->touchAgendaChanged($meeting);

		return $this->agendaItemMapper->findByMeetingId($meetingId);
	}
}

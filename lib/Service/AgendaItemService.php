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
	) {
	}

	/**
	 * @throws ConflictException if the meeting is approved or its agenda is
	 *                           finalized (read-only)
	 */
	private function requireEditableAgenda(Meeting $meeting): void {
		if ($meeting->getProtocolStatus() === Meeting::PROTOCOL_STATUS_APPROVED) {
			throw new ConflictException('An approved meeting is read-only');
		}
		if ($meeting->getAgendaFinalized()) {
			throw new ConflictException('The agenda is finalized and read-only');
		}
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

		return $this->agendaItemMapper->insert($item);
	}

	/**
	 * Edit title and/or position. The item's creator can edit the title of
	 * their own items, the chair can edit any item. Position changes are
	 * chair only.
	 *
	 * @throws ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function updateItem(int $id, ?string $title, ?int $position): AgendaItem {
		$userId = $this->roleService->getCurrentUserId();
		if ($userId === null) {
			throw new ForbiddenException('Login required');
		}

		$item = $this->agendaItemMapper->findById($id);
		$this->requireEditableAgenda($this->meetingMapper->findById($item->getMeetingId()));
		$isChair = $this->roleService->isChair();

		if ($position !== null && !$isChair) {
			throw new ForbiddenException('Only the chair can change the position');
		}
		if ($title !== null && !$isChair && $item->getCreatedBy() !== $userId) {
			throw new ForbiddenException('Only the item creator or the chair can edit this item');
		}

		if ($title !== null) {
			$item->setTitle($title);
		}
		if ($position !== null) {
			$item->setPosition($position);
		}
		$item->setUpdatedAt(new \DateTime('now'));

		return $this->agendaItemMapper->update($item);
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
			throw new ForbiddenException('Login required');
		}

		$item = $this->agendaItemMapper->findById($id);
		$this->requireEditableAgenda($this->meetingMapper->findById($item->getMeetingId()));

		if (!$this->roleService->isChair() && $item->getCreatedBy() !== $userId) {
			throw new ForbiddenException('Only the item creator or the chair can delete this item');
		}

		return $this->agendaItemMapper->delete($item);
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
			throw new \InvalidArgumentException('The id list must contain each agenda item of the meeting exactly once');
		}

		$byId = [];
		foreach ($items as $item) {
			$byId[$item->getId()] = $item;
		}
		foreach ($itemIds as $itemId) {
			if (!isset($byId[$itemId])) {
				throw new \InvalidArgumentException('Agenda item does not belong to this meeting: ' . $itemId);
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

		return $this->agendaItemMapper->findByMeetingId($meetingId);
	}
}

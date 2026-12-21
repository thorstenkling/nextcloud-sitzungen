<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\Db\AgendaItem;
use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\MeetingMapper;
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
	 * @throws ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the meeting does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function createItem(int $meetingId, string $title, int $position = 0): AgendaItem {
		$userId = $this->roleService->requireBoardMember();
		// 404 if the meeting does not exist
		$this->meetingMapper->findById($meetingId);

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
	 * Edit title and/or position (reordering). Chair only.
	 *
	 * @throws ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function updateItem(int $id, ?string $title, ?int $position): AgendaItem {
		$this->roleService->requireChair();

		$item = $this->agendaItemMapper->findById($id);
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

		if (!$this->roleService->isChair() && $item->getCreatedBy() !== $userId) {
			throw new ForbiddenException('Only the item creator or the chair can delete this item');
		}

		return $this->agendaItemMapper->delete($item);
	}
}

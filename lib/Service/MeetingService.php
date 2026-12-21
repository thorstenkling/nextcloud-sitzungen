<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\Meeting;
use OCA\Sitzungen\Db\MeetingMapper;

/**
 * Meeting use cases. All permission checks happen here, not in controllers.
 */
class MeetingService {
	public function __construct(
		private MeetingMapper $meetingMapper,
		private AgendaItemMapper $agendaItemMapper,
		private RoleService $roleService,
	) {
	}

	/**
	 * @return Meeting[]
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\DB\Exception
	 */
	public function listMeetings(): array {
		$this->roleService->requireBoardMember();
		return $this->meetingMapper->findAll();
	}

	/**
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\DB\Exception
	 */
	public function createMeeting(string $title, \DateTime $startDate, ?\DateTime $endDate): Meeting {
		$userId = $this->roleService->requireBoardMember();

		$now = new \DateTime('now');
		$meeting = new Meeting();
		$meeting->setTitle($title);
		$meeting->setStartDate($startDate);
		$meeting->setEndDate($endDate);
		$meeting->setStatus(Meeting::STATUS_PLANNED);
		$meeting->setAgendaFinalized(false);
		$meeting->setCreatedBy($userId);
		$meeting->setCreatedAt($now);
		$meeting->setUpdatedAt($now);

		return $this->meetingMapper->insert($meeting);
	}

	/**
	 * @return array{meeting: Meeting, items: \OCA\Sitzungen\Db\AgendaItem[]}
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function getMeetingWithItems(int $id): array {
		$this->roleService->requireBoardMember();

		$meeting = $this->meetingMapper->findById($id);
		$items = $this->agendaItemMapper->findByMeetingId($id);

		return ['meeting' => $meeting, 'items' => $items];
	}

	/**
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function finalizeAgenda(int $id): Meeting {
		$this->roleService->requireChair();

		$meeting = $this->meetingMapper->findById($id);
		$meeting->setAgendaFinalized(true);
		$meeting->setUpdatedAt(new \DateTime('now'));

		return $this->meetingMapper->update($meeting);
	}
}

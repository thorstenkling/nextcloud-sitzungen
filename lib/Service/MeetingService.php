<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\AuditLog;
use OCA\Sitzungen\Db\Meeting;
use OCA\Sitzungen\Db\MeetingMapper;
use OCA\Sitzungen\Db\ParticipantMapper;
use OCA\Sitzungen\Db\ProtocolEntryMapper;
use OCA\Sitzungen\Exception\ConflictException;
use OCP\IUserManager;

/**
 * Meeting use cases. All permission checks happen here, not in controllers.
 */
class MeetingService {
	public function __construct(
		private MeetingMapper $meetingMapper,
		private AgendaItemMapper $agendaItemMapper,
		private ProtocolEntryMapper $protocolEntryMapper,
		private ParticipantMapper $participantMapper,
		private RoleService $roleService,
		private AuditLogService $auditLogService,
		private IUserManager $userManager,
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
	 * @return array{meeting: Meeting, items: array<int, array<string, mixed>>, participants: \OCA\Sitzungen\Db\Participant[]}
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function getMeetingDetails(int $id): array {
		$this->roleService->requireBoardMember();

		$meeting = $this->meetingMapper->findById($id);
		$items = $this->agendaItemMapper->findByMeetingId($id);

		$itemsData = [];
		foreach ($items as $item) {
			$itemsData[] = array_merge(
				$item->jsonSerialize(),
				['protocolEntries' => $this->protocolEntryMapper->findByAgendaItemId($item->getId())],
			);
		}

		return [
			'meeting' => $meeting,
			'items' => $itemsData,
			'participants' => $this->participantMapper->findByMeetingId($id),
		];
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

	/**
	 * Starts a planned meeting (planned -> active, sets started_at).
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws ConflictException if the meeting is not planned
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function startMeeting(int $id): Meeting {
		$userId = $this->roleService->requireChair();

		$meeting = $this->meetingMapper->findById($id);
		if ($meeting->getStatus() !== Meeting::STATUS_PLANNED) {
			throw new ConflictException('Only a planned meeting can be started');
		}

		$now = new \DateTime('now');
		$meeting->setStatus(Meeting::STATUS_ACTIVE);
		$meeting->setStartedAt($now);
		$meeting->setUpdatedAt($now);
		$meeting = $this->meetingMapper->update($meeting);

		$this->auditLogService->log($id, $userId, 'started', AuditLog::ENTITY_MEETING, $id);

		return $meeting;
	}

	/**
	 * Ends an active meeting (status ended, sets ended_at).
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws ConflictException if the meeting is not active
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function endMeeting(int $id): Meeting {
		$userId = $this->roleService->requireChair();

		$meeting = $this->meetingMapper->findById($id);
		if ($meeting->getStatus() !== Meeting::STATUS_ACTIVE) {
			throw new ConflictException('Only an active meeting can be ended');
		}

		$now = new \DateTime('now');
		$meeting->setStatus(Meeting::STATUS_ENDED);
		$meeting->setEndedAt($now);
		$meeting->setUpdatedAt($now);
		$meeting = $this->meetingMapper->update($meeting);

		$this->auditLogService->log($id, $userId, 'ended', AuditLog::ENTITY_MEETING, $id);

		return $meeting;
	}

	/**
	 * Sets the minute-taker of a meeting. Chair only. The minute-taker
	 * must be a member of one of the configured board groups.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \InvalidArgumentException if the user does not exist or is no board member
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function setMinuteTaker(int $id, string $userId): Meeting {
		$chairUserId = $this->roleService->requireChair();

		$meeting = $this->meetingMapper->findById($id);
		$user = $this->userManager->get($userId);
		if ($user === null) {
			throw new \InvalidArgumentException('Unknown user: ' . $userId);
		}
		if (!$this->roleService->isBoardMember($user)) {
			throw new \InvalidArgumentException('User is not a board member: ' . $userId);
		}

		$meeting->setMinuteTaker($userId);
		$meeting->setUpdatedAt(new \DateTime('now'));
		$meeting = $this->meetingMapper->update($meeting);

		$this->auditLogService->log(
			$id,
			$chairUserId,
			'minute_taker_set',
			AuditLog::ENTITY_MEETING,
			$id,
			(string)json_encode(['minuteTaker' => $userId]),
		);

		return $meeting;
	}
}

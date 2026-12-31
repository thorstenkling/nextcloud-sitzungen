<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\Db\AuditLog;
use OCA\Sitzungen\Db\Meeting;
use OCA\Sitzungen\Db\MeetingMapper;
use OCA\Sitzungen\Db\Participant;
use OCA\Sitzungen\Db\ParticipantMapper;
use OCA\Sitzungen\Exception\ConflictException;
use OCA\Sitzungen\Exception\ForbiddenException;
use OCP\IUserManager;

/**
 * Participant use cases. All permission checks happen here,
 * not in controllers.
 */
class ParticipantService {
	public function __construct(
		private ParticipantMapper $participantMapper,
		private MeetingMapper $meetingMapper,
		private RoleService $roleService,
		private AuditLogService $auditLogService,
		private IUserManager $userManager,
	) {
	}

	/**
	 * Adds a participant. Vorsitzender or Schriftführer of the meeting.
	 * The timestamp defaults to
	 * now but may be a past timestamp (retroactive entry). The participant
	 * must be a member of one of the configured board groups.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \InvalidArgumentException if the user does not exist or is no board member
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the meeting does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function addParticipant(int $meetingId, string $userId, ?\DateTime $timestamp): Participant {
		// 404 if the meeting does not exist
		$meeting = $this->meetingMapper->findById($meetingId);
		$currentUserId = $this->requireAttendanceManager($meeting);
		$this->requireNotApproved($meeting);

		$user = $this->userManager->get($userId);
		if ($user === null) {
			throw new \InvalidArgumentException('Unbekannter Benutzer: ' . $userId);
		}
		if (!$this->roleService->isBoardMember($user)) {
			throw new \InvalidArgumentException('Benutzer ist kein Vorstandsmitglied: ' . $userId);
		}
		if ($this->participantMapper->findOneByMeetingAndUser($meetingId, $userId) !== null) {
			throw new ConflictException('Benutzer ist bereits als anwesend markiert: ' . $userId);
		}

		$participant = new Participant();
		$participant->setMeetingId($meetingId);
		$participant->setUserId($userId);
		$participant->setParticipantTimestamp($timestamp ?? new \DateTime('now'));
		$participant = $this->participantMapper->insert($participant);

		$this->auditLogService->log(
			$meetingId,
			$currentUserId,
			'added',
			AuditLog::ENTITY_PARTICIPANT,
			$participant->getId(),
			(string)json_encode(['userId' => $userId]),
		);

		return $participant;
	}

	/**
	 * Remove an attendance row (un-check "anwesend"). Vorsitzender or
	 * Schriftführer of the meeting.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the participant does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function removeParticipant(int $id): Participant {
		$participant = $this->participantMapper->findById($id);
		$meeting = $this->meetingMapper->findById($participant->getMeetingId());
		$currentUserId = $this->requireAttendanceManager($meeting);
		$this->requireNotApproved($meeting);
		$this->participantMapper->delete($participant);

		$this->auditLogService->log(
			$participant->getMeetingId(),
			$currentUserId,
			'removed',
			AuditLog::ENTITY_PARTICIPANT,
			$participant->getId(),
			(string)json_encode(['userId' => $participant->getUserId()]),
		);

		return $participant;
	}

	/**
	 * @throws ConflictException if the meeting's protocol is approved (read-only)
	 */
	private function requireNotApproved(Meeting $meeting): void {
		if ($meeting->getProtocolStatus() === Meeting::PROTOCOL_STATUS_APPROVED) {
			throw new ConflictException('Eine genehmigte Sitzung ist schreibgeschützt');
		}
	}

	/**
	 * Attendance may only be changed by the Vorsitzender (chair group)
	 * or the Schriftführer (minute-taker) of the meeting.
	 *
	 * @throws ForbiddenException
	 */
	private function requireAttendanceManager(Meeting $meeting): string {
		$userId = $this->roleService->getCurrentUserId();
		if ($userId === null) {
			throw new ForbiddenException('Anmeldung erforderlich');
		}
		if (!$this->roleService->isChair()
			&& !($this->roleService->isBoardMember() && $meeting->getMinuteTaker() === $userId)) {
			throw new ForbiddenException('Nur die Sitzungsleitung oder der Schriftführer kann die Anwesenheit ändern');
		}
		return $userId;
	}
}

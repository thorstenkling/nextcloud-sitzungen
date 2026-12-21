<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\Db\AuditLog;
use OCA\Sitzungen\Db\AuditLogMapper;
use OCA\Sitzungen\Db\MeetingMapper;

/**
 * Writes and reads the audit log of a meeting.
 */
class AuditLogService {
	public function __construct(
		private AuditLogMapper $auditLogMapper,
		private MeetingMapper $meetingMapper,
		private RoleService $roleService,
	) {
	}

	/**
	 * @throws \OCP\DB\Exception
	 */
	public function log(
		int $meetingId,
		string $userId,
		string $action,
		string $entityType,
		?int $entityId = null,
		?string $details = null,
	): AuditLog {
		$entry = new AuditLog();
		$entry->setMeetingId($meetingId);
		$entry->setUserId($userId);
		$entry->setAction($action);
		$entry->setEntityType($entityType);
		$entry->setEntityId($entityId);
		$entry->setDetails($details);
		$entry->setCreatedAt(new \DateTime('now'));

		return $this->auditLogMapper->insert($entry);
	}

	/**
	 * @return AuditLog[]
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the meeting does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function listForMeeting(int $meetingId): array {
		$this->roleService->requireBoardMember();
		// 404 if the meeting does not exist
		$this->meetingMapper->findById($meetingId);

		return $this->auditLogMapper->findByMeetingId($meetingId);
	}
}

<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\AuditLog;
use OCA\Sitzungen\Db\Meeting;
use OCA\Sitzungen\Db\MeetingMapper;
use OCA\Sitzungen\Db\Resolution;
use OCA\Sitzungen\Db\ResolutionMapper;
use OCA\Sitzungen\Exception\ConflictException;
use OCA\Sitzungen\Exception\ForbiddenException;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Resolution (Beschluss) use cases. All permission checks happen here,
 * not in controllers.
 */
class ResolutionService {
	public function __construct(
		private ResolutionMapper $resolutionMapper,
		private AgendaItemMapper $agendaItemMapper,
		private MeetingMapper $meetingMapper,
		private RoleService $roleService,
		private AuditLogService $auditLogService,
	) {
	}

	/**
	 * Adds a resolution to an agenda item. Vorsitzender or Schriftführer.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCA\Sitzungen\Exception\ConflictException if the meeting's protocol is already approved
	 * @throws \InvalidArgumentException if the result is not one of Resolution::RESULTS
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the agenda item does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function createResolution(int $agendaItemId, string $title, ?string $description, ?string $result = null): Resolution {
		$item = $this->agendaItemMapper->findById($agendaItemId);
		$meeting = $this->meetingMapper->findById($item->getMeetingId());
		$userId = $this->requireResolutionManager($meeting);
		$this->checkProtocolNotLocked($meeting);

		if ($result !== null && !in_array($result, Resolution::RESULTS, true)) {
			throw new \InvalidArgumentException('Ungültiges Ergebnis');
		}

		$now = new \DateTime('now');
		$resolution = new Resolution();
		$resolution->setMeetingId($item->getMeetingId());
		$resolution->setAgendaItemId($agendaItemId);
		$resolution->setTitle($title);
		$resolution->setDescription($description);
		$resolution->setResult($result);
		$resolution->setCreatedBy($userId);
		$resolution->setCreatedAt($now);
		$resolution->setUpdatedAt($now);

		$resolution = $this->resolutionMapper->insert($resolution);

		$this->auditLogService->log(
			$resolution->getMeetingId(),
			$userId,
			'resolution_created',
			AuditLog::ENTITY_RESOLUTION,
			$resolution->getId(),
			(string)json_encode(['agendaItemId' => $agendaItemId, 'title' => $title]),
		);

		return $resolution;
	}

	/**
	 * Sets the result of a resolution (unanimous|adopted|rejected).
	 * Vorsitzender or Schriftführer. Individual votes are not tracked.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCA\Sitzungen\Exception\ConflictException if the meeting's protocol is already approved
	 * @throws \InvalidArgumentException if the result is not one of Resolution::RESULTS
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the resolution does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function setResult(int $resolutionId, string $result): Resolution {
		// 404 if the resolution does not exist
		$resolution = $this->resolutionMapper->findById($resolutionId);
		$meeting = $this->meetingMapper->findById($resolution->getMeetingId());
		$userId = $this->requireResolutionManager($meeting);
		$this->checkProtocolNotLocked($meeting);

		if (!in_array($result, Resolution::RESULTS, true)) {
			throw new \InvalidArgumentException('Ungültiges Ergebnis');
		}

		$resolution->setResult($result);
		$resolution->setUpdatedAt(new \DateTime('now'));
		$resolution = $this->resolutionMapper->update($resolution);

		$this->auditLogService->log(
			$resolution->getMeetingId(),
			$userId,
			'resolution_result_updated',
			AuditLog::ENTITY_RESOLUTION,
			$resolutionId,
			(string)json_encode(['result' => $result]),
		);

		return $resolution;
	}

	/**
	 * Updates title, description and/or result of a resolution.
	 * Vorsitzender or Schriftführer. Only provided fields are changed.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCA\Sitzungen\Exception\ConflictException if the meeting's protocol is already approved
	 * @throws \InvalidArgumentException on invalid title or result
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the resolution does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function updateResolution(int $resolutionId, ?string $title, ?string $description, ?string $result): Resolution {
		$resolution = $this->resolutionMapper->findById($resolutionId);
		$meeting = $this->meetingMapper->findById($resolution->getMeetingId());
		$userId = $this->requireResolutionManager($meeting);
		$this->checkProtocolNotLocked($meeting);

		$changes = [];
		if ($title !== null) {
			$title = trim($title);
			if ($title === '' || mb_strlen($title) > 256) {
				throw new \InvalidArgumentException('Ungültiger Titel');
			}
			$resolution->setTitle($title);
			$changes['title'] = $title;
		}
		if ($description !== null) {
			$description = trim($description);
			$resolution->setDescription($description === '' ? null : $description);
			$changes['description'] = $resolution->getDescription();
		}
		if ($result !== null) {
			if (!in_array($result, Resolution::RESULTS, true)) {
				throw new \InvalidArgumentException('Ungültiges Ergebnis');
			}
			$resolution->setResult($result);
			$changes['result'] = $result;
		}

		$resolution->setUpdatedAt(new \DateTime('now'));
		$resolution = $this->resolutionMapper->update($resolution);

		$this->auditLogService->log(
			$resolution->getMeetingId(),
			$userId,
			'resolution_updated',
			AuditLog::ENTITY_RESOLUTION,
			$resolutionId,
			(string)json_encode($changes),
		);

		return $resolution;
	}

	/**
	 * Deletes a resolution. Vorsitzender or Schriftführer.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCA\Sitzungen\Exception\ConflictException if the meeting's protocol is already approved
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the resolution does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function deleteResolution(int $resolutionId): void {
		$resolution = $this->resolutionMapper->findById($resolutionId);
		$meeting = $this->meetingMapper->findById($resolution->getMeetingId());
		$userId = $this->requireResolutionManager($meeting);
		$this->checkProtocolNotLocked($meeting);

		$this->resolutionMapper->delete($resolution);

		$this->auditLogService->log(
			$resolution->getMeetingId(),
			$userId,
			'resolution_deleted',
			AuditLog::ENTITY_RESOLUTION,
			$resolutionId,
			(string)json_encode(['agendaItemId' => $resolution->getAgendaItemId(), 'title' => $resolution->getTitle()]),
		);
	}

	/**
	 * Resolutions are part of the protocol and locked once it is approved.
	 *
	 * @throws ConflictException
	 */
	private function checkProtocolNotLocked(Meeting $meeting): void {
		if ($meeting->getProtocolStatus() === Meeting::PROTOCOL_STATUS_APPROVED) {
			throw new ConflictException('Das Protokoll einer genehmigten Sitzung ist gesperrt');
		}
	}

	/**
	 * Resolutions may only be managed by the Vorsitzender (chair group)
	 * or the Schriftführer (minute-taker) of the meeting.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 */
	private function requireResolutionManager(Meeting $meeting): string {
		$userId = $this->roleService->getCurrentUserId();
		if ($userId === null) {
			throw new ForbiddenException('Anmeldung erforderlich');
		}
		if (!$this->roleService->isChair()
			&& !($this->roleService->isBoardMember() && $meeting->getMinuteTaker() === $userId)) {
			throw new ForbiddenException('Nur die Sitzungsleitung oder der Schriftführer kann Beschlüsse verwalten');
		}
		return $userId;
	}

	/**
	 * Lists all resolutions, each with meeting and TOP info.
	 *
	 * @return array<int, array<string, mixed>>
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function listResolutions(): array {
		$this->roleService->requireBoardMember();

		return $this->assemble($this->resolutionMapper->findAll());
	}

	/**
	 * Single resolution with meeting and TOP info.
	 *
	 * @return array<string, mixed>
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function getResolution(int $id): array {
		$this->roleService->requireBoardMember();

		$resolutions = $this->assemble([$this->resolutionMapper->findById($id)]);
		return $resolutions[0];
	}

	/**
	 * Case-insensitive search in title and description.
	 *
	 * @return array<int, array<string, mixed>>
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function searchResolutions(string $query): array {
		$this->roleService->requireBoardMember();

		return $this->assemble($this->resolutionMapper->search($query));
	}

	/**
	 * @param Resolution[] $resolutions
	 * @return array<int, array<string, mixed>>
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	private function assemble(array $resolutions): array {
		$meetingCache = [];
		$itemCache = [];
		$result = [];
		foreach ($resolutions as $resolution) {
			$meetingId = $resolution->getMeetingId();
			if (!isset($meetingCache[$meetingId])) {
				$meetingCache[$meetingId] = $this->meetingMapper->findById($meetingId);
			}
			/** @var Meeting $meeting */
			$meeting = $meetingCache[$meetingId];

			// the TOP of the resolution; null when the agenda item was
			// deleted (item deletion does not cascade to resolutions)
			$agendaItemId = $resolution->getAgendaItemId();
			if (!array_key_exists($agendaItemId, $itemCache)) {
				try {
					$itemCache[$agendaItemId] = $this->agendaItemMapper->findById($agendaItemId);
				} catch (DoesNotExistException) {
					$itemCache[$agendaItemId] = null;
				}
			}
			$item = $itemCache[$agendaItemId];

			$result[] = array_merge(
				$resolution->jsonSerialize(),
				[
					'meetingDate' => $meeting->getStartDate()?->format(\DateTime::ATOM),
					'meetingTitle' => $meeting->getTitle(),
					'agendaItemTitle' => $item?->getTitle(),
					'agendaItemPosition' => $item?->getPosition(),
				],
			);
		}
		return $result;
	}
}

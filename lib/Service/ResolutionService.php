<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\AuditLog;
use OCA\Sitzungen\Db\Meeting;
use OCA\Sitzungen\Db\MeetingMapper;
use OCA\Sitzungen\Db\Resolution;
use OCA\Sitzungen\Db\ResolutionMapper;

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
	 * Adds a resolution to an agenda item. Any board member.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the agenda item does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function createResolution(int $agendaItemId, string $title, ?string $description): Resolution {
		$userId = $this->roleService->requireBoardMember();
		$item = $this->agendaItemMapper->findById($agendaItemId);

		$now = new \DateTime('now');
		$resolution = new Resolution();
		$resolution->setMeetingId($item->getMeetingId());
		$resolution->setAgendaItemId($agendaItemId);
		$resolution->setTitle($title);
		$resolution->setDescription($description);
		$resolution->setCreatedBy($userId);
		$resolution->setVotesYes(0);
		$resolution->setVotesNo(0);
		$resolution->setVotesAbstention(0);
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
	 * Replaces the vote counters of a resolution (yes/no/abstention).
	 * Any board member. Individual voters are not tracked.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \InvalidArgumentException if a count is negative
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the resolution does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function setVotes(int $resolutionId, int $yes, int $no, int $abstention): Resolution {
		$userId = $this->roleService->requireBoardMember();
		// 404 if the resolution does not exist
		$resolution = $this->resolutionMapper->findById($resolutionId);

		if ($yes < 0 || $no < 0 || $abstention < 0) {
			throw new \InvalidArgumentException('Stimmen dürfen nicht negativ sein');
		}

		$resolution->setVotesYes($yes);
		$resolution->setVotesNo($no);
		$resolution->setVotesAbstention($abstention);
		$resolution->setUpdatedAt(new \DateTime('now'));
		$resolution = $this->resolutionMapper->update($resolution);

		$this->auditLogService->log(
			$resolution->getMeetingId(),
			$userId,
			'resolution_votes_updated',
			AuditLog::ENTITY_RESOLUTION,
			$resolutionId,
			(string)json_encode(['yes' => $yes, 'no' => $no, 'abstention' => $abstention]),
		);

		return $resolution;
	}

	/**
	 * Lists all resolutions, each with meeting date.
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
	 * Single resolution with meeting date.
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
		$result = [];
		foreach ($resolutions as $resolution) {
			$meetingId = $resolution->getMeetingId();
			if (!isset($meetingCache[$meetingId])) {
				$meetingCache[$meetingId] = $this->meetingMapper->findById($meetingId);
			}
			/** @var Meeting $meeting */
			$meeting = $meetingCache[$meetingId];
			$result[] = array_merge(
				$resolution->jsonSerialize(),
				[
					'meetingDate' => $meeting->getStartDate()?->format(\DateTime::ATOM),
					'meetingTitle' => $meeting->getTitle(),
				],
			);
		}
		return $result;
	}
}

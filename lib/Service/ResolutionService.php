<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\AuditLog;
use OCA\Sitzungen\Db\Meeting;
use OCA\Sitzungen\Db\MeetingMapper;
use OCA\Sitzungen\Db\Resolution;
use OCA\Sitzungen\Db\ResolutionMapper;
use OCA\Sitzungen\Db\ResolutionVote;
use OCA\Sitzungen\Db\ResolutionVoteMapper;
use OCP\IUserManager;

/**
 * Resolution (Beschluss) use cases. All permission checks happen here,
 * not in controllers.
 */
class ResolutionService {
	public function __construct(
		private ResolutionMapper $resolutionMapper,
		private ResolutionVoteMapper $voteMapper,
		private AgendaItemMapper $agendaItemMapper,
		private MeetingMapper $meetingMapper,
		private RoleService $roleService,
		private IUserManager $userManager,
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
	 * Casts or updates a vote (upsert: one vote per user per resolution).
	 * Any board member; the target user must also be a board member.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \InvalidArgumentException if the user does not exist or is no board member
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the resolution does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function vote(int $resolutionId, string $userId, string $vote): ResolutionVote {
		$actorUserId = $this->roleService->requireBoardMember();
		// 404 if the resolution does not exist
		$resolution = $this->resolutionMapper->findById($resolutionId);

		$user = $this->userManager->get($userId);
		if ($user === null) {
			throw new \InvalidArgumentException('Unbekannter Benutzer: ' . $userId);
		}
		if (!$this->roleService->isBoardMember($user)) {
			throw new \InvalidArgumentException('Benutzer ist kein Vorstandsmitglied: ' . $userId);
		}

		$now = new \DateTime('now');
		$existing = $this->voteMapper->findByResolutionAndUser($resolutionId, $userId);
		if ($existing !== null) {
			$existing->setVote($vote);
			$existing->setUpdatedAt($now);
			$voteEntity = $this->voteMapper->update($existing);
		} else {
			$voteEntity = new ResolutionVote();
			$voteEntity->setResolutionId($resolutionId);
			$voteEntity->setUserId($userId);
			$voteEntity->setVote($vote);
			$voteEntity->setCreatedAt($now);
			$voteEntity->setUpdatedAt($now);
			$voteEntity = $this->voteMapper->insert($voteEntity);
		}

		$this->auditLogService->log(
			$resolution->getMeetingId(),
			$actorUserId,
			'vote_cast',
			AuditLog::ENTITY_RESOLUTION,
			$resolutionId,
			(string)json_encode(['userId' => $userId, 'vote' => $vote]),
		);

		return $voteEntity;
	}

	/**
	 * Lists all resolutions, each with meeting date and votes.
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
	 * Single resolution with meeting date and votes.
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
					'votes' => $this->voteMapper->findByResolutionId($resolution->getId()),
				],
			);
		}
		return $result;
	}
}

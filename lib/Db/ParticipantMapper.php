<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Participant>
 */
class ParticipantMapper extends QBMapper {
	public const TABLE_NAME = 'sitzungen_participants';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE_NAME, Participant::class);
	}

	/**
	 * @return Participant[]
	 * @throws \OCP\DB\Exception
	 */
	public function findByMeetingId(int $meetingId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('meeting_id', $qb->createNamedParameter($meetingId, IQueryBuilder::PARAM_INT)))
			->orderBy('participant_timestamp', 'ASC')
			->addOrderBy('id', 'ASC');

		return $this->findEntities($qb);
	}

	/**
	 * @throws \OCP\DB\Exception
	 */
	public function deleteByMeetingId(int $meetingId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('meeting_id', $qb->createNamedParameter($meetingId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}

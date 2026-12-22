<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Meeting>
 */
class MeetingMapper extends QBMapper {
	public const TABLE_NAME = 'sitzungen_meetings';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE_NAME, Meeting::class);
	}

	/**
	 * @return Meeting[]
	 * @throws \OCP\DB\Exception
	 */
	public function findAll(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->orderBy('start_date', 'DESC');

		return $this->findEntities($qb);
	}

	/**
	 * Detach all meetings from a deleted meeting type.
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function clearTypeId(int $typeId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('type_id', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->where($qb->expr()->eq('type_id', $qb->createNamedParameter($typeId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function findById(int $id): Meeting {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));

		return $this->findEntity($qb);
	}

	/**
	 * Latest ended meeting before the given meeting's start date.
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function findPreviousEndedMeeting(Meeting $meeting): ?Meeting {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter(Meeting::STATUS_ENDED)))
			->andWhere($qb->expr()->lt(
				'start_date',
				$qb->createNamedParameter($meeting->getStartDate(), IQueryBuilder::PARAM_DATETIME_MUTABLE),
			))
			->orderBy('start_date', 'DESC')
			->setMaxResults(1);

		$meetings = $this->findEntities($qb);
		return $meetings[0] ?? null;
	}
}

<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<ResolutionVote>
 */
class ResolutionVoteMapper extends QBMapper {
	public const TABLE_NAME = 'sitzungen_resolution_votes';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE_NAME, ResolutionVote::class);
	}

	/**
	 * @return ResolutionVote[]
	 * @throws \OCP\DB\Exception
	 */
	public function findByResolutionId(int $resolutionId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('resolution_id', $qb->createNamedParameter($resolutionId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');

		return $this->findEntities($qb);
	}

	/**
	 * @throws \OCP\DB\Exception
	 */
	public function findByResolutionAndUser(int $resolutionId, string $userId): ?ResolutionVote {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('resolution_id', $qb->createNamedParameter($resolutionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));

		$votes = $this->findEntities($qb);
		return $votes[0] ?? null;
	}

	/**
	 * @throws \OCP\DB\Exception
	 */
	public function deleteByResolutionId(int $resolutionId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('resolution_id', $qb->createNamedParameter($resolutionId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}

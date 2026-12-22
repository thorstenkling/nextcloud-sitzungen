<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<AuditLog>
 */
class AuditLogMapper extends QBMapper {
	public const TABLE_NAME = 'sitzungen_audit_logs';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE_NAME, AuditLog::class);
	}

	/**
	 * @return AuditLog[]
	 * @throws \OCP\DB\Exception
	 */
	public function findByMeetingId(int $meetingId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('meeting_id', $qb->createNamedParameter($meetingId, IQueryBuilder::PARAM_INT)))
			->orderBy('created_at', 'ASC')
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

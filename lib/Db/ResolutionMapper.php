<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Resolution>
 */
class ResolutionMapper extends QBMapper {
	public const TABLE_NAME = 'sitzungen_resolutions';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE_NAME, Resolution::class);
	}

	/**
	 * @return Resolution[]
	 * @throws \OCP\DB\Exception
	 */
	public function findAll(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC');

		return $this->findEntities($qb);
	}

	/**
	 * @return Resolution[]
	 * @throws \OCP\DB\Exception
	 */
	public function findByMeetingId(int $meetingId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('meeting_id', $qb->createNamedParameter($meetingId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');

		return $this->findEntities($qb);
	}

	/**
	 * Returns the resolution of an agenda item, if any (the UI models one
	 * Beschluss per TOP; the first match wins if several exist).
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function findByAgendaItemId(int $agendaItemId): ?Resolution {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('agenda_item_id', $qb->createNamedParameter($agendaItemId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults(1);

		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function findById(int $id): Resolution {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));

		return $this->findEntity($qb);
	}

	/**
	 * Case-insensitive search in title and description.
	 *
	 * @return Resolution[]
	 * @throws \OCP\DB\Exception
	 */
	public function search(string $query): array {
		$qb = $this->db->getQueryBuilder();
		$pattern = '%' . mb_strtolower($this->escapeLikeParameter($query)) . '%';
		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->orX(
					$qb->expr()->like($qb->func()->lower('title'), $qb->createNamedParameter($pattern)),
					$qb->expr()->like($qb->func()->lower('description'), $qb->createNamedParameter($pattern)),
				)
			)
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC');

		return $this->findEntities($qb);
	}

	private function escapeLikeParameter(string $query): string {
		return addcslashes($query, '\\%_');
	}
}

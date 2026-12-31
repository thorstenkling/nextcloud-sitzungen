<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<TypeItem>
 */
class TypeItemMapper extends QBMapper {
	public const TABLE_NAME = 'sitzungen_type_items';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE_NAME, TypeItem::class);
	}

	/**
	 * @return TypeItem[]
	 * @throws \OCP\DB\Exception
	 */
	public function findAll(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName());

		return $this->findEntities($qb);
	}

	/**
	 * @return TypeItem[]
	 * @throws \OCP\DB\Exception
	 */
	public function findByTypeId(int $typeId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('type_id', $qb->createNamedParameter($typeId, IQueryBuilder::PARAM_INT)))
			->orderBy('position', 'ASC')
			->addOrderBy('id', 'ASC');

		return $this->findEntities($qb);
	}

	/**
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function findById(int $id): TypeItem {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));

		return $this->findEntity($qb);
	}

	/**
	 * Highest position currently used within a type, or -1 if it has no items.
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function getMaxPosition(int $typeId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->max('position'))
			->from($this->getTableName())
			->where($qb->expr()->eq('type_id', $qb->createNamedParameter($typeId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$max = $result->fetchOne();
		$result->closeCursor();

		return $max === null || $max === false ? -1 : (int)$max;
	}

	/**
	 * @throws \OCP\DB\Exception
	 */
	public function deleteByTypeId(int $typeId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('type_id', $qb->createNamedParameter($typeId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}

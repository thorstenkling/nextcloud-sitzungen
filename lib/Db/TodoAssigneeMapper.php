<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<TodoAssignee>
 */
class TodoAssigneeMapper extends QBMapper {
	public const TABLE_NAME = 'sitzungen_todo_assignees';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE_NAME, TodoAssignee::class);
	}

	/**
	 * @return TodoAssignee[]
	 * @throws \OCP\DB\Exception
	 */
	public function findAll(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName());

		return $this->findEntities($qb);
	}

	/**
	 * @return TodoAssignee[]
	 * @throws \OCP\DB\Exception
	 */
	public function findByTodoId(int $todoId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('todo_id', $qb->createNamedParameter($todoId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');

		return $this->findEntities($qb);
	}

	/**
	 * @throws \OCP\DB\Exception
	 */
	public function deleteByTodoId(int $todoId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('todo_id', $qb->createNamedParameter($todoId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}

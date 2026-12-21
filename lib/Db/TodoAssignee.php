<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getTodoId()
 * @method void setTodoId(int $todoId)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 */
class TodoAssignee extends Entity implements \JsonSerializable {
	/** @var ?int */
	protected $todoId = null;

	/** @var ?string */
	protected $userId = null;

	public function __construct() {
		$this->addType('todoId', 'int');
		$this->addType('userId', 'string');
	}

	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'todoId' => $this->getTodoId(),
			'userId' => $this->getUserId(),
		];
	}
}

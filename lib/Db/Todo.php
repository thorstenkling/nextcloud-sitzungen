<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getAgendaItemId()
 * @method void setAgendaItemId(int $agendaItemId)
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method ?string getDescription()
 * @method void setDescription(?string $description)
 * @method ?\DateTime getDeadline()
 * @method void setDeadline(?\DateTime $deadline)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $updatedAt)
 */
class Todo extends Entity implements \JsonSerializable {
	public const STATUS_OPEN = 'open';
	public const STATUS_DONE = 'done';

	public const STATUSES = [
		self::STATUS_OPEN,
		self::STATUS_DONE,
	];

	/** @var ?int */
	protected $agendaItemId = null;

	/** @var ?string */
	protected $title = null;

	/** @var ?string */
	protected $description = null;

	/** @var ?\DateTime */
	protected $deadline = null;

	/** @var ?string */
	protected $status = null;

	/** @var ?string */
	protected $createdBy = null;

	/** @var ?\DateTime */
	protected $createdAt = null;

	/** @var ?\DateTime */
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('agendaItemId', 'int');
		$this->addType('title', 'string');
		$this->addType('description', 'string');
		$this->addType('deadline', 'datetime');
		$this->addType('status', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}

	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'agendaItemId' => $this->getAgendaItemId(),
			'title' => $this->getTitle(),
			'description' => $this->getDescription(),
			'deadline' => $this->getDeadline()?->format(\DateTime::ATOM),
			'status' => $this->getStatus(),
			'createdBy' => $this->getCreatedBy(),
			'createdAt' => $this->getCreatedAt()?->format(\DateTime::ATOM),
			'updatedAt' => $this->getUpdatedAt()?->format(\DateTime::ATOM),
		];
	}
}

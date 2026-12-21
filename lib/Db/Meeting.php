<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method \DateTime getStartDate()
 * @method void setStartDate(\DateTime $startDate)
 * @method ?\DateTime getEndDate()
 * @method void setEndDate(?\DateTime $endDate)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method bool getAgendaFinalized()
 * @method void setAgendaFinalized(bool $agendaFinalized)
 * @method ?string getMinuteTaker()
 * @method void setMinuteTaker(?string $minuteTaker)
 * @method ?\DateTime getStartedAt()
 * @method void setStartedAt(?\DateTime $startedAt)
 * @method ?\DateTime getEndedAt()
 * @method void setEndedAt(?\DateTime $endedAt)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $updatedAt)
 */
class Meeting extends Entity implements \JsonSerializable {
	public const STATUS_PLANNED = 'planned';
	public const STATUS_ACTIVE = 'active';
	public const STATUS_ENDED = 'ended';

	public const STATUSES = [
		self::STATUS_PLANNED,
		self::STATUS_ACTIVE,
		self::STATUS_ENDED,
	];

	/** @var ?string */
	protected $title = null;

	/** @var ?\DateTime */
	protected $startDate = null;

	/** @var ?\DateTime */
	protected $endDate = null;

	/** @var ?string */
	protected $status = null;

	/** @var ?bool */
	protected $agendaFinalized = null;

	/** @var ?string */
	protected $minuteTaker = null;

	/** @var ?\DateTime */
	protected $startedAt = null;

	/** @var ?\DateTime */
	protected $endedAt = null;

	/** @var ?string */
	protected $createdBy = null;

	/** @var ?\DateTime */
	protected $createdAt = null;

	/** @var ?\DateTime */
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('title', 'string');
		$this->addType('startDate', 'datetime');
		$this->addType('endDate', 'datetime');
		$this->addType('status', 'string');
		$this->addType('agendaFinalized', 'bool');
		$this->addType('minuteTaker', 'string');
		$this->addType('startedAt', 'datetime');
		$this->addType('endedAt', 'datetime');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}

	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'title' => $this->getTitle(),
			'startDate' => $this->getStartDate()?->format(\DateTime::ATOM),
			'endDate' => $this->getEndDate()?->format(\DateTime::ATOM),
			'status' => $this->getStatus(),
			'agendaFinalized' => $this->getAgendaFinalized(),
			'minuteTaker' => $this->getMinuteTaker(),
			'startedAt' => $this->getStartedAt()?->format(\DateTime::ATOM),
			'endedAt' => $this->getEndedAt()?->format(\DateTime::ATOM),
			'createdBy' => $this->getCreatedBy(),
			'createdAt' => $this->getCreatedAt()?->format(\DateTime::ATOM),
			'updatedAt' => $this->getUpdatedAt()?->format(\DateTime::ATOM),
		];
	}
}

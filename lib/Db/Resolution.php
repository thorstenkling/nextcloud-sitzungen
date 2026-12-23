<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getMeetingId()
 * @method void setMeetingId(int $meetingId)
 * @method int getAgendaItemId()
 * @method void setAgendaItemId(int $agendaItemId)
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method ?string getDescription()
 * @method void setDescription(?string $description)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 * @method ?string getResult()
 * @method void setResult(?string $result)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $updatedAt)
 */
class Resolution extends Entity implements \JsonSerializable {
	public const RESULT_UNANIMOUS = 'unanimous';
	public const RESULT_ADOPTED = 'adopted';
	public const RESULT_REJECTED = 'rejected';

	public const RESULTS = [
		self::RESULT_UNANIMOUS,
		self::RESULT_ADOPTED,
		self::RESULT_REJECTED,
	];

	/** @var ?int */
	protected $meetingId = null;

	/** @var ?int */
	protected $agendaItemId = null;

	/** @var ?string */
	protected $title = null;

	/** @var ?string */
	protected $description = null;

	/** @var ?string */
	protected $createdBy = null;

	/** @var ?string */
	protected $result = null;

	/** @var ?\DateTime */
	protected $createdAt = null;

	/** @var ?\DateTime */
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('meetingId', 'int');
		$this->addType('agendaItemId', 'int');
		$this->addType('title', 'string');
		$this->addType('description', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('result', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}

	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'meetingId' => $this->getMeetingId(),
			'agendaItemId' => $this->getAgendaItemId(),
			'title' => $this->getTitle(),
			'description' => $this->getDescription(),
			'createdBy' => $this->getCreatedBy(),
			'result' => $this->getResult(),
			'createdAt' => $this->getCreatedAt()?->format(\DateTime::ATOM),
			'updatedAt' => $this->getUpdatedAt()?->format(\DateTime::ATOM),
		];
	}
}

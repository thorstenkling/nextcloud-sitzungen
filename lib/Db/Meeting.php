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
 * @method ?\DateTime getAgendaSentAt()
 * @method void setAgendaSentAt(?\DateTime $agendaSentAt)
 * @method ?\DateTime getAgendaChangedAt()
 * @method void setAgendaChangedAt(?\DateTime $agendaChangedAt)
 * @method bool getAgendaApproved()
 * @method void setAgendaApproved(bool $agendaApproved)
 * @method string getProtocolStatus()
 * @method void setProtocolStatus(string $protocolStatus)
 * @method ?string getMinuteTaker()
 * @method void setMinuteTaker(?string $minuteTaker)
 * @method ?string getLocation()
 * @method void setLocation(?string $location)
 * @method ?string getChair()
 * @method void setChair(?string $chair)
 * @method ?int getTypeId()
 * @method void setTypeId(?int $typeId)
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
 * @method ?string getProtocolPdfPath()
 * @method void setProtocolPdfPath(?string $protocolPdfPath)
 * @method ?string getProtocolPdfOwner()
 * @method void setProtocolPdfOwner(?string $protocolPdfOwner)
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

	public const PROTOCOL_STATUS_DRAFT = 'draft';
	public const PROTOCOL_STATUS_PENDING_APPROVAL = 'pending_approval';
	public const PROTOCOL_STATUS_APPROVED = 'approved';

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

	/** @var ?\DateTime */
	protected $agendaSentAt = null;

	/** @var ?\DateTime */
	protected $agendaChangedAt = null;

	/** @var ?bool */
	protected $agendaApproved = null;

	/** @var ?string */
	protected $protocolStatus = null;

	/** @var ?string */
	protected $minuteTaker = null;

	/** @var ?string */
	protected $location = null;

	/** @var ?string */
	protected $chair = null;

	/** @var ?int */
	protected $typeId = null;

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

	/** @var ?string */
	protected $protocolPdfPath = null;

	/** @var ?string */
	protected $protocolPdfOwner = null;

	public function __construct() {
		$this->addType('title', 'string');
		$this->addType('startDate', 'datetime');
		$this->addType('endDate', 'datetime');
		$this->addType('status', 'string');
		$this->addType('agendaFinalized', 'bool');
		$this->addType('agendaSentAt', 'datetime');
		$this->addType('agendaChangedAt', 'datetime');
		$this->addType('agendaApproved', 'bool');
		$this->addType('protocolStatus', 'string');
		$this->addType('minuteTaker', 'string');
		$this->addType('location', 'string');
		$this->addType('chair', 'string');
		$this->addType('typeId', 'int');
		$this->addType('startedAt', 'datetime');
		$this->addType('endedAt', 'datetime');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
		$this->addType('protocolPdfPath', 'string');
		$this->addType('protocolPdfOwner', 'string');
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
			'agendaSentAt' => $this->getAgendaSentAt()?->format(\DateTime::ATOM),
			// true when the TOP list was modified after the agenda was sent;
			// re-enables the "Tagesordnung verschicken" button
			'agendaChangedSinceSent' => $this->getAgendaSentAt() !== null
				&& $this->getAgendaChangedAt() !== null
				&& $this->getAgendaChangedAt() > $this->getAgendaSentAt(),
			'agendaApproved' => $this->getAgendaApproved(),
			'protocolStatus' => $this->getProtocolStatus(),
			'minuteTaker' => $this->getMinuteTaker(),
			'location' => $this->getLocation(),
			'chair' => $this->getChair(),
			'typeId' => $this->getTypeId(),
			'startedAt' => $this->getStartedAt()?->format(\DateTime::ATOM),
			'endedAt' => $this->getEndedAt()?->format(\DateTime::ATOM),
			'createdBy' => $this->getCreatedBy(),
			'createdAt' => $this->getCreatedAt()?->format(\DateTime::ATOM),
			'updatedAt' => $this->getUpdatedAt()?->format(\DateTime::ATOM),
			'protocolPdfAvailable' => $this->getProtocolPdfPath() !== null,
		];
	}
}

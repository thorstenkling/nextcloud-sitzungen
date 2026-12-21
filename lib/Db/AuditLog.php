<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getMeetingId()
 * @method void setMeetingId(int $meetingId)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getAction()
 * @method void setAction(string $action)
 * @method string getEntityType()
 * @method void setEntityType(string $entityType)
 * @method ?int getEntityId()
 * @method void setEntityId(?int $entityId)
 * @method ?string getDetails()
 * @method void setDetails(?string $details)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 */
class AuditLog extends Entity implements \JsonSerializable {
	public const ENTITY_MEETING = 'meeting';
	public const ENTITY_PROTOCOL_ENTRY = 'protocol_entry';
	public const ENTITY_PARTICIPANT = 'participant';
	public const ENTITY_RESOLUTION = 'resolution';

	/** @var ?int */
	protected $meetingId = null;

	/** @var ?string */
	protected $userId = null;

	/** @var ?string */
	protected $action = null;

	/** @var ?string */
	protected $entityType = null;

	/** @var ?int */
	protected $entityId = null;

	/** @var ?string */
	protected $details = null;

	/** @var ?\DateTime */
	protected $createdAt = null;

	public function __construct() {
		$this->addType('meetingId', 'int');
		$this->addType('userId', 'string');
		$this->addType('action', 'string');
		$this->addType('entityType', 'string');
		$this->addType('entityId', 'int');
		$this->addType('details', 'string');
		$this->addType('createdAt', 'datetime');
	}

	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'meetingId' => $this->getMeetingId(),
			'userId' => $this->getUserId(),
			'action' => $this->getAction(),
			'entityType' => $this->getEntityType(),
			'entityId' => $this->getEntityId(),
			'details' => $this->getDetails(),
			'createdAt' => $this->getCreatedAt()?->format(\DateTime::ATOM),
		];
	}
}

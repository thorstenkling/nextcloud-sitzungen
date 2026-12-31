<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getMeetingId()
 * @method void setMeetingId(int $meetingId)
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method ?string getDetails()
 * @method void setDetails(?string $details)
 * @method int getPosition()
 * @method void setPosition(int $position)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 * @method ?string getDetailsLockedBy()
 * @method void setDetailsLockedBy(?string $detailsLockedBy)
 * @method ?\DateTime getDetailsLockedAt()
 * @method void setDetailsLockedAt(?\DateTime $detailsLockedAt)
 * @method bool getFromTypeDefault()
 * @method void setFromTypeDefault(bool $fromTypeDefault)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $updatedAt)
 */
class AgendaItem extends Entity implements \JsonSerializable {
	/** @var ?int */
	protected $meetingId = null;

	/** @var ?string */
	protected $title = null;

	/** @var ?string sanitized HTML of the line item details */
	protected $details = null;

	/** @var ?int */
	protected $position = null;

	/** @var ?string */
	protected $createdBy = null;

	/** @var ?string user id holding the details edit lock */
	protected $detailsLockedBy = null;

	/** @var ?\DateTime when the details edit lock was last renewed */
	protected $detailsLockedAt = null;

	/** @var ?bool */
	protected $fromTypeDefault = null;

	/** @var ?\DateTime */
	protected $createdAt = null;

	/** @var ?\DateTime */
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('meetingId', 'int');
		$this->addType('title', 'string');
		$this->addType('details', 'string');
		$this->addType('position', 'int');
		$this->addType('createdBy', 'string');
		$this->addType('detailsLockedBy', 'string');
		$this->addType('detailsLockedAt', 'datetime');
		$this->addType('fromTypeDefault', 'bool');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}

	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'meetingId' => $this->getMeetingId(),
			'title' => $this->getTitle(),
			'details' => $this->getDetails(),
			'position' => $this->getPosition(),
			'createdBy' => $this->getCreatedBy(),
			'fromTypeDefault' => $this->getFromTypeDefault() ?? false,
			'createdAt' => $this->getCreatedAt()?->format(\DateTime::ATOM),
			'updatedAt' => $this->getUpdatedAt()?->format(\DateTime::ATOM),
		];
	}
}

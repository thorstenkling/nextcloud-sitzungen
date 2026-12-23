<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getTypeId()
 * @method void setTypeId(int $typeId)
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method ?string getDetails()
 * @method void setDetails(?string $details)
 * @method int getPosition()
 * @method void setPosition(int $position)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $updatedAt)
 */
class TypeItem extends Entity implements \JsonSerializable {
	/** @var ?int */
	protected $typeId = null;

	/** @var ?string */
	protected $title = null;

	/** @var ?string sanitized HTML of the default line item details */
	protected $details = null;

	/** @var ?int */
	protected $position = null;

	/** @var ?\DateTime */
	protected $createdAt = null;

	/** @var ?\DateTime */
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('typeId', 'int');
		$this->addType('title', 'string');
		$this->addType('details', 'string');
		$this->addType('position', 'int');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}

	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'typeId' => $this->getTypeId(),
			'title' => $this->getTitle(),
			'details' => $this->getDetails(),
			'position' => $this->getPosition(),
			'createdAt' => $this->getCreatedAt()?->format(\DateTime::ATOM),
			'updatedAt' => $this->getUpdatedAt()?->format(\DateTime::ATOM),
		];
	}
}

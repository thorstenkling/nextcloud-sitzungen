<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getName()
 * @method void setName(string $name)
 * @method ?string getDefaultLocation()
 * @method void setDefaultLocation(?string $defaultLocation)
 * @method ?string getDefaultTime()
 * @method void setDefaultTime(?string $defaultTime)
 * @method int getPosition()
 * @method void setPosition(int $position)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $updatedAt)
 */
class MeetingType extends Entity implements \JsonSerializable {
	/** @var ?string */
	protected $name = null;

	/** @var ?string */
	protected $defaultLocation = null;

	/** @var ?string */
	protected $defaultTime = null;

	/** @var ?int */
	protected $position = null;

	/** @var ?\DateTime */
	protected $createdAt = null;

	/** @var ?\DateTime */
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('name', 'string');
		$this->addType('defaultLocation', 'string');
		$this->addType('defaultTime', 'string');
		$this->addType('position', 'int');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}

	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'name' => $this->getName(),
			'defaultLocation' => $this->getDefaultLocation(),
			'defaultTime' => $this->getDefaultTime(),
			'position' => $this->getPosition(),
			'createdAt' => $this->getCreatedAt()?->format(\DateTime::ATOM),
			'updatedAt' => $this->getUpdatedAt()?->format(\DateTime::ATOM),
		];
	}
}

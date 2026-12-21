<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getAgendaItemId()
 * @method void setAgendaItemId(int $agendaItemId)
 * @method string getAuthor()
 * @method void setAuthor(string $author)
 * @method string getContent()
 * @method void setContent(string $content)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $updatedAt)
 */
class ProtocolEntry extends Entity implements \JsonSerializable {
	/** @var ?int */
	protected $agendaItemId = null;

	/** @var ?string */
	protected $author = null;

	/** @var ?string */
	protected $content = null;

	/** @var ?\DateTime */
	protected $createdAt = null;

	/** @var ?\DateTime */
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('agendaItemId', 'int');
		$this->addType('author', 'string');
		$this->addType('content', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}

	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'agendaItemId' => $this->getAgendaItemId(),
			'author' => $this->getAuthor(),
			'content' => $this->getContent(),
			'createdAt' => $this->getCreatedAt()?->format(\DateTime::ATOM),
			'updatedAt' => $this->getUpdatedAt()?->format(\DateTime::ATOM),
		];
	}
}

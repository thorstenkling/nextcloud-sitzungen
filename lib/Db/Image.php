<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getFileName()
 * @method void setFileName(string $fileName)
 * @method string getUploadedBy()
 * @method void setUploadedBy(string $uploadedBy)
 * @method ?int getProtocolEntryId()
 * @method void setProtocolEntryId(?int $protocolEntryId)
 * @method ?int getAgendaItemId()
 * @method void setAgendaItemId(?int $agendaItemId)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 */
class Image extends Entity implements \JsonSerializable {
	/** @var ?string */
	protected $fileName = null;

	/** @var ?string */
	protected $uploadedBy = null;

	/** @var ?int */
	protected $protocolEntryId = null;

	/** @var ?int */
	protected $agendaItemId = null;

	/** @var ?\DateTime */
	protected $createdAt = null;

	public function __construct() {
		$this->addType('fileName', 'string');
		$this->addType('uploadedBy', 'string');
		$this->addType('protocolEntryId', 'int');
		$this->addType('agendaItemId', 'int');
		$this->addType('createdAt', 'datetime');
	}

	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'fileName' => $this->getFileName(),
			'uploadedBy' => $this->getUploadedBy(),
			'protocolEntryId' => $this->getProtocolEntryId(),
			'agendaItemId' => $this->getAgendaItemId(),
			'createdAt' => $this->getCreatedAt()?->format(\DateTime::ATOM),
		];
	}
}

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
 * @method int getVotesYes()
 * @method void setVotesYes(int $votesYes)
 * @method int getVotesNo()
 * @method void setVotesNo(int $votesNo)
 * @method int getVotesAbstention()
 * @method void setVotesAbstention(int $votesAbstention)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $updatedAt)
 */
class Resolution extends Entity implements \JsonSerializable {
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

	/** @var ?int */
	protected $votesYes = null;

	/** @var ?int */
	protected $votesNo = null;

	/** @var ?int */
	protected $votesAbstention = null;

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
		$this->addType('votesYes', 'int');
		$this->addType('votesNo', 'int');
		$this->addType('votesAbstention', 'int');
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
			'votesYes' => $this->getVotesYes(),
			'votesNo' => $this->getVotesNo(),
			'votesAbstention' => $this->getVotesAbstention(),
			'createdAt' => $this->getCreatedAt()?->format(\DateTime::ATOM),
			'updatedAt' => $this->getUpdatedAt()?->format(\DateTime::ATOM),
		];
	}
}

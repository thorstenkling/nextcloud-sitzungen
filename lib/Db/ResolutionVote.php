<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getResolutionId()
 * @method void setResolutionId(int $resolutionId)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getVote()
 * @method void setVote(string $vote)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $updatedAt)
 */
class ResolutionVote extends Entity implements \JsonSerializable {
	public const VOTE_YES = 'yes';
	public const VOTE_NO = 'no';
	public const VOTE_ABSTENTION = 'abstention';

	public const VOTES = [
		self::VOTE_YES,
		self::VOTE_NO,
		self::VOTE_ABSTENTION,
	];

	/** @var ?int */
	protected $resolutionId = null;

	/** @var ?string */
	protected $userId = null;

	/** @var ?string */
	protected $vote = null;

	/** @var ?\DateTime */
	protected $createdAt = null;

	/** @var ?\DateTime */
	protected $updatedAt = null;

	public function __construct() {
		$this->addType('resolutionId', 'int');
		$this->addType('userId', 'string');
		$this->addType('vote', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}

	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'resolutionId' => $this->getResolutionId(),
			'userId' => $this->getUserId(),
			'vote' => $this->getVote(),
			'createdAt' => $this->getCreatedAt()?->format(\DateTime::ATOM),
			'updatedAt' => $this->getUpdatedAt()?->format(\DateTime::ATOM),
		];
	}
}

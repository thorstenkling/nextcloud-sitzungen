<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getMeetingId()
 * @method void setMeetingId(int $meetingId)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method \DateTime getParticipantTimestamp()
 * @method void setParticipantTimestamp(\DateTime $participantTimestamp)
 */
class Participant extends Entity implements \JsonSerializable {
	/** @var ?int */
	protected $meetingId = null;

	/** @var ?string */
	protected $userId = null;

	/** @var ?\DateTime */
	protected $participantTimestamp = null;

	public function __construct() {
		$this->addType('meetingId', 'int');
		$this->addType('userId', 'string');
		$this->addType('participantTimestamp', 'datetime');
	}

	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'meetingId' => $this->getMeetingId(),
			'userId' => $this->getUserId(),
			'participantTimestamp' => $this->getParticipantTimestamp()?->format(\DateTime::ATOM),
		];
	}
}

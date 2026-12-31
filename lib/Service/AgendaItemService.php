<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\Db\AgendaItem;
use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\Meeting;
use OCA\Sitzungen\Db\MeetingMapper;
use OCA\Sitzungen\Exception\ConflictException;
use OCA\Sitzungen\Exception\ForbiddenException;
use OCP\IUserManager;

/**
 * Agenda item (TOP) use cases. All permission checks happen here,
 * not in controllers.
 */
class AgendaItemService {
	/** Seconds a details edit lock stays valid without renewal */
	public const DETAILS_LOCK_TTL = 120;

	public function __construct(
		private AgendaItemMapper $agendaItemMapper,
		private MeetingMapper $meetingMapper,
		private RoleService $roleService,
		private RichTextSanitizer $richTextSanitizer,
		private ImageService $imageService,
		private IUserManager $userManager,
	) {
	}

	/**
	 * @throws ConflictException if the meeting is approved or its agenda is
	 *                           finalized (read-only)
	 */
	private function requireEditableAgenda(Meeting $meeting): void {
		if ($meeting->getProtocolStatus() === Meeting::PROTOCOL_STATUS_APPROVED) {
			throw new ConflictException('Eine genehmigte Sitzung ist schreibgeschützt');
		}
		if ($meeting->getAgendaFinalized()) {
			throw new ConflictException('Die Tagesordnung ist genehmigt und schreibgeschützt');
		}
	}

	/**
	 * Records that the TOP list was modified. Compared against
	 * agenda_sent_at this re-enables "Tagesordnung verschicken" when the
	 * agenda is changed after it was sent.
	 */
	private function touchAgendaChanged(Meeting $meeting): void {
		$meeting->setAgendaChangedAt(new \DateTime('now'));
		$this->meetingMapper->update($meeting);
	}

	/**
	 * Whether the given user is the Schriftführer (minute-taker) of a
	 * started (active or ended), not approved meeting. The Schriftführer
	 * may edit TOP titles and details once the meeting has started, even
	 * after the agenda was finalized; approved protocols stay read-only
	 * for everyone.
	 */
	private function isMinuteTakerEdit(Meeting $meeting, string $userId): bool {
		return $meeting->getMinuteTaker() === $userId
			&& in_array($meeting->getStatus(), [Meeting::STATUS_ACTIVE, Meeting::STATUS_ENDED], true)
			&& $meeting->getProtocolStatus() !== Meeting::PROTOCOL_STATUS_APPROVED;
	}

	/**
	 * Whether the given user may manage the TOP list of the meeting
	 * (delete and move TOPs): the Vorsitzender (chair group) or the
	 * Schriftführer of the meeting, who must be a board member.
	 */
	private function isChairOrMinuteTaker(Meeting $meeting, string $userId): bool {
		return $this->roleService->isChair()
			|| ($this->roleService->isBoardMember() && $meeting->getMinuteTaker() === $userId);
	}

	/**
	 * Builds the lock info array of an item, or null when the item is not
	 * effectively locked (no lock or the lock expired).
	 *
	 * @return array{lockedBy: string, lockedByDisplayName: string, lockedAt: string, expiresAt: string}|null
	 */
	private function detailsLockInfo(AgendaItem $item): ?array {
		$lockedBy = $item->getDetailsLockedBy();
		$lockedAt = $item->getDetailsLockedAt();
		if ($lockedBy === null || $lockedBy === '' || $lockedAt === null) {
			return null;
		}
		$expiresAt = (clone $lockedAt)->modify('+' . self::DETAILS_LOCK_TTL . ' seconds');
		if ($expiresAt <= new \DateTime('now')) {
			return null;
		}
		$user = $this->userManager->get($lockedBy);
		return [
			'lockedBy' => $lockedBy,
			'lockedByDisplayName' => $user?->getDisplayName() ?? $lockedBy,
			'lockedAt' => $lockedAt->format(\DateTime::ATOM),
			'expiresAt' => $expiresAt->format(\DateTime::ATOM),
		];
	}

	/**
	 * Current effective details lock of an item (null when free or expired).
	 *
	 * @return array{lockedBy: string, lockedByDisplayName: string, lockedAt: string, expiresAt: string}|null
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\DB\Exception
	 */
	public function getDetailsLock(int $id): ?array {
		return $this->detailsLockInfo($this->agendaItemMapper->findById($id));
	}

	/**
	 * Acquires (or renews) the details edit lock of an item for the current
	 * user. Same permissions as editing the details: any board member
	 * while the agenda is editable, or the Schriftführer in started
	 * meetings. With $force an existing
	 * lock of another user is overridden (they lose their unsaved changes).
	 *
	 * @return array{lockedBy: string, lockedByDisplayName: string, lockedAt: string, expiresAt: string}
	 * @throws ForbiddenException
	 * @throws ConflictException if another user holds a valid lock and $force is false
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function acquireDetailsLock(int $id, bool $force = false): array {
		$userId = $this->roleService->getCurrentUserId();
		if ($userId === null) {
			throw new ForbiddenException('Anmeldung erforderlich');
		}

		$item = $this->agendaItemMapper->findById($id);
		$meeting = $this->meetingMapper->findById($item->getMeetingId());
		if (!$this->isMinuteTakerEdit($meeting, $userId)) {
			$this->requireEditableAgenda($meeting);
			$this->roleService->requireBoardMember();
		}

		$lock = $this->detailsLockInfo($item);
		if ($lock !== null && $lock['lockedBy'] !== $userId && !$force) {
			throw new ConflictException('Die Details werden gerade von ' . $lock['lockedByDisplayName'] . ' bearbeitet');
		}

		$now = new \DateTime('now');
		$item->setDetailsLockedBy($userId);
		$item->setDetailsLockedAt($now);
		$this->agendaItemMapper->update($item);

		$user = $this->userManager->get($userId);
		return [
			'lockedBy' => $userId,
			'lockedByDisplayName' => $user?->getDisplayName() ?? $userId,
			'lockedAt' => $now->format(\DateTime::ATOM),
			'expiresAt' => (clone $now)->modify('+' . self::DETAILS_LOCK_TTL . ' seconds')->format(\DateTime::ATOM),
		];
	}

	/**
	 * Releases the current user's details lock of an item. Locks of other
	 * users are left untouched.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\DB\Exception
	 */
	public function releaseDetailsLock(int $id): void {
		$userId = $this->roleService->getCurrentUserId();
		if ($userId === null) {
			return;
		}
		$item = $this->agendaItemMapper->findById($id);
		if ($item->getDetailsLockedBy() === $userId) {
			$item->setDetailsLockedBy(null);
			$item->setDetailsLockedAt(null);
			$this->agendaItemMapper->update($item);
		}
	}

	/**
	 * @throws ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the meeting does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function createItem(int $meetingId, string $title, ?int $position = null): AgendaItem {
		$userId = $this->roleService->requireBoardMember();
		// 404 if the meeting does not exist
		$meeting = $this->meetingMapper->findById($meetingId);
		$this->requireEditableAgenda($meeting);

		// without an explicit position the new item is appended at the end
		if ($position === null) {
			$position = $this->agendaItemMapper->getMaxPosition($meetingId) + 1;
		}

		$now = new \DateTime('now');
		$item = new AgendaItem();
		$item->setMeetingId($meetingId);
		$item->setTitle($title);
		$item->setPosition($position);
		$item->setCreatedBy($userId);
		$item->setCreatedAt($now);
		$item->setUpdatedAt($now);

		$item = $this->agendaItemMapper->insert($item);
		$this->touchAgendaChanged($meeting);

		return $item;
	}

	/**
	 * Edit title, details and/or position. While the agenda is editable
	 * (meeting preparation), any board member may edit the details of
	 * any TOP, regardless of who created it; titles remain restricted to
	 * the item's creator and the chair. Once the meeting has started
	 * (active or ended), the Schriftführer (minute-taker) may also edit
	 * titles and details, even after the agenda was finalized. Position
	 * changes are restricted to the chair and the Schriftführer. Details
	 * saves are rejected when another user holds a valid details lock.
	 *
	 * @throws ForbiddenException
	 * @throws ConflictException if the meeting is approved/finalized or the
	 *                           details are locked by another user
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function updateItem(int $id, ?string $title, ?int $position, ?string $details = null): AgendaItem {
		$userId = $this->roleService->getCurrentUserId();
		if ($userId === null) {
			throw new ForbiddenException('Anmeldung erforderlich');
		}

		$item = $this->agendaItemMapper->findById($id);
		$meeting = $this->meetingMapper->findById($item->getMeetingId());
		$isChair = $this->roleService->isChair();
		$minuteTakerEdit = $this->isMinuteTakerEdit($meeting, $userId);

		if ($position !== null) {
			$this->requireEditableAgenda($meeting);
			if (!$this->isChairOrMinuteTaker($meeting, $userId)) {
				throw new ForbiddenException('Nur die Sitzungsleitung oder der Schriftführer kann die Position ändern');
			}
		}
		if ($title !== null && !$minuteTakerEdit) {
			$this->requireEditableAgenda($meeting);
			if (!$isChair && $item->getCreatedBy() !== $userId) {
				throw new ForbiddenException('Nur der Ersteller des Punktes oder die Sitzungsleitung kann den Titel ändern');
			}
		}
		if ($details !== null && !$minuteTakerEdit) {
			// Details may be edited by any board member while the agenda
			// is editable (meeting preparation), regardless of who
			// created the TOP — this improves collaboration.
			$this->requireEditableAgenda($meeting);
			$this->roleService->requireBoardMember();
		}

		if ($title !== null) {
			$item->setTitle($title);
		}
		if ($details !== null) {
			$lock = $this->detailsLockInfo($item);
			if ($lock !== null && $lock['lockedBy'] !== $userId) {
				throw new ConflictException('Die Details werden gerade von ' . $lock['lockedByDisplayName'] . ' bearbeitet');
			}
			$sanitized = trim($this->richTextSanitizer->sanitize($details));
			$item->setDetails($sanitized === '' ? null : $sanitized);
			if ($lock !== null) {
				// renew the own lock on every save
				$item->setDetailsLockedAt(new \DateTime('now'));
			}
		}
		if ($position !== null) {
			$item->setPosition($position);
		}
		$item->setUpdatedAt(new \DateTime('now'));

		$item = $this->agendaItemMapper->update($item);
		$this->touchAgendaChanged($meeting);

		return $item;
	}

	/**
	 * Uploads an image attached to an agenda item's details. Same
	 * permissions as editing the item's details: any board member while
	 * the agenda is editable, or the Schriftführer in started meetings.
	 *
	 * @param array{name?: string, type?: string, tmp_name?: string, error?: int, size?: int} $file uploaded file info from IRequest::getUploadedFile()
	 * @return array{image: \OCA\Sitzungen\Db\Image, url: string}
	 * @throws ForbiddenException
	 * @throws ConflictException if the meeting is approved or its agenda is finalized
	 * @throws \InvalidArgumentException on invalid/unsupported upload
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function uploadImage(int $id, array $file): array {
		$userId = $this->roleService->getCurrentUserId();
		if ($userId === null) {
			throw new ForbiddenException('Anmeldung erforderlich');
		}

		$item = $this->agendaItemMapper->findById($id);
		$meeting = $this->meetingMapper->findById($item->getMeetingId());

		if (!$this->isMinuteTakerEdit($meeting, $userId)) {
			$this->requireEditableAgenda($meeting);
			$this->roleService->requireBoardMember();
		}

		return $this->imageService->storeUpload($file, $userId, null, $item->getId());
	}

	/**
	 * The item's creator can delete their own items; the chair and the
	 * Schriftführer of the meeting can delete any item.
	 *
	 * @throws ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function deleteItem(int $id): AgendaItem {
		$userId = $this->roleService->getCurrentUserId();
		if ($userId === null) {
			throw new ForbiddenException('Anmeldung erforderlich');
		}

		$item = $this->agendaItemMapper->findById($id);
		$meeting = $this->meetingMapper->findById($item->getMeetingId());
		$this->requireEditableAgenda($meeting);

		if (!$this->isChairOrMinuteTaker($meeting, $userId) && $item->getCreatedBy() !== $userId) {
			throw new ForbiddenException('Nur der Ersteller des Punktes, die Sitzungsleitung oder der Schriftführer kann diesen Punkt löschen');
		}

		$this->imageService->deleteForAgendaItem($item->getId());
		$deleted = $this->agendaItemMapper->delete($item);
		$this->touchAgendaChanged($meeting);

		return $deleted;
	}

	/**
	 * Reorder the agenda items of a meeting (drag & drop). Chair and
	 * Schriftführer only. The id list must contain exactly the meeting's
	 * item ids, each once; positions are assigned by list index.
	 *
	 * @param int[] $itemIds
	 * @return AgendaItem[]
	 * @throws ForbiddenException
	 * @throws \InvalidArgumentException if the id list does not match the meeting's items
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the meeting does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function reorder(int $meetingId, array $itemIds): array {
		$userId = $this->roleService->getCurrentUserId();
		if ($userId === null) {
			throw new ForbiddenException('Anmeldung erforderlich');
		}
		// 404 if the meeting does not exist
		$meeting = $this->meetingMapper->findById($meetingId);
		if (!$this->isChairOrMinuteTaker($meeting, $userId)) {
			throw new ForbiddenException('Nur die Sitzungsleitung oder der Schriftführer kann die Reihenfolge ändern');
		}
		$this->requireEditableAgenda($meeting);

		$itemIds = array_map('intval', $itemIds);
		$items = $this->agendaItemMapper->findByMeetingId($meetingId);

		if (count($itemIds) !== count($items) || count(array_unique($itemIds)) !== count($itemIds)) {
			throw new \InvalidArgumentException('Die ID-Liste muss jeden Tagesordnungspunkt der Sitzung genau einmal enthalten');
		}

		$byId = [];
		foreach ($items as $item) {
			$byId[$item->getId()] = $item;
		}
		foreach ($itemIds as $itemId) {
			if (!isset($byId[$itemId])) {
				throw new \InvalidArgumentException('Tagesordnungspunkt gehört nicht zu dieser Sitzung: ' . $itemId);
			}
		}

		$now = new \DateTime('now');
		$position = 0;
		foreach ($itemIds as $itemId) {
			$item = $byId[$itemId];
			$item->setPosition($position++);
			$item->setUpdatedAt($now);
			$this->agendaItemMapper->update($item);
		}
		$this->touchAgendaChanged($meeting);

		return $this->agendaItemMapper->findByMeetingId($meetingId);
	}
}

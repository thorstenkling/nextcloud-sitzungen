<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\AppInfo\Application;
use OCA\Sitzungen\Db\AgendaItem;
use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\AuditLog;
use OCA\Sitzungen\Db\AuditLogMapper;
use OCA\Sitzungen\Db\Meeting;
use OCA\Sitzungen\Db\MeetingMapper;
use OCA\Sitzungen\Db\MeetingTypeMapper;
use OCA\Sitzungen\Db\ParticipantMapper;
use OCA\Sitzungen\Db\ProtocolEntry;
use OCA\Sitzungen\Db\ProtocolEntryMapper;
use OCA\Sitzungen\Db\ResolutionMapper;
use OCA\Sitzungen\Db\TodoAssigneeMapper;
use OCA\Sitzungen\Db\TodoMapper;
use OCA\Sitzungen\Db\TypeItemMapper;
use OCA\Sitzungen\Exception\ConflictException;
use OCA\Sitzungen\Exception\ForbiddenException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Notification\IManager;

/**
 * Meeting use cases. All permission checks happen here, not in controllers.
 */
class MeetingService {
	public function __construct(
		private MeetingMapper $meetingMapper,
		private AgendaItemMapper $agendaItemMapper,
		private ProtocolEntryMapper $protocolEntryMapper,
		private ParticipantMapper $participantMapper,
		private RoleService $roleService,
		private AuditLogService $auditLogService,
		private IUserManager $userManager,
		private IManager $notificationManager,
		private ProtocolPdfService $protocolPdfService,
		private MeetingTypeMapper $meetingTypeMapper,
		private TypeItemMapper $typeItemMapper,
		private ResolutionMapper $resolutionMapper,
		private TodoMapper $todoMapper,
		private TodoAssigneeMapper $todoAssigneeMapper,
		private AuditLogMapper $auditLogMapper,
		private ImageService $imageService,
		private IMailer $mailer,
		private IURLGenerator $urlGenerator,
		private RichTextSanitizer $richTextSanitizer,
		private SettingsService $settingsService,
		private AgendaItemService $agendaItemService,
	) {
	}

	/**
	 * @return Meeting[]
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\DB\Exception
	 */
	public function listMeetings(): array {
		$this->roleService->requireBoardMember();
		return $this->meetingMapper->findAll();
	}

	/**
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \InvalidArgumentException if the meeting type does not exist
	 * @throws \OCP\DB\Exception
	 */
	public function createMeeting(\DateTime $startDate, ?\DateTime $endDate, int $typeId): Meeting {
		$userId = $this->roleService->requireBoardMember();

		try {
			$type = $this->meetingTypeMapper->findById($typeId);
		} catch (DoesNotExistException) {
			throw new \InvalidArgumentException('Unbekannter Sitzungstyp');
		}

		// the title is generated from the start date and the type name
		$title = $startDate->format('Ymd') . ' ' . $type->getName();
		if (mb_strlen($title) > 256) {
			throw new \InvalidArgumentException('Der generierte Titel ist zu lang');
		}

		$now = new \DateTime('now');
		$meeting = new Meeting();
		$meeting->setTitle($title);
		$meeting->setStartDate($startDate);
		$meeting->setEndDate($endDate);
		$meeting->setStatus(Meeting::STATUS_PLANNED);
		$meeting->setAgendaFinalized(false);
		$meeting->setAgendaApproved(false);
		$meeting->setProtocolStatus(Meeting::PROTOCOL_STATUS_DRAFT);
		$meeting->setCreatedBy($userId);
		$meeting->setCreatedAt($now);
		$meeting->setUpdatedAt($now);
		$meeting->setTypeId($type->getId());
		if ($type->getDefaultLocation() !== null && trim($type->getDefaultLocation()) !== '') {
			$meeting->setLocation($type->getDefaultLocation());
		}

		$meeting = $this->meetingMapper->insert($meeting);

		// prepopulate the agenda with the type's default items
		$position = 0;
		foreach ($this->typeItemMapper->findByTypeId($type->getId()) as $defaultItem) {
			$item = new AgendaItem();
			$item->setMeetingId($meeting->getId());
			$item->setTitle($defaultItem->getTitle());
			$item->setDetails($defaultItem->getDetails());
			$item->setPosition($position++);
			$item->setCreatedBy($userId);
			$item->setFromTypeDefault(true);
			$item->setCreatedAt($now);
			$item->setUpdatedAt($now);
			$this->agendaItemMapper->insert($item);
		}

		return $meeting;
	}

	/**
	 * Delete a meeting with all related data from all tables.
	 * Only the meeting's creator and the chair may delete; meetings with an
	 * approved protocol cannot be deleted anymore.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCA\Sitzungen\Exception\ConflictException if the protocol is approved
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function deleteMeeting(int $id): void {
		$userId = $this->roleService->getCurrentUserId();
		if ($userId === null) {
			throw new ForbiddenException('Anmeldung erforderlich');
		}

		$meeting = $this->meetingMapper->findById($id);

		if (!$this->roleService->isChair() && $meeting->getCreatedBy() !== $userId) {
			throw new ForbiddenException('Nur der Ersteller der Sitzung oder die Sitzungsleitung kann diese Sitzung löschen');
		}
		if ($meeting->getProtocolStatus() === Meeting::PROTOCOL_STATUS_APPROVED) {
			throw new ConflictException('Eine Sitzung mit genehmigtem Protokoll kann nicht gelöscht werden');
		}

		// delete all related data, children first
		$this->imageService->deleteForMeeting($id);
		foreach ($this->resolutionMapper->findByMeetingId($id) as $resolution) {
			$this->resolutionMapper->delete($resolution);
		}
		foreach ($this->agendaItemMapper->findByMeetingId($id) as $item) {
			foreach ($this->todoMapper->findByAgendaItemId($item->getId()) as $todo) {
				$this->todoAssigneeMapper->deleteByTodoId($todo->getId());
				$this->todoMapper->delete($todo);
			}
			$this->protocolEntryMapper->deleteByAgendaItemId($item->getId());
		}
		$this->agendaItemMapper->deleteByMeetingId($id);
		$this->participantMapper->deleteByMeetingId($id);
		$this->auditLogMapper->deleteByMeetingId($id);
		$this->meetingMapper->delete($meeting);
	}

	/**
	 * @return array{meeting: Meeting, items: array<int, array<string, mixed>>, participants: \OCA\Sitzungen\Db\Participant[], permissions: array{userId: string, isChair: bool, isBoardMember: bool, timezone: string}}
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function getMeetingDetails(int $id): array {
		$userId = $this->roleService->requireBoardMember();

		$meeting = $this->meetingMapper->findById($id);
		if ($meeting->getProtocolStatus() === Meeting::PROTOCOL_STATUS_APPROVED) {
			$meeting = $this->ensureProtocolPdfReference($meeting, $userId);
		}
		$items = $this->agendaItemMapper->findByMeetingId($id);

		$itemsData = [];
		foreach ($items as $item) {
			$creator = $this->userManager->get($item->getCreatedBy());
			$itemsData[] = array_merge(
				$item->jsonSerialize(),
				[
					'protocolEntries' => $this->protocolEntryMapper->findByAgendaItemId($item->getId()),
					'resolution' => $this->resolutionMapper->findByAgendaItemId($item->getId()),
					'createdByDisplayName' => $creator?->getDisplayName() ?? $item->getCreatedBy(),
					'detailsLock' => $this->agendaItemService->getDetailsLock($item->getId()),
				],
			);
		}

		return [
			'meeting' => $meeting,
			'items' => $itemsData,
			'participants' => $this->participantMapper->findByMeetingId($id),
			'permissions' => [
				'userId' => $userId,
				'isChair' => $this->roleService->isChair(),
				'isBoardMember' => true,
				// timezone of the viewing user, for rendering server-recorded
				// UTC instants (started_at, created_at, ...) in local time
				'timezone' => $this->roleService->getTimeZone($userId),
			],
		];
	}

	/**
	 * @throws ConflictException if the meeting's protocol is approved (read-only)
	 */
	private function requireNotApproved(Meeting $meeting): void {
		if ($meeting->getProtocolStatus() === Meeting::PROTOCOL_STATUS_APPROVED) {
			throw new ConflictException('Eine genehmigte Sitzung ist schreibgeschützt');
		}
	}

	/**
	 * Finalizing the agenda and ending a meeting may be performed by the
	 * Vorsitzender (chair group) or the Schriftführer of the meeting.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 */
	private function requireChairOrMinuteTaker(Meeting $meeting): string {
		$userId = $this->roleService->getCurrentUserId();
		if ($userId === null) {
			throw new ForbiddenException('Anmeldung erforderlich');
		}
		if (!$this->roleService->isChair()
			&& !($this->roleService->isBoardMember() && $meeting->getMinuteTaker() === $userId)) {
			throw new ForbiddenException('Nur die Sitzungsleitung oder der Schriftführer kann diese Aktion ausführen');
		}
		return $userId;
	}

	/**
	 * Marks the agenda as sent (Tagesordnung verschicken) and notifies all
	 * board members about the invitation. The agenda stays editable;
	 * finalizeAgenda() makes it read-only.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function sendAgenda(int $id): Meeting {
		$this->roleService->requireChair();

		$meeting = $this->meetingMapper->findById($id);
		$this->requireNotApproved($meeting);
		$now = new \DateTime('now');
		$meeting->setAgendaSentAt($now);
		$meeting->setUpdatedAt($now);
		$meeting = $this->meetingMapper->update($meeting);

		$senderId = $this->roleService->getCurrentUserId();
		$sender = $senderId !== null ? $this->userManager->get($senderId) : null;
		$senderName = $sender?->getDisplayName() ?? '';

		foreach ($this->roleService->getBoardMemberIds() as $memberId) {
			try {
				$notification = $this->notificationManager->createNotification();
				$notification->setApp(Application::APP_ID)
					->setUser($memberId)
					->setDateTime($now)
					->setObject('meeting', (string)$id)
					->setSubject('agenda_finalized', ['title' => $meeting->getTitle()]);
				$this->notificationManager->notify($notification);
			} catch (\Exception) {
				// a single failing recipient must not block the others
			}
			try {
				$this->sendAgendaEmail($memberId, $meeting, $senderName);
			} catch (\Exception) {
				// a single failing recipient must not block the others
			}
		}

		return $meeting;
	}

	/**
	 * Sends the agenda as plain-text e-mail to a board member, using the
	 * configurable template (admin settings) with placeholders.
	 * Users without an e-mail address are skipped silently.
	 *
	 * @param string $senderName display name of the person who sent the agenda
	 */
	private function sendAgendaEmail(string $userId, Meeting $meeting, string $senderName): void {
		$user = $this->userManager->get($userId);
		if ($user === null) {
			return;
		}
		$email = $user->getEMailAddress();
		if ($email === null || $email === '') {
			return;
		}

		$location = trim((string)$meeting->getLocation());
		$vars = [
			'{name}' => $user->getDisplayName(),
			'{sendername}' => $senderName,
			'{title}' => $meeting->getTitle(),
			'{date}' => $meeting->getStartDate()->format('d.m.Y H:i') . ' Uhr',
			'{location}' => $location,
			'{locationLine}' => $location !== '' ? 'Ort: ' . $location : '',
			'{url}' => $this->urlGenerator->getAbsoluteURL(
				'index.php/apps/sitzungen/#/meetings/' . $meeting->getId()
			),
		];

		// render line by line: a line that only held an empty
		// {locationLine} placeholder is dropped entirely
		$bodyLines = [];
		foreach (explode("\n", $this->settingsService->getAgendaMailBody()) as $line) {
			$hadLocationLine = str_contains($line, '{locationLine}');
			$rendered = strtr($line, $vars);
			if ($hadLocationLine && trim($rendered) === '') {
				continue;
			}
			$bodyLines[] = $rendered;
		}

		$message = $this->mailer->createMessage();
		$message->setTo([$email => $user->getDisplayName()]);
		$message->setSubject(strtr($this->settingsService->getAgendaMailSubject(), $vars));
		$message->setPlainBody(implode("\n", $bodyLines));
		$this->mailer->send($message);
	}

	/**
	 * Finalizes the agenda (Tagesordnung finalisieren): the agenda becomes
	 * read-only, no items can be added, edited, deleted or reordered
	 * anymore. No notifications are sent here, that is sendAgenda().
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function finalizeAgenda(int $id): Meeting {
		$meeting = $this->meetingMapper->findById($id);
		$userId = $this->requireChairOrMinuteTaker($meeting);
		$this->requireNotApproved($meeting);
		$meeting->setAgendaFinalized(true);
		$meeting->setUpdatedAt(new \DateTime('now'));
		$meeting = $this->meetingMapper->update($meeting);

		$this->copyDetailsToProtocol($meeting, $userId);

		return $meeting;
	}

	/**
	 * Copies the rich text details of each agenda item into a new protocol
	 * entry, so the protocol of a TOP starts with its prepared details text
	 * once the Tagesordnung is approved. Items without details and items
	 * that already have a protocol entry are skipped.
	 */
	private function copyDetailsToProtocol(Meeting $meeting, string $userId): void {
		$now = new \DateTime('now');
		foreach ($this->agendaItemMapper->findByMeetingId($meeting->getId()) as $item) {
			$details = $item->getDetails();
			if ($details === null || trim($details) === '') {
				continue;
			}
			if ($this->protocolEntryMapper->findByAgendaItemId($item->getId()) !== []) {
				continue;
			}
			$entry = new ProtocolEntry();
			$entry->setAgendaItemId($item->getId());
			$entry->setAuthor($userId);
			$entry->setContent($this->richTextSanitizer->sanitize($details));
			$entry->setCreatedAt($now);
			$entry->setUpdatedAt($now);
			$this->protocolEntryMapper->insert($entry);
		}
	}

	/**
	 * Starts a planned meeting (planned -> active, sets started_at).
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws ConflictException if the meeting is not planned
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function startMeeting(int $id): Meeting {
		$userId = $this->roleService->requireChair();

		$meeting = $this->meetingMapper->findById($id);
		if ($meeting->getStatus() !== Meeting::STATUS_PLANNED) {
			throw new ConflictException('Nur eine geplante Sitzung kann gestartet werden');
		}

		$now = new \DateTime('now');
		$meeting->setStatus(Meeting::STATUS_ACTIVE);
		$meeting->setStartedAt($now);
		$meeting->setUpdatedAt($now);
		$meeting = $this->meetingMapper->update($meeting);

		$this->auditLogService->log($id, $userId, 'started', AuditLog::ENTITY_MEETING, $id);

		return $meeting;
	}

	/**
	 * Ends an active meeting (status ended, sets ended_at and end_date).
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws ConflictException if the meeting is not active
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function endMeeting(int $id): Meeting {
		$meeting = $this->meetingMapper->findById($id);
		$userId = $this->requireChairOrMinuteTaker($meeting);
		if ($meeting->getStatus() !== Meeting::STATUS_ACTIVE) {
			throw new ConflictException('Nur eine laufende Sitzung kann beendet werden');
		}

		$now = new \DateTime('now');
		$meeting->setStatus(Meeting::STATUS_ENDED);
		$meeting->setEndedAt($now);
		$meeting->setEndDate($now);
		$meeting->setProtocolStatus(Meeting::PROTOCOL_STATUS_PENDING_APPROVAL);
		$meeting->setUpdatedAt($now);
		$meeting = $this->meetingMapper->update($meeting);

		$this->auditLogService->log($id, $userId, 'ended', AuditLog::ENTITY_MEETING, $id);

		return $meeting;
	}

	/**
	 * Sets the minute-taker of a meeting. Chair only. The minute-taker
	 * must be a member of one of the configured board groups.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \InvalidArgumentException if the user does not exist or is no board member
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function setMinuteTaker(int $id, string $userId): Meeting {
		$chairUserId = $this->roleService->requireChair();

		$meeting = $this->meetingMapper->findById($id);
		$this->requireNotApproved($meeting);
		$user = $this->userManager->get($userId);
		if ($user === null) {
			throw new \InvalidArgumentException('Unbekannter Benutzer: ' . $userId);
		}
		if (!$this->roleService->isBoardMember($user)) {
			throw new \InvalidArgumentException('Benutzer ist kein Vorstandsmitglied: ' . $userId);
		}

		$meeting->setMinuteTaker($userId);
		$meeting->setUpdatedAt(new \DateTime('now'));
		$meeting = $this->meetingMapper->update($meeting);

		$this->auditLogService->log(
			$id,
			$chairUserId,
			'minute_taker_set',
			AuditLog::ENTITY_MEETING,
			$id,
			(string)json_encode(['minuteTaker' => $userId]),
		);

		return $meeting;
	}

	/**
	 * Sets the location (Ort) of a meeting. Chair only.
	 * An empty string clears the location.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \InvalidArgumentException if the location is too long
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function setLocation(int $id, string $location): Meeting {
		$userId = $this->roleService->requireChair();

		$meeting = $this->meetingMapper->findById($id);
		$this->requireNotApproved($meeting);
		$location = trim($location);
		if (mb_strlen($location) > 256) {
			throw new \InvalidArgumentException('Der Ort darf höchstens 256 Zeichen lang sein');
		}

		$meeting->setLocation($location === '' ? null : $location);
		$meeting->setUpdatedAt(new \DateTime('now'));
		$meeting = $this->meetingMapper->update($meeting);

		$this->auditLogService->log(
			$id,
			$userId,
			'location_set',
			AuditLog::ENTITY_MEETING,
			$id,
			(string)json_encode(['location' => $meeting->getLocation()]),
		);

		return $meeting;
	}

	/**
	 * Moves a meeting to a new start date/time (Beginn). Chair only, and
	 * only while the meeting is still planned. The title is regenerated
	 * from the new date and the type name (same scheme as on creation),
	 * and the agenda is marked as changed so "Tagesordnung verschicken"
	 * becomes available again when the agenda was already sent.
	 *
	 * @param string $startDate ISO 8601 datetime (wall time, as entered)
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \InvalidArgumentException if the date string is invalid
	 * @throws \OCA\Sitzungen\Exception\ConflictException if the meeting is not planned or approved
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function setStartDate(int $id, string $startDate): Meeting {
		$userId = $this->roleService->requireChair();

		$meeting = $this->meetingMapper->findById($id);
		$this->requireNotApproved($meeting);
		if ($meeting->getStatus() !== Meeting::STATUS_PLANNED) {
			throw new ConflictException('Nur eine geplante Sitzung kann verschoben werden');
		}

		try {
			if (trim($startDate) === '') {
				throw new \InvalidArgumentException('Ungültiges Datum');
			}
			$start = new \DateTime($startDate);
		} catch (\Exception) {
			throw new \InvalidArgumentException('Ungültiges Datum');
		}

		$oldStart = $meeting->getStartDate()?->format('Y-m-d H:i');
		$meeting->setStartDate($start);

		// regenerate the title from the new date and the type name; when
		// the type no longer exists the current title is kept
		if ($meeting->getTypeId() !== null) {
			try {
				$type = $this->meetingTypeMapper->findById($meeting->getTypeId());
				$title = $start->format('Ymd') . ' ' . $type->getName();
				if (mb_strlen($title) <= 256) {
					$meeting->setTitle($title);
				}
			} catch (DoesNotExistException) {
				// keep the current title
			}
		}

		$now = new \DateTime('now');
		// moving the meeting changes the agenda basis: re-enable
		// "Tagesordnung verschicken" when the agenda was already sent
		$meeting->setAgendaChangedAt($now);
		$meeting->setUpdatedAt($now);
		$meeting = $this->meetingMapper->update($meeting);

		$this->auditLogService->log(
			$id,
			$userId,
			'start_date_set',
			AuditLog::ENTITY_MEETING,
			$id,
			(string)json_encode([
				'oldStartDate' => $oldStart,
				'newStartDate' => $start->format('Y-m-d H:i'),
			]),
		);

		return $meeting;
	}

	/**
	 * Sets the chair (Leitung) of a meeting. Chair only. The new chair
	 * must be a board member (either configured group).
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \InvalidArgumentException if the user does not exist or is no board member
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function setChair(int $id, string $userId): Meeting {
		$actorId = $this->roleService->requireChair();

		$meeting = $this->meetingMapper->findById($id);
		$this->requireNotApproved($meeting);
		$user = $this->userManager->get($userId);
		if ($user === null) {
			throw new \InvalidArgumentException('Unbekannter Benutzer: ' . $userId);
		}
		if (!$this->roleService->isBoardMember($user)) {
			throw new \InvalidArgumentException('Benutzer ist kein Vorstandsmitglied: ' . $userId);
		}

		$meeting->setChair($userId);
		$meeting->setUpdatedAt(new \DateTime('now'));
		$meeting = $this->meetingMapper->update($meeting);

		$this->auditLogService->log(
			$id,
			$actorId,
			'chair_set',
			AuditLog::ENTITY_MEETING,
			$id,
			(string)json_encode(['chair' => $userId]),
		);

		return $meeting;
	}

	/**
	 * Approves the agenda of a meeting. Chair only.
	 *
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function approveAgenda(int $id): Meeting {
		$userId = $this->roleService->requireChair();

		$meeting = $this->meetingMapper->findById($id);
		$this->requireNotApproved($meeting);
		$meeting->setAgendaApproved(true);
		$meeting->setUpdatedAt(new \DateTime('now'));
		$meeting = $this->meetingMapper->update($meeting);

		$this->auditLogService->log($id, $userId, 'agenda_approved', AuditLog::ENTITY_MEETING, $id);

		return $meeting;
	}

	/**
	 * Approves an ended meeting (Sitzung genehmigen): the protocol status
	 * becomes approved, the whole meeting is read-only from then on and
	 * the protocol is exported as PDF into the approving user's files.
	 *
	 * @return array{meeting: Meeting, pdfPath: string, pdfFileId: int}
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws ConflictException if the meeting is not ended or already approved
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 * @throws \OCP\Files\NotPermittedException
	 */
	public function approveMeeting(int $id): array {
		$chairUserId = $this->roleService->requireChair();

		$meeting = $this->meetingMapper->findById($id);
		if ($meeting->getStatus() !== Meeting::STATUS_ENDED) {
			throw new ConflictException('Nur eine beendete Sitzung kann genehmigt werden');
		}
		if ($meeting->getProtocolStatus() === Meeting::PROTOCOL_STATUS_APPROVED) {
			throw new ConflictException('Die Sitzung ist bereits genehmigt');
		}

		$meeting->setProtocolStatus(Meeting::PROTOCOL_STATUS_APPROVED);
		$meeting->setUpdatedAt(new \DateTime('now'));
		$meeting = $this->meetingMapper->update($meeting);

		$pdf = $this->protocolPdfService->exportProtocol($meeting, $chairUserId);

		$meeting->setProtocolPdfPath($pdf['path']);
		$meeting->setProtocolPdfOwner($chairUserId);
		$meeting = $this->meetingMapper->update($meeting);

		$this->auditLogService->log(
			$id,
			$chairUserId,
			'protocol_approved',
			AuditLog::ENTITY_MEETING,
			$id,
			(string)json_encode(['pdfPath' => $pdf['path']]),
		);

		return ['meeting' => $meeting, 'pdfPath' => $pdf['path'], 'pdfFileId' => $pdf['fileId']];
	}

	/**
	 * Approves the protocol of the previous meeting (latest ended meeting
	 * before this meeting's start date), locks its protocol entries and
	 * exports the protocol as PDF into the approving user's files.
	 *
	 * @return array{meeting: Meeting, pdfPath: string, pdfFileId: int}
	 * @throws \OCA\Sitzungen\Exception\ForbiddenException
	 * @throws DoesNotExistException if the meeting or no previous ended meeting exists
	 * @throws ConflictException if the previous protocol is already approved
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 * @throws \OCP\Files\NotPermittedException
	 */
	public function approvePreviousProtocol(int $id): array {
		$chairUserId = $this->roleService->requireChair();

		$meeting = $this->meetingMapper->findById($id);

		$previous = $this->meetingMapper->findPreviousEndedMeeting($meeting);
		if ($previous === null) {
			throw new DoesNotExistException('Keine vorherige beendete Sitzung gefunden');
		}
		if ($previous->getProtocolStatus() === Meeting::PROTOCOL_STATUS_APPROVED) {
			throw new ConflictException('Das Protokoll der vorherigen Sitzung ist bereits genehmigt');
		}

		$previous->setProtocolStatus(Meeting::PROTOCOL_STATUS_APPROVED);
		$previous->setUpdatedAt(new \DateTime('now'));
		$previous = $this->meetingMapper->update($previous);

		$pdf = $this->protocolPdfService->exportProtocol($previous, $chairUserId);

		$previous->setProtocolPdfPath($pdf['path']);
		$previous->setProtocolPdfOwner($chairUserId);
		$previous = $this->meetingMapper->update($previous);

		$this->auditLogService->log(
			$previous->getId(),
			$chairUserId,
			'protocol_approved',
			AuditLog::ENTITY_MEETING,
			$previous->getId(),
			(string)json_encode(['pdfPath' => $pdf['path']]),
		);

		return ['meeting' => $previous, 'pdfPath' => $pdf['path'], 'pdfFileId' => $pdf['fileId']];
	}

	/**
	 * Streams the stored protocol PDF of an approved meeting. Board members
	 * only; the file is read from the approving user's files server-side,
	 * so the PDF works for every board member, not just the approver.
	 *
	 * @return array{content: string, filename: string}
	 * @throws ForbiddenException
	 * @throws DoesNotExistException if the meeting or its PDF does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function getProtocolPdf(int $id): array {
		$userId = $this->roleService->requireBoardMember();
		$meeting = $this->meetingMapper->findById($id);
		if ($meeting->getProtocolStatus() === Meeting::PROTOCOL_STATUS_APPROVED) {
			$meeting = $this->ensureProtocolPdfReference($meeting, $userId);
		}

		return $this->protocolPdfService->readStoredProtocol($meeting);
	}

	/**
	 * Remembers where the protocol PDF of a meeting is stored. Meetings
	 * approved before the reference was persisted are located once in the
	 * given user's files (matching the naming scheme of the PDF export).
	 */
	private function ensureProtocolPdfReference(Meeting $meeting, string $userId): Meeting {
		if ($meeting->getProtocolPdfPath() !== null && $meeting->getProtocolPdfOwner() !== null) {
			return $meeting;
		}
		$found = $this->protocolPdfService->findStoredProtocol($meeting, $userId);
		if ($found === null) {
			return $meeting;
		}
		$meeting->setProtocolPdfPath($found['path']);
		$meeting->setProtocolPdfOwner($userId);

		return $this->meetingMapper->update($meeting);
	}
}

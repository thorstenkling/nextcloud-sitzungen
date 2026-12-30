<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Controller;

use OCA\Sitzungen\Exception\ConflictException;
use OCA\Sitzungen\Exception\ForbiddenException;
use OCA\Sitzungen\Service\MeetingService;
use OCP\AppFramework\ApiController;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

class MeetingController extends ApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		private MeetingService $meetingService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List all meetings
	 *
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\Meeting[], array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): DataResponse {
		try {
			return new DataResponse($this->meetingService->listMeetings());
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * Create a meeting
	 *
	 * @param string $startDate ISO 8601 datetime
	 * @param ?string $endDate ISO 8601 datetime, optional
	 * @param ?int $typeId meeting type, required; the title is generated from the start date and the type name, and the type's default location and agenda items are applied
	 * @return DataResponse<Http::STATUS_CREATED, \OCA\Sitzungen\Db\Meeting, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function create(string $startDate, ?string $endDate = null, ?int $typeId = null): DataResponse {
		if ($typeId === null) {
			return new DataResponse(['message' => 'Sitzungstyp erforderlich'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$start = new \DateTime($startDate);
			$end = $endDate !== null && trim($endDate) !== '' ? new \DateTime($endDate) : null;
		} catch (\Exception) {
			return new DataResponse(['message' => 'Ungültiges Datumsformat'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$meeting = $this->meetingService->createMeeting($start, $end, $typeId);
			return new DataResponse($meeting, Http::STATUS_CREATED);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Get a single meeting with its agenda items, protocol entries and participants
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, array{meeting: \OCA\Sitzungen\Db\Meeting, items: array<int, array<string, mixed>>, participants: \OCA\Sitzungen\Db\Participant[]}, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(int $id): DataResponse {
		try {
			$result = $this->meetingService->getMeetingDetails($id);
			return new DataResponse($result);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Sitzung nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * Finalize the agenda of a meeting (chair only)
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\Meeting, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function finalize(int $id): DataResponse {
		try {
			$meeting = $this->meetingService->finalizeAgenda($id);
			return new DataResponse($meeting);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Sitzung nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * Send the agenda (Tagesordnung verschicken) to all board members
	 * (chair only). Marks the agenda as sent and notifies all board
	 * members; the agenda stays editable until finalizeAgenda().
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\Meeting, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function sendAgenda(int $id): DataResponse {
		try {
			$meeting = $this->meetingService->sendAgenda($id);
			return new DataResponse($meeting);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Sitzung nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * Start a planned meeting (chair only, planned -> active)
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\Meeting, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function start(int $id): DataResponse {
		try {
			$meeting = $this->meetingService->startMeeting($id);
			return new DataResponse($meeting);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Sitzung nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * End an active meeting (chair only, status ended)
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\Meeting, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function end(int $id): DataResponse {
		try {
			$meeting = $this->meetingService->endMeeting($id);
			return new DataResponse($meeting);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Sitzung nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * Set the minute-taker of a meeting (chair only)
	 *
	 * @param int $id
	 * @param string $userId
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\Meeting, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function setMinuteTaker(int $id, string $userId): DataResponse {
		$userId = trim($userId);
		if ($userId === '') {
			return new DataResponse(['message' => 'Ungültige Benutzer-ID'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$meeting = $this->meetingService->setMinuteTaker($id, $userId);
			return new DataResponse($meeting);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Sitzung nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * Set the location (Ort) of a meeting (chair only)
	 *
	 * @param int $id
	 * @param string $location empty string clears the location
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\Meeting, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function setLocation(int $id, string $location): DataResponse {
		try {
			$meeting = $this->meetingService->setLocation($id, $location);
			return new DataResponse($meeting);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Sitzung nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * Move the start date/time (Beginn) of a meeting (chair only, planned
	 * meetings only). The title is regenerated from the new date.
	 *
	 * @param int $id
	 * @param string $startDate ISO 8601 datetime (wall time, as entered)
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\Meeting, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function setStartDate(int $id, string $startDate): DataResponse {
		try {
			$meeting = $this->meetingService->setStartDate($id, $startDate);
			return new DataResponse($meeting);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Sitzung nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * Set the chair (Leitung) of a meeting (chair only). The new chair
	 * must be a member of the configured chair group.
	 *
	 * @param int $id
	 * @param string $userId
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\Meeting, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function setChair(int $id, string $userId): DataResponse {
		$userId = trim($userId);
		if ($userId === '') {
			return new DataResponse(['message' => 'Ungültige Benutzer-ID'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$meeting = $this->meetingService->setChair($id, $userId);
			return new DataResponse($meeting);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Sitzung nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * Approve the agenda of a meeting (chair only)
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\Meeting, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function approveAgenda(int $id): DataResponse {
		try {
			$meeting = $this->meetingService->approveAgenda($id);
			return new DataResponse($meeting);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Sitzung nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * Approve an ended meeting (Sitzung genehmigen): protocol status becomes
	 * approved, the meeting is read-only afterwards and the protocol PDF is
	 * exported into the approving user's files (chair only)
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, array{meeting: \OCA\Sitzungen\Db\Meeting, pdfPath: string, pdfFileId: int}, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function approve(int $id): DataResponse {
		try {
			$result = $this->meetingService->approveMeeting($id);
			return new DataResponse($result);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Sitzung nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * Approve the protocol of the previous meeting, lock its protocol
	 * entries and export it as PDF (chair only)
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, array{meeting: \OCA\Sitzungen\Db\Meeting, pdfPath: string, pdfFileId: int}, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function approvePreviousProtocol(int $id): DataResponse {
		try {
			$result = $this->meetingService->approvePreviousProtocol($id);
			return new DataResponse($result);
		} catch (DoesNotExistException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * Stream the stored protocol PDF of an approved meeting (board members
	 * only). NoCSRFRequired so the action-button link opens it directly.
	 *
	 * @param int $id
	 * @return DataDisplayResponse|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function protocolPdf(int $id): DataDisplayResponse|DataResponse {
		try {
			$pdf = $this->meetingService->getProtocolPdf($id);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'PDF nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}

		$response = new DataDisplayResponse($pdf['content']);
		$response->addHeader('Content-Type', 'application/pdf');
		$response->addHeader('Content-Disposition', 'inline; filename="' . str_replace('"', '', $pdf['filename']) . '"');
		return $response;
	}

	/**
	 * Delete a meeting with all related data from all tables.
	 * Only the meeting's creator and the chair may delete; meetings with an
	 * approved protocol cannot be deleted anymore.
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, array{}, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function destroy(int $id): DataResponse {
		try {
			$this->meetingService->deleteMeeting($id);
			return new DataResponse([]);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Sitzung nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}
}

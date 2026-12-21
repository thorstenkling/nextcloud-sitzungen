<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Controller;

use OCA\Sitzungen\Exception\ForbiddenException;
use OCA\Sitzungen\Service\ParticipantService;
use OCP\AppFramework\ApiController;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

class ParticipantController extends ApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ParticipantService $participantService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Add a participant to a meeting (any board member)
	 *
	 * @param int $id meeting id
	 * @param string $userId
	 * @param ?string $timestamp ISO 8601 datetime, optional (defaults to now, may be in the past)
	 * @return DataResponse<Http::STATUS_CREATED, \OCA\Sitzungen\Db\Participant, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function create(int $id, string $userId, ?string $timestamp = null): DataResponse {
		$userId = trim($userId);
		if ($userId === '') {
			return new DataResponse(['message' => 'Invalid userId'], Http::STATUS_BAD_REQUEST);
		}

		$ts = null;
		if ($timestamp !== null && trim($timestamp) !== '') {
			try {
				$ts = new \DateTime($timestamp);
			} catch (\Exception) {
				return new DataResponse(['message' => 'Invalid timestamp format'], Http::STATUS_BAD_REQUEST);
			}
		}

		try {
			$participant = $this->participantService->addParticipant($id, $userId, $ts);
			return new DataResponse($participant, Http::STATUS_CREATED);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Meeting not found'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}
}

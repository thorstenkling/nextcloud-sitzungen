<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Controller;

use OCA\Sitzungen\Exception\ForbiddenException;
use OCA\Sitzungen\Service\AuditLogService;
use OCP\AppFramework\ApiController;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

class AuditLogController extends ApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		private AuditLogService $auditLogService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List the audit log of a meeting (any board member)
	 *
	 * @param int $id meeting id
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\AuditLog[], array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(int $id): DataResponse {
		try {
			return new DataResponse($this->auditLogService->listForMeeting($id));
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Sitzung nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}
}

<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Controller;

use OCA\Sitzungen\Exception\ForbiddenException;
use OCA\Sitzungen\Service\RoleService;
use OCP\AppFramework\ApiController;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

class UserController extends ApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		private RoleService $roleService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Roles of the current user, so the frontend can show/hide UI
	 * (e.g. the "Einstellungen" navigation entry for chair group
	 * members and admins). Any logged-in user may read their own roles.
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function me(): DataResponse {
		$user = $this->roleService->getCurrentUser();
		return new DataResponse([
			'userId' => $user?->getUID(),
			'displayName' => $user?->getDisplayName(),
			'isChair' => $this->roleService->isChair(),
			'isBoardMember' => $this->roleService->isBoardMember(),
			'isAdmin' => $this->roleService->isAdmin(),
		]);
	}

	/**
	 * List the members of the configured chair group (Vorstandsvorsitzende)
	 * with display names, for dropdowns (meeting chair / minute-taker).
	 * Any board member may read this list.
	 *
	 * @return DataResponse<Http::STATUS_OK, array<int, array{userId: string, displayName: string}>, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function chairGroup(): DataResponse {
		try {
			$this->roleService->requireBoardMember();
			return new DataResponse($this->roleService->getChairGroupMembers());
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * List the members of the configured member group (Vorstandsmitglieder)
	 * with display names, for the attendance list (Anwesenheit).
	 * Any board member may read this list.
	 *
	 * @return DataResponse<Http::STATUS_OK, array<int, array{userId: string, displayName: string}>, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function memberGroup(): DataResponse {
		try {
			$this->roleService->requireBoardMember();
			return new DataResponse($this->roleService->getMemberGroupMembers());
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}
}

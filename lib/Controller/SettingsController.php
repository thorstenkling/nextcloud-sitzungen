<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Controller;

use OCA\Sitzungen\Exception\ForbiddenException;
use OCA\Sitzungen\Service\RoleService;
use OCA\Sitzungen\Service\SettingsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

/**
 * Configuration endpoints. The scalar settings (board groups, PDF folder)
 * remain admin-only; the meeting type configuration is additionally
 * available to members of the chair group (Vorstandsvorsitzende), who
 * maintain it on the in-app "Einstellungen" page. CSRF protection is
 * disabled on the chair-accessible routes, matching the rest of the
 * app API (SameSite cookies + JSON bodies); the admin-only scalar update
 * keeps the CSRF check for the server-rendered settings page.
 */
class SettingsController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private SettingsService $settingsService,
		private RoleService $roleService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * All settings: board groups, PDF folder, all groups and meeting types.
	 * Readable by admins and chair group members (the in-app settings page
	 * needs the types, the admin page the scalars).
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): DataResponse {
		try {
			$this->roleService->requireChairOrAdmin();
			return new DataResponse($this->settingsService->getSettings());
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * Save the scalar settings (board groups, PDF folder). Admin-only.
	 *
	 * @param string $chairGroup
	 * @param string $memberGroup
	 * @param string $pdfFolder
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 */
	public function update(string $chairGroup, string $memberGroup, string $pdfFolder): DataResponse {
		try {
			return new DataResponse($this->settingsService->saveScalars($chairGroup, $memberGroup, $pdfFolder));
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Save the agenda e-mail template (subject + plain-text body).
	 * Admin-only, keeps the CSRF check like the other scalar update.
	 *
	 * @param string $subject
	 * @param string $body
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 */
	public function updateAgendaMail(string $subject, string $body): DataResponse {
		try {
			return new DataResponse($this->settingsService->saveAgendaMail($subject, $body));
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param string $name
	 * @param ?string $defaultLocation
	 * @param ?string $defaultTime optional default start time ('HH:MM' or 'HH:MM:SS')
	 * @return DataResponse<Http::STATUS_CREATED, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function typeCreate(string $name, ?string $defaultLocation = null, ?string $defaultTime = null): DataResponse {
		try {
			$this->roleService->requireChairOrAdmin();
			return new DataResponse($this->settingsService->createType($name, $defaultLocation, $defaultTime), Http::STATUS_CREATED);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $id
	 * @param string $name
	 * @param ?string $defaultLocation
	 * @param ?string $defaultTime optional default start time ('HH:MM' or 'HH:MM:SS')
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function typeUpdate(int $id, string $name, ?string $defaultLocation = null, ?string $defaultTime = null): DataResponse {
		try {
			$this->roleService->requireChairOrAdmin();
			return new DataResponse($this->settingsService->updateType($id, $name, $defaultLocation, $defaultTime));
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Typ nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, array{}, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function typeDestroy(int $id): DataResponse {
		try {
			$this->roleService->requireChairOrAdmin();
			$this->settingsService->deleteType($id);
			return new DataResponse([]);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Typ nicht gefunden'], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * @param int[] $ids
	 * @return DataResponse<Http::STATUS_OK, array<int, array<string, mixed>>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function typeReorder(array $ids): DataResponse {
		try {
			$this->roleService->requireChairOrAdmin();
			return new DataResponse($this->settingsService->reorderTypes($ids));
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $id type id
	 * @param string $title
	 * @return DataResponse<Http::STATUS_CREATED, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function itemCreate(int $id, string $title): DataResponse {
		try {
			$this->roleService->requireChairOrAdmin();
			return new DataResponse($this->settingsService->createItem($id, $title), Http::STATUS_CREATED);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Typ nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $id item id
	 * @return DataResponse<Http::STATUS_OK, array{}, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function itemDestroy(int $id): DataResponse {
		try {
			$this->roleService->requireChairOrAdmin();
			$this->settingsService->deleteItem($id);
			return new DataResponse([]);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Punkt nicht gefunden'], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * @param int $id item id
	 * @param ?string $title
	 * @param ?string $details optional rich text (HTML) default details of the line item
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function itemUpdate(int $id, ?string $title = null, ?string $details = null): DataResponse {
		if ($title === null && $details === null) {
			return new DataResponse(['message' => 'Nichts zu aktualisieren'], Http::STATUS_BAD_REQUEST);
		}
		try {
			$this->roleService->requireChairOrAdmin();
			return new DataResponse($this->settingsService->updateItem($id, $title, $details));
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Punkt nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * @param int $id type id
	 * @param int[] $ids
	 * @return DataResponse<Http::STATUS_OK, array<int, array<string, mixed>>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function itemReorder(int $id, array $ids): DataResponse {
		try {
			$this->roleService->requireChairOrAdmin();
			return new DataResponse($this->settingsService->reorderItems($id, $ids));
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Typ nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}
}

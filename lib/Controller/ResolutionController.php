<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Controller;

use OCA\Sitzungen\Exception\ConflictException;
use OCA\Sitzungen\Exception\ForbiddenException;
use OCA\Sitzungen\Service\ResolutionService;
use OCP\AppFramework\ApiController;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

class ResolutionController extends ApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ResolutionService $resolutionService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Add a resolution to an agenda item (any board member)
	 *
	 * @param int $id agenda item id
	 * @param string $title
	 * @param ?string $description optional
	 * @param ?string $result optional, unanimous|adopted|rejected
	 * @return DataResponse<Http::STATUS_CREATED, \OCA\Sitzungen\Db\Resolution, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function create(int $id, string $title, ?string $description = null, ?string $result = null): DataResponse {
		$title = trim($title);
		if ($title === '' || mb_strlen($title) > 256) {
			return new DataResponse(['message' => 'Ungültiger Titel'], Http::STATUS_BAD_REQUEST);
		}
		if ($description !== null) {
			$description = trim($description);
			if ($description === '') {
				$description = null;
			}
		}
		if ($result !== null) {
			$result = trim($result);
			if ($result === '') {
				$result = null;
			}
		}

		try {
			$resolution = $this->resolutionService->createResolution($id, $title, $description, $result);
			return new DataResponse($resolution, Http::STATUS_CREATED);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Tagesordnungspunkt nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * List all resolutions, each with meeting date (any board member)
	 *
	 * @return DataResponse<Http::STATUS_OK, array<int, array<string, mixed>>, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): DataResponse {
		try {
			return new DataResponse($this->resolutionService->listResolutions());
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * Single resolution with meeting date (any board member)
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(int $id): DataResponse {
		try {
			return new DataResponse($this->resolutionService->getResolution($id));
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Beschluss nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * Case-insensitive search in title and description (any board member)
	 *
	 * @param string $query
	 * @return DataResponse<Http::STATUS_OK, array<int, array<string, mixed>>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function search(string $query = ''): DataResponse {
		$query = trim($query);
		if ($query === '') {
			return new DataResponse(['message' => 'Suchbegriff erforderlich'], Http::STATUS_BAD_REQUEST);
		}

		try {
			return new DataResponse($this->resolutionService->searchResolutions($query));
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * Set the result of a resolution (any board member)
	 *
	 * @param int $id resolution id
	 * @param string $result unanimous|adopted|rejected
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\Resolution, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function setResult(int $id, string $result): DataResponse {
		$result = trim($result);
		if ($result === '') {
			return new DataResponse(['message' => 'Ungültiges Ergebnis'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$resolution = $this->resolutionService->setResult($id, $result);
			return new DataResponse($resolution);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Beschluss nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Update title, description and/or result of a resolution (any board member)
	 *
	 * @param int $id resolution id
	 * @param ?string $title optional
	 * @param ?string $description optional
	 * @param ?string $result optional, unanimous|adopted|rejected
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\Resolution, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function update(int $id, ?string $title = null, ?string $description = null, ?string $result = null): DataResponse {
		try {
			$resolution = $this->resolutionService->updateResolution($id, $title, $description, $result);
			return new DataResponse($resolution);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Beschluss nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Delete a resolution (any board member)
	 *
	 * @param int $id resolution id
	 * @return DataResponse<Http::STATUS_OK, array{message: string}, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function destroy(int $id): DataResponse {
		try {
			$this->resolutionService->deleteResolution($id);
			return new DataResponse(['message' => 'Beschluss gelöscht']);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Beschluss nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}
}

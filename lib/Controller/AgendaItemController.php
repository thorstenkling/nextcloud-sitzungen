<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Controller;

use OCA\Sitzungen\Exception\ConflictException;
use OCA\Sitzungen\Exception\ForbiddenException;
use OCA\Sitzungen\Service\AgendaItemService;
use OCP\AppFramework\ApiController;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

class AgendaItemController extends ApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		private AgendaItemService $agendaItemService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Create an agenda item (TOP) for a meeting
	 *
	 * @param int $id meeting id
	 * @param string $title
	 * @param ?int $position optional, defaults to appending at the end
	 * @return DataResponse<Http::STATUS_CREATED, \OCA\Sitzungen\Db\AgendaItem, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function create(int $id, string $title, ?int $position = null): DataResponse {
		$title = trim($title);
		if ($title === '' || mb_strlen($title) > 256) {
			return new DataResponse(['message' => 'Ungültiger Titel'], Http::STATUS_BAD_REQUEST);
		}
		if ($position !== null && $position < 0) {
			return new DataResponse(['message' => 'Ungültige Position'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$item = $this->agendaItemService->createItem($id, $title, $position);
			return new DataResponse($item, Http::STATUS_CREATED);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Sitzung nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * Edit an agenda item (title, details and/or position, reordering). The
	 * item's creator can edit the title and details of their own items, the
	 * chair can edit any item. Position changes are chair only.
	 *
	 * @param int $id
	 * @param ?string $title
	 * @param ?int $position
	 * @param ?string $details rich text (HTML) details of the line item
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\AgendaItem, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function update(int $id, ?string $title = null, ?int $position = null, ?string $details = null): DataResponse {
		if ($title === null && $position === null && $details === null) {
			return new DataResponse(['message' => 'Nichts zu aktualisieren'], Http::STATUS_BAD_REQUEST);
		}
		if ($title !== null) {
			$title = trim($title);
			if ($title === '' || mb_strlen($title) > 256) {
				return new DataResponse(['message' => 'Ungültiger Titel'], Http::STATUS_BAD_REQUEST);
			}
		}
		if ($position !== null && $position < 0) {
			return new DataResponse(['message' => 'Ungültige Position'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$item = $this->agendaItemService->updateItem($id, $title, $position, $details);
			return new DataResponse($item);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Tagesordnungspunkt nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse([
				'message' => $e->getMessage(),
				'lock' => $this->agendaItemService->getDetailsLock($id),
			], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * Acquire (or renew) the details edit lock of an agenda item for the
	 * current user. Same permissions as editing the details.
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array<string, mixed>, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function lockDetails(int $id): DataResponse {
		try {
			return new DataResponse($this->agendaItemService->acquireDetailsLock($id));
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Tagesordnungspunkt nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse([
				'message' => $e->getMessage(),
				'lock' => $this->agendaItemService->getDetailsLock($id),
			], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * Force-acquire the details edit lock, overriding a lock held by
	 * another user (they lose their unsaved changes). Same permissions as
	 * editing the details.
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function forceLockDetails(int $id): DataResponse {
		try {
			return new DataResponse($this->agendaItemService->acquireDetailsLock($id, true));
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Tagesordnungspunkt nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * Release the current user's details edit lock of an agenda item.
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, array{}, array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function unlockDetails(int $id): DataResponse {
		try {
			$this->agendaItemService->releaseDetailsLock($id);
			return new DataResponse([]);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Tagesordnungspunkt nicht gefunden'], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Upload an image attached to an agenda item's details (multipart form
	 * field "image"; same permissions as editing the item's details)
	 *
	 * @param int $id agenda item id
	 * @return DataResponse<Http::STATUS_CREATED, array{id: int, url: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function uploadImage(int $id): DataResponse {
		$file = $this->request->getUploadedFile('image');
		if (empty($file)) {
			return new DataResponse(['message' => 'Kein Bild hochgeladen (Multipart-Feld „image“)'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$result = $this->agendaItemService->uploadImage($id, $file);
			return new DataResponse([
				'id' => $result['image']->getId(),
				'url' => $result['url'],
			], Http::STATUS_CREATED);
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
	 * Reorder the agenda items of a meeting (drag & drop). Chair only.
	 *
	 * @param int $id meeting id
	 * @param int[] $ids ordered list containing each agenda item id of the meeting exactly once
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\AgendaItem[], array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function reorder(int $id, array $ids): DataResponse {
		try {
			$items = $this->agendaItemService->reorder($id, $ids);
			return new DataResponse($items);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Sitzung nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Delete an agenda item. Allowed for the item's creator and the chair.
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\AgendaItem, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function destroy(int $id): DataResponse {
		try {
			$item = $this->agendaItemService->deleteItem($id);
			return new DataResponse($item);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Tagesordnungspunkt nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}
}

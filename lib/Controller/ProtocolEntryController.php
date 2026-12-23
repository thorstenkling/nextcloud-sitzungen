<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Controller;

use OCA\Sitzungen\Exception\ConflictException;
use OCA\Sitzungen\Exception\ForbiddenException;
use OCA\Sitzungen\Service\ProtocolEntryService;
use OCP\AppFramework\ApiController;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

class ProtocolEntryController extends ApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ProtocolEntryService $protocolEntryService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Create a protocol entry for an agenda item (any board member)
	 *
	 * @param int $id agenda item id
	 * @param string $content
	 * @return DataResponse<Http::STATUS_CREATED, \OCA\Sitzungen\Db\ProtocolEntry, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function create(int $id, string $content): DataResponse {
		$content = trim($content);
		if ($content === '') {
			return new DataResponse(['message' => 'Ungültiger Inhalt'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$entry = $this->protocolEntryService->createEntry($id, $content);
			return new DataResponse($entry, Http::STATUS_CREATED);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Tagesordnungspunkt nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * Update a protocol entry (author, minute-taker or chair)
	 *
	 * @param int $id
	 * @param string $content
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\ProtocolEntry, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function update(int $id, string $content): DataResponse {
		$content = trim($content);
		if ($content === '') {
			return new DataResponse(['message' => 'Ungültiger Inhalt'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$entry = $this->protocolEntryService->updateEntry($id, $content);
			return new DataResponse($entry);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Protokolleintrag nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}

	/**
	 * Upload an image attached to a protocol entry (multipart form field
	 * "image"; same permissions as editing the entry)
	 *
	 * @param int $id protocol entry id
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
			$result = $this->protocolEntryService->uploadImage($id, $file);
			return new DataResponse([
				'id' => $result['image']->getId(),
				'url' => $result['url'],
			], Http::STATUS_CREATED);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Protokolleintrag nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Delete a protocol entry (author, minute-taker or chair)
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\ProtocolEntry, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function destroy(int $id): DataResponse {
		try {
			$entry = $this->protocolEntryService->deleteEntry($id);
			return new DataResponse($entry);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Protokolleintrag nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ConflictException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
		}
	}
}

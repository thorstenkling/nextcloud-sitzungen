<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Controller;

use OCA\Sitzungen\Exception\ForbiddenException;
use OCA\Sitzungen\Service\ImageService;
use OCP\AppFramework\ApiController;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

class ImageController extends ApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ImageService $imageService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Stream an uploaded protocol image (board members only). NoCSRFRequired
	 * so plain <img> tags load it with the session cookie.
	 *
	 * @param int $id image id
	 * @return DataDisplayResponse|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function serve(int $id): DataDisplayResponse|DataResponse {
		try {
			$data = $this->imageService->getImageData($id);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Bild nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}

		$response = new DataDisplayResponse($data['content']);
		$response->addHeader('Content-Type', $data['mime']);
		$response->addHeader('Cache-Control', 'private, max-age=3600');
		return $response;
	}
}

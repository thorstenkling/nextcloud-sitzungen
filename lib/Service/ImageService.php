<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\AppInfo\Application;
use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\Image;
use OCA\Sitzungen\Db\ImageMapper;
use OCA\Sitzungen\Db\ProtocolEntryMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IURLGenerator;

/**
 * Stores and serves images uploaded for protocol entries and agenda item
 * details. Files live in a subfolder of the app data folder (outside the
 * user-visible filesystem), the metadata in oc_sitzungen_images.
 */
class ImageService {
	/** Upload size limit: 10 MiB */
	public const MAX_FILE_SIZE = 10485760;

	/** Allowed image mime types mapped to the file extension used for storage */
	private const ALLOWED_MIMES = [
		'image/jpeg' => 'jpg',
		'image/png' => 'png',
		'image/gif' => 'gif',
		'image/webp' => 'webp',
	];

	/** Subfolder inside the app data folder */
	private const FOLDER = 'protocol-images';

	public function __construct(
		private ImageMapper $imageMapper,
		private ProtocolEntryMapper $protocolEntryMapper,
		private AgendaItemMapper $agendaItemMapper,
		private RoleService $roleService,
		private IAppDataFactory $appDataFactory,
		private IURLGenerator $urlGenerator,
	) {
	}

	/**
	 * Stores an uploaded image file and creates the DB row. The caller must
	 * already have checked the permissions for the owning entity. Exactly
	 * one of $protocolEntryId / $agendaItemId must be given.
	 *
	 * @param array{name?: string, type?: string, tmp_name?: string, error?: int, size?: int} $file uploaded file info from IRequest::getUploadedFile()
	 * @param string $userId uploader
	 * @param ?int $protocolEntryId protocol entry the image is attached to (null when attaching to an agenda item)
	 * @param ?int $agendaItemId agenda item the image is attached to (null when attaching to a protocol entry)
	 * @return array{image: Image, url: string}
	 * @throws \InvalidArgumentException on invalid/unsupported upload
	 */
	public function storeUpload(array $file, string $userId, ?int $protocolEntryId = null, ?int $agendaItemId = null): array {
		if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
			throw new \InvalidArgumentException('Bild-Upload fehlgeschlagen');
		}
		$size = (int)($file['size'] ?? 0);
		if ($size <= 0 || $size > self::MAX_FILE_SIZE) {
			throw new \InvalidArgumentException('Das Bild überschreitet das Größenlimit von 10 MiB');
		}
		$tmpName = (string)($file['tmp_name'] ?? '');
		if ($tmpName === '' || !is_uploaded_file($tmpName)) {
			throw new \InvalidArgumentException('Ungültiger Bild-Upload');
		}

		$finfo = new \finfo(FILEINFO_MIME_TYPE);
		$mime = (string)$finfo->file($tmpName);
		if (!isset(self::ALLOWED_MIMES[$mime]) || @getimagesize($tmpName) === false) {
			throw new \InvalidArgumentException('Nicht unterstütztes Bildformat');
		}
		$content = file_get_contents($tmpName);
		if ($content === false) {
			throw new \InvalidArgumentException('Das hochgeladene Bild konnte nicht gelesen werden');
		}

		$fileName = bin2hex(random_bytes(16)) . '.' . self::ALLOWED_MIMES[$mime];
		$this->folder()->newFile($fileName, $content);

		$image = new Image();
		$image->setFileName($fileName);
		$image->setUploadedBy($userId);
		$image->setProtocolEntryId($protocolEntryId);
		$image->setAgendaItemId($agendaItemId);
		$image->setCreatedAt(new \DateTime('now'));
		$image = $this->imageMapper->insert($image);

		return ['image' => $image, 'url' => $this->getUrl($image)];
	}

	/**
	 * Absolute URL of the image serving endpoint for use in <img> tags.
	 */
	public function getUrl(Image $image): string {
		return $this->urlGenerator->linkToRouteAbsolute('sitzungen.image.serve', ['id' => $image->getId()]);
	}

	/**
	 * @return array{content: string, mime: string}
	 * @throws ForbiddenException if the current user is no board member
	 * @throws DoesNotExistException if the image or its file does not exist
	 */
	public function getImageData(int $id): array {
		$this->roleService->requireBoardMember();
		return $this->loadImageData($id);
	}

	/**
	 * Loads the image bytes and mime type without a permission check.
	 * Callers must ensure the current user is allowed to see the image
	 * (e.g. board membership) before calling this.
	 *
	 * @return array{content: string, mime: string}
	 * @throws DoesNotExistException if the image or its file does not exist
	 */
	public function loadImageData(int $id): array {
		$image = $this->imageMapper->findById($id);
		try {
			$file = $this->folder()->getFile($image->getFileName());
		} catch (NotFoundException) {
			throw new DoesNotExistException('Bilddatei nicht gefunden');
		}

		return [
			'content' => $file->getContent(),
			'mime' => $this->mimeFor($image->getFileName()),
		];
	}

	/**
	 * Deletes all images (files + rows) attached to a protocol entry.
	 */
	public function deleteForEntry(int $protocolEntryId): void {
		foreach ($this->imageMapper->findByProtocolEntryId($protocolEntryId) as $image) {
			$this->deleteImage($image);
		}
	}

	/**
	 * Deletes all images (files + rows) attached to an agenda item's details.
	 */
	public function deleteForAgendaItem(int $agendaItemId): void {
		foreach ($this->imageMapper->findByAgendaItemId($agendaItemId) as $image) {
			$this->deleteImage($image);
		}
	}

	/**
	 * Deletes all images (files + rows) of all protocol entries and agenda
	 * item details of a meeting.
	 */
	public function deleteForMeeting(int $meetingId): void {
		foreach ($this->agendaItemMapper->findByMeetingId($meetingId) as $item) {
			$this->deleteForAgendaItem($item->getId());
			foreach ($this->protocolEntryMapper->findByAgendaItemId($item->getId()) as $entry) {
				$this->deleteForEntry($entry->getId());
			}
		}
	}

	private function deleteImage(Image $image): void {
		try {
			$this->folder()->getFile($image->getFileName())->delete();
		} catch (NotFoundException) {
			// file already gone, remove the row anyway
		}
		$this->imageMapper->delete($image);
	}

	private function folder(): ISimpleFolder {
		$root = $this->appDataFactory->get(Application::APP_ID);
		try {
			return $root->getFolder(self::FOLDER);
		} catch (NotFoundException) {
			return $root->newFolder(self::FOLDER);
		}
	}

	private function mimeFor(string $fileName): string {
		$ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
		$mimes = array_flip(self::ALLOWED_MIMES);
		return $mimes[$ext] ?? 'application/octet-stream';
	}
}

<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\AppInfo\Application;
use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\ImageMapper;
use OCA\Sitzungen\Db\MeetingMapper;
use OCA\Sitzungen\Db\MeetingTypeMapper;
use OCA\Sitzungen\Db\ParticipantMapper;
use OCA\Sitzungen\Db\ProtocolEntryMapper;
use OCA\Sitzungen\Db\ResolutionMapper;
use OCA\Sitzungen\Db\TodoAssigneeMapper;
use OCA\Sitzungen\Db\TodoMapper;
use OCA\Sitzungen\Db\TypeItemMapper;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IURLGenerator;
use OCP\IUserManager;

/**
 * Exports all app data as a versioned ZIP archive for migration to
 * another instance. The archive contains:
 *
 * - export.json: format/app version envelope, settings (groups with
 *   display names), a display-name map of every referenced user, and
 *   all table data (audit logs are excluded)
 * - images/: the protocol images from the app data folder
 * - pdfs/: approved protocol PDFs, where the file is readable by the
 *   exporting admin; unreadable PDFs are listed in "skippedPdfs"
 *
 * The format version is independent of the app version so imports can
 * be validated and migrated field-by-field.
 */
class ExportService {
	public const FORMAT = 'sitzungen-export';
	public const FORMAT_VERSION = 1;

	private const IMAGE_FOLDER = 'protocol-images';

	public function __construct(
		private MeetingMapper $meetingMapper,
		private AgendaItemMapper $agendaItemMapper,
		private ProtocolEntryMapper $protocolEntryMapper,
		private ResolutionMapper $resolutionMapper,
		private ParticipantMapper $participantMapper,
		private TodoMapper $todoMapper,
		private TodoAssigneeMapper $todoAssigneeMapper,
		private ImageMapper $imageMapper,
		private MeetingTypeMapper $meetingTypeMapper,
		private TypeItemMapper $typeItemMapper,
		private SettingsService $settingsService,
		private IAppDataFactory $appDataFactory,
		private IRootFolder $rootFolder,
		private IUserManager $userManager,
		private IURLGenerator $urlGenerator,
		private IAppManager $appManager,
	) {
	}

	public function export(): DataDownloadResponse {
		$images = [];
		$pdfs = [];
		$doc = $this->buildDocument($images, $pdfs);

		$tmpPath = tempnam(sys_get_temp_dir(), 'sitzungen-export-');
		if ($tmpPath === false) {
			throw new \RuntimeException('Temporäre Datei konnte nicht angelegt werden');
		}

		$zip = new \ZipArchive();
		if ($zip->open($tmpPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
			@unlink($tmpPath);
			throw new \RuntimeException('ZIP-Archiv konnte nicht angelegt werden');
		}
		$zip->addFromString('export.json', json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');
		foreach ($images as $name => $content) {
			$zip->addFromString('images/' . $name, $content);
		}
		foreach ($pdfs as $name => $content) {
			$zip->addFromString('pdfs/' . $name, $content);
		}
		$zip->close();

		$data = file_get_contents($tmpPath);
		@unlink($tmpPath);
		if ($data === false) {
			throw new \RuntimeException('ZIP-Archiv konnte nicht gelesen werden');
		}

		$filename = 'sitzungen-export-' . date('Ymd-His') . '.zip';
		return new DataDownloadResponse($data, $filename, 'application/zip');
	}

	/**
	 * Builds the export.json document; fills $images and $pdfs with
	 * zip-entry name => binary content.
	 *
	 * @param array<string, string> $images
	 * @param array<string, string> $pdfs
	 * @return array<string, mixed>
	 */
	private function buildDocument(array &$images, array &$pdfs): array {
		$settings = $this->settingsService->getSettings();

		$data = [
			'meetingTypes' => $this->mapEntities($this->meetingTypeMapper->findAll(), [
				'id', 'name', 'defaultLocation', 'defaultTime', 'position', 'createdAt', 'updatedAt',
			]),
			'typeItems' => $this->mapEntities($this->typeItemMapper->findAll(), [
				'id', 'typeId', 'title', 'details', 'position', 'createdAt', 'updatedAt',
			]),
			'meetings' => $this->mapEntities($this->meetingMapper->findAll(), [
				'id', 'title', 'startDate', 'endDate', 'status', 'agendaFinalized', 'agendaSentAt',
				'agendaChangedAt', 'agendaApproved', 'protocolStatus', 'minuteTaker', 'location',
				'chair', 'typeId', 'startedAt', 'endedAt', 'createdBy', 'createdAt', 'updatedAt',
				'protocolPdfPath', 'protocolPdfOwner',
			]),
			'agendaItems' => $this->mapEntities($this->agendaItemMapper->findAll(), [
				'id', 'meetingId', 'title', 'details', 'position', 'createdBy', 'fromTypeDefault',
				'createdAt', 'updatedAt',
			]),
			'protocolEntries' => $this->mapEntities($this->protocolEntryMapper->findAll(), [
				'id', 'agendaItemId', 'author', 'content', 'createdAt', 'updatedAt',
			]),
			'resolutions' => $this->mapEntities($this->resolutionMapper->findAll(), [
				'id', 'meetingId', 'agendaItemId', 'title', 'description', 'createdBy', 'result',
				'createdAt', 'updatedAt',
			]),
			'participants' => $this->mapEntities($this->participantMapper->findAll(), [
				'id', 'meetingId', 'userId', 'participantTimestamp',
			]),
			'todos' => $this->mapEntities($this->todoMapper->findAll(), [
				'id', 'agendaItemId', 'title', 'description', 'deadline', 'status', 'createdBy',
				'createdAt', 'updatedAt',
			]),
			'todoAssignees' => $this->mapEntities($this->todoAssigneeMapper->findAll(), [
				'id', 'todoId', 'userId',
			]),
			'images' => $this->mapEntities($this->imageMapper->findAll(), [
				'id', 'fileName', 'uploadedBy', 'protocolEntryId', 'agendaItemId', 'createdAt',
			]),
		];

		$this->collectImages($data['images'], $images);
		[$pdfInfos, $skippedPdfs] = $this->collectPdfs($data['meetings'], $pdfs);

		return [
			'format' => self::FORMAT,
			'formatVersion' => self::FORMAT_VERSION,
			'appVersion' => $this->appVersion(),
			'exportedAt' => (new \DateTime('now'))->format(\DateTime::ATOM),
			'instanceUrl' => $this->urlGenerator->getBaseUrl(),
			'settings' => [
				'chairGroup' => $this->groupInfo($settings['chairGroup'], $settings['groups']),
				'memberGroup' => $this->groupInfo($settings['memberGroup'], $settings['groups']),
				'pdfFolder' => $settings['pdfFolder'],
			],
			'users' => $this->collectUsers($data),
			'pdfs' => $pdfInfos,
			'skippedPdfs' => $skippedPdfs,
			'data' => $data,
		];
	}

	/**
	 * Reads all image files from the app data folder.
	 *
	 * @param array<int, array<string, mixed>> $imageRows
	 * @param array<string, string> $images filled: fileName => content
	 */
	private function collectImages(array $imageRows, array &$images): void {
		try {
			$folder = $this->appDataFactory->get(Application::APP_ID)->getFolder(self::IMAGE_FOLDER);
		} catch (NotFoundException) {
			return;
		}
		foreach ($imageRows as $row) {
			$fileName = $row['fileName'] ?? null;
			if (!is_string($fileName) || $fileName === '') {
				continue;
			}
			try {
				$images[$fileName] = $folder->getFile($fileName)->getContent();
			} catch (\Throwable) {
				// image row without readable file: imported as row only,
				// the import reports it as missing
			}
		}
	}

	/**
	 * Reads the protocol PDFs from the owners' user folders where
	 * readable by the exporting admin.
	 *
	 * @param array<int, array<string, mixed>> $meetings
	 * @param array<string, string> $pdfs filled: zip entry name => content
	 * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>} pdf infos and skipped list
	 */
	private function collectPdfs(array $meetings, array &$pdfs): array {
		$infos = [];
		$skipped = [];
		foreach ($meetings as $meeting) {
			$path = $meeting['protocolPdfPath'] ?? null;
			$owner = $meeting['protocolPdfOwner'] ?? null;
			if (!is_string($path) || $path === '' || !is_string($owner) || $owner === '') {
				continue;
			}
			$zipName = 'meeting-' . $meeting['id'] . '.pdf';
			try {
				$node = $this->rootFolder->getUserFolder($owner)->get(ltrim($path, '/'));
				$pdfs[$zipName] = $node->getContent();
				$infos[] = [
					'meetingId' => $meeting['id'],
					'file' => 'pdfs/' . $zipName,
					'path' => $path,
					'owner' => $owner,
				];
			} catch (\Throwable $e) {
				$skipped[] = [
					'meetingId' => $meeting['id'],
					'title' => is_string($meeting['title'] ?? null) ? $meeting['title'] : '',
					'reason' => 'PDF nicht lesbar: ' . $e->getMessage(),
				];
			}
		}
		return [$infos, $skipped];
	}

	/**
	 * @param array<int, object> $entities
	 * @param string[] $fields
	 * @return array<int, array<string, mixed>>
	 */
	private function mapEntities(array $entities, array $fields): array {
		$out = [];
		foreach ($entities as $entity) {
			$row = [];
			foreach ($fields as $field) {
				$getter = 'get' . ucfirst($field);
				$value = $entity->$getter();
				if ($value instanceof \DateTime) {
					$value = $value->format('Y-m-d H:i:s');
				}
				$row[$field] = $value;
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Display-name map of every user referenced anywhere in the data.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, string> userId => displayName
	 */
	private function collectUsers(array $data): array {
		$userFields = [
			'meetings' => ['createdBy', 'minuteTaker', 'chair', 'protocolPdfOwner'],
			'agendaItems' => ['createdBy'],
			'protocolEntries' => ['author'],
			'resolutions' => ['createdBy'],
			'participants' => ['userId'],
			'todos' => ['createdBy'],
			'todoAssignees' => ['userId'],
			'images' => ['uploadedBy'],
		];
		$ids = [];
		foreach ($userFields as $section => $fields) {
			foreach ($data[$section] ?? [] as $row) {
				foreach ($fields as $field) {
					$value = $row[$field] ?? null;
					if (is_string($value) && $value !== '') {
						$ids[$value] = true;
					}
				}
			}
		}

		$users = [];
		foreach (array_keys($ids) as $uid) {
			$users[$uid] = $this->userManager->get($uid)?->getDisplayName() ?? $uid;
		}
		return $users;
	}

	/**
	 * @param array<int, array{id: string, displayName: string}> $groups
	 * @return array{id: string, displayName: string}
	 */
	private function groupInfo(string $gid, array $groups): array {
		foreach ($groups as $g) {
			if ($g['id'] === $gid) {
				return $g;
			}
		}
		return ['id' => $gid, 'displayName' => $gid];
	}

	private function appVersion(): string {
		return $this->appManager->getAppVersion(Application::APP_ID) ?? 'unknown';
	}
}

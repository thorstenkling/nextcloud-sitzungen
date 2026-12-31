<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\AppInfo\Application;
use OCA\Sitzungen\Db\AgendaItem;
use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\AuditLogMapper;
use OCA\Sitzungen\Db\Image;
use OCA\Sitzungen\Db\ImageMapper;
use OCA\Sitzungen\Db\Meeting;
use OCA\Sitzungen\Db\MeetingMapper;
use OCA\Sitzungen\Db\MeetingType;
use OCA\Sitzungen\Db\MeetingTypeMapper;
use OCA\Sitzungen\Db\Participant;
use OCA\Sitzungen\Db\ParticipantMapper;
use OCA\Sitzungen\Db\ProtocolEntry;
use OCA\Sitzungen\Db\ProtocolEntryMapper;
use OCA\Sitzungen\Db\Resolution;
use OCA\Sitzungen\Db\ResolutionMapper;
use OCA\Sitzungen\Db\Todo;
use OCA\Sitzungen\Db\TodoAssignee;
use OCA\Sitzungen\Db\TodoAssigneeMapper;
use OCA\Sitzungen\Db\TodoMapper;
use OCA\Sitzungen\Db\TypeItem;
use OCA\Sitzungen\Db\TypeItemMapper;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;

/**
 * Validates and executes imports of archives produced by ExportService,
 * and wipes all app data ("Alle Daten löschen").
 *
 * Import runs in two phases: validate() only reads the archive and
 * reports what would happen (versions, counts, referenced users/groups
 * and their match status on this instance). import() re-validates
 * everything, requires an explicit target user for every referenced
 * source user, then REPLACES all existing data: wipe, insert with fresh
 * IDs and remapped references, restore images and PDFs, apply settings.
 *
 * Rich text is always passed through RichTextSanitizer on import; the
 * archive is never trusted.
 */
class ImportService {
	private const MAX_UPLOAD_SIZE = 500 * 1024 * 1024;
	private const IMAGE_FOLDER = 'protocol-images';

	/** Tables wiped by deleteAll() and by the replace-import */
	private const ALL_TABLES = [
		AuditLogMapper::TABLE_NAME,
		TodoAssigneeMapper::TABLE_NAME,
		TodoMapper::TABLE_NAME,
		ImageMapper::TABLE_NAME,
		ResolutionMapper::TABLE_NAME,
		ProtocolEntryMapper::TABLE_NAME,
		ParticipantMapper::TABLE_NAME,
		AgendaItemMapper::TABLE_NAME,
		MeetingMapper::TABLE_NAME,
		TypeItemMapper::TABLE_NAME,
		MeetingTypeMapper::TABLE_NAME,
	];

	public function __construct(
		private IDBConnection $db,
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
		private RichTextSanitizer $richTextSanitizer,
		private IAppConfig $appConfig,
		private IAppDataFactory $appDataFactory,
		private IRootFolder $rootFolder,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private IURLGenerator $urlGenerator,
	) {
	}

	/**
	 * Phase 1: read the archive and report what an import would do.
	 * Nothing is written.
	 *
	 * @param array{name?: string, type?: string, tmp_name?: string, error?: int, size?: int} $file
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException on invalid archives
	 */
	public function validate(array $file): array {
		return $this->validateArchive($this->uploadedFilePath($file));
	}

	/**
	 * Phase 1 for an archive already on the server filesystem
	 * (e.g. a future occ command).
	 *
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException on invalid archives
	 */
	public function validateArchive(string $path): array {
		[$zip, $doc] = $this->openArchive($path);
		try {
			return $this->buildReport($zip, $doc);
		} finally {
			$zip->close();
		}
	}

	/**
	 * Phase 2: execute the import, replacing all existing data.
	 *
	 * @param array{name?: string, type?: string, tmp_name?: string, error?: int, size?: int} $file
	 * @param array{users?: array<string, string>, groups?: array{chairGroup?: ?string, memberGroup?: ?string}, pdfFolder?: string} $mappings
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException when mappings are incomplete or the archive is invalid
	 */
	public function import(array $file, array $mappings): array {
		return $this->importArchive($this->uploadedFilePath($file), $mappings);
	}

	/**
	 * Phase 2 for an archive already on the server filesystem.
	 *
	 * @param array{users?: array<string, string>, groups?: array{chairGroup?: ?string, memberGroup?: ?string}, pdfFolder?: string} $mappings
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException when mappings are incomplete or the archive is invalid
	 */
	public function importArchive(string $path, array $mappings): array {
		[$zip, $doc] = $this->openArchive($path);
		try {
			$report = $this->buildReport($zip, $doc);
			$userMap = $this->requireUserMappings($report, $mappings['users'] ?? []);
			$pdfFolder = $this->validatePdfFolder($mappings['pdfFolder'] ?? '');
			$groupMappings = $this->validateGroupMappings($mappings['groups'] ?? []);

			$warnings = $report['warnings'];
			['counts' => $counts, 'meetingIds' => $meetingIds] = $this->executeImport($zip, $doc, $userMap, $warnings);
			$this->applySettings($groupMappings, $pdfFolder);
			$pdfWarnings = $this->restorePdfs($zip, $doc, $userMap, $pdfFolder, $meetingIds);

			return [
				'counts' => $counts,
				'warnings' => array_merge($warnings, $pdfWarnings),
				'settings' => [
					'chairGroup' => $groupMappings['chairGroup'],
					'memberGroup' => $groupMappings['memberGroup'],
					'pdfFolder' => $pdfFolder,
				],
			];
		} finally {
			$zip->close();
		}
	}

	/**
	 * Deletes all app data (all tables including audit logs, and all
	 * image files in the app data folder). App configuration (groups,
	 * PDF folder) is kept.
	 *
	 * @return array<string, int> deleted row counts per table
	 */
	public function deleteAll(): array {
		$counts = $this->wipeAllTables();
		$this->deleteImageFiles();
		return $counts;
	}

	/**
	 * Validates an uploaded file and returns its temporary path.
	 *
	 * @param array{name?: string, type?: string, tmp_name?: string, error?: int, size?: int} $file
	 */
	private function uploadedFilePath(array $file): string {
		if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
			throw new \InvalidArgumentException('Upload fehlgeschlagen');
		}
		$size = (int)($file['size'] ?? 0);
		if ($size <= 0 || $size > self::MAX_UPLOAD_SIZE) {
			throw new \InvalidArgumentException('Die Datei überschreitet das Größenlimit von 500 MiB');
		}
		$tmpName = (string)($file['tmp_name'] ?? '');
		if ($tmpName === '' || !is_uploaded_file($tmpName)) {
			throw new \InvalidArgumentException('Ungültige Upload-Datei');
		}
		return $tmpName;
	}

	/**
	 * @return array{0: \ZipArchive, 1: array<string, mixed>}
	 */
	private function openArchive(string $path): array {
		$zip = new \ZipArchive();
		if ($zip->open($path) !== true) {
			throw new \InvalidArgumentException('Die Datei ist kein gültiges ZIP-Archiv');
		}

		$fail = function (string $message) use ($zip): \InvalidArgumentException {
			$zip->close();
			return new \InvalidArgumentException($message);
		};

		$json = $zip->getFromName('export.json');
		if ($json === false) {
			throw $fail('export.json fehlt im Archiv');
		}
		$doc = json_decode($json, true);
		if (!is_array($doc)) {
			throw $fail('export.json ist kein gültiges JSON');
		}
		if (($doc['format'] ?? null) !== ExportService::FORMAT) {
			throw $fail('Unbekanntes Exportformat');
		}
		$version = $doc['formatVersion'] ?? null;
		if (!is_int($version) || $version < 1) {
			throw $fail('Fehlende oder ungültige Formatversion');
		}
		if ($version > ExportService::FORMAT_VERSION) {
			throw $fail(sprintf(
				'Das Archiv verwendet Formatversion %d, diese App-Version unterstützt nur bis %d. Bitte zuerst die App aktualisieren.',
				$version,
				ExportService::FORMAT_VERSION,
			));
		}
		if (!isset($doc['data']) || !is_array($doc['data'])) {
			throw $fail('Die Datensektion fehlt im Archiv');
		}

		return [$zip, $doc];
	}

	/**
	 * @param array<string, mixed> $doc
	 * @return array<string, mixed>
	 */
	private function buildReport(\ZipArchive $zip, array $doc): array {
		$data = $doc['data'];
		$settings = is_array($doc['settings'] ?? null) ? $doc['settings'] : [];
		$counts = [];
		foreach ($data as $section => $rows) {
			$counts[$section] = is_array($rows) ? count($rows) : 0;
		}

		$warnings = [];
		if (($doc['formatVersion'] ?? 0) < ExportService::FORMAT_VERSION) {
			$warnings[] = 'Das Archiv verwendet ein älteres Format; die Daten werden beim Import angepasst.';
		}

		// referenced users and their match status on this instance
		$sourceUsers = is_array($doc['users'] ?? null) ? $doc['users'] : [];
		$targetUsers = [];
		foreach ($this->userManager->search('') as $user) {
			$targetUsers[] = ['id' => $user->getUID(), 'displayName' => $user->getDisplayName()];
		}
		$byDisplayName = [];
		foreach ($targetUsers as $u) {
			$byDisplayName[$u['displayName']][] = $u['id'];
		}
		$users = [];
		foreach ($sourceUsers as $uid => $displayName) {
			$uid = (string)$uid;
			$exists = $this->userManager->get($uid) !== null;
			$matched = null;
			if ($exists) {
				$matched = $uid;
			} elseif (is_string($displayName) && isset($byDisplayName[$displayName]) && count($byDisplayName[$displayName]) === 1) {
				$matched = $byDisplayName[$displayName][0];
			}
			$users[] = [
				'id' => $uid,
				'displayName' => is_string($displayName) ? $displayName : $uid,
				'existsOnTarget' => $exists,
				'matchedTargetId' => $matched,
			];
		}

		// groups of the exported settings
		$groups = [];
		foreach (['chairGroup', 'memberGroup'] as $key) {
			$info = $settings[$key] ?? null;
			if (!is_array($info)) {
				continue;
			}
			$gid = (string)($info['id'] ?? '');
			$displayName = (string)($info['displayName'] ?? $gid);
			$matched = null;
			if ($gid !== '' && $this->groupManager->get($gid) !== null) {
				$matched = $gid;
			} else {
				foreach ($this->groupManager->search('') as $g) {
					if ($g->getDisplayName() === $displayName) {
						$matched = $g->getGID();
						break;
					}
				}
			}
			$groups[$key] = [
				'id' => $gid,
				'displayName' => $displayName,
				'matchedTargetId' => $matched,
			];
		}

		// image files present in the archive
		$missingImages = [];
		foreach ($data['images'] ?? [] as $row) {
			$fileName = is_array($row) ? ($row['fileName'] ?? null) : null;
			if (is_string($fileName) && $fileName !== '' && $zip->getFromName('images/' . $fileName) === false) {
				$missingImages[] = $fileName;
			}
		}
		if ($missingImages !== []) {
			$warnings[] = count($missingImages) . ' Bild(er) fehlen im Archiv und werden nicht importiert: '
				. implode(', ', $missingImages);
		}

		foreach ($doc['skippedPdfs'] ?? [] as $skipped) {
			if (is_array($skipped)) {
				$warnings[] = 'PDF nicht im Archiv (Quelle): ' . (string)($skipped['title'] ?? '') . ' – '
					. (string)($skipped['reason'] ?? '');
			}
		}

		return [
			'formatVersion' => $doc['formatVersion'],
			'appVersion' => $doc['appVersion'] ?? 'unknown',
			'exportedAt' => $doc['exportedAt'] ?? null,
			'instanceUrl' => $doc['instanceUrl'] ?? null,
			'counts' => $counts,
			'users' => $users,
			'targetUsers' => $targetUsers,
			'groups' => $groups,
			'targetGroups' => $this->listTargetGroups(),
			'pdfFolder' => $settings['pdfFolder'] ?? '',
			'pdfsIncluded' => is_array($doc['pdfs'] ?? null) ? count($doc['pdfs']) : 0,
			'warnings' => $warnings,
		];
	}

	/**
	 * @return array<int, array{id: string, displayName: string}>
	 */
	private function listTargetGroups(): array {
		$groups = [];
		foreach ($this->groupManager->search('') as $g) {
			$groups[] = ['id' => $g->getGID(), 'displayName' => $g->getDisplayName()];
		}
		return $groups;
	}

	/**
	 * Every referenced source user must be mapped to an existing target
	 * user; no silent fallback.
	 *
	 * @param array<string, mixed> $report
	 * @param array<string, string> $mappings source userId => target userId
	 * @return array<string, string> validated source => target map
	 */
	private function requireUserMappings(array $report, array $mappings): array {
		$missing = [];
		$map = [];
		foreach ($report['users'] as $user) {
			$sourceId = $user['id'];
			$targetId = $mappings[$sourceId] ?? '';
			if ($targetId === '' || $this->userManager->get($targetId) === null) {
				$missing[] = $user['displayName'] . ' (' . $sourceId . ')';
				continue;
			}
			$map[$sourceId] = $targetId;
		}
		if ($missing !== []) {
			throw new \InvalidArgumentException(
				'Für alle referenzierten Benutzer muss ein Zielbenutzer gewählt werden. Fehlend: '
				. implode(', ', $missing),
			);
		}
		return $map;
	}

	/**
	 * @param array{chairGroup?: ?string, memberGroup?: ?string} $mappings
	 * @return array{chairGroup: ?string, memberGroup: ?string} null = keep current setting
	 */
	private function validateGroupMappings(array $mappings): array {
		$out = ['chairGroup' => null, 'memberGroup' => null];
		foreach (['chairGroup', 'memberGroup'] as $key) {
			$gid = $mappings[$key] ?? null;
			if ($gid === null || $gid === '') {
				continue;
			}
			if ($this->groupManager->get($gid) === null) {
				throw new \InvalidArgumentException('Unbekannte Zielgruppe: ' . $gid);
			}
			$out[$key] = $gid;
		}
		return $out;
	}

	private function validatePdfFolder(mixed $folder): string {
		$folder = trim((string)$folder);
		$folder = trim($folder, '/');
		if ($folder === '' || mb_strlen($folder) > 256 || in_array('..', explode('/', $folder), true)) {
			throw new \InvalidArgumentException('Ungültiger PDF-Ordner');
		}
		return $folder;
	}

	/**
	 * Wipes all tables and inserts the archive content with fresh IDs
	 * and remapped references. Runs inside a DB transaction; image files
	 * are written before the transaction and removed again on failure.
	 *
	 * @param array<string, string> $userMap source userId => target userId
	 * @param string[] $warnings filled with import warnings
	 * @return array{counts: array<string, int>, meetingIds: array<int, int>} old meeting id => new meeting id
	 */
	private function executeImport(\ZipArchive $zip, array $doc, array $userMap, array &$warnings): array {
		$data = $doc['data'];

		// write image files first (new random names, no collisions with
		// existing files); removed again when the transaction fails
		$writtenFiles = [];
		$imageFileNames = []; // old image id => new file name
		foreach ($this->rows($data, 'images') as $row) {
			$oldId = (int)($row['id'] ?? 0);
			$fileName = (string)($row['fileName'] ?? '');
			$content = $fileName !== '' ? $zip->getFromName('images/' . $fileName) : false;
			if ($content === false) {
				continue; // reported in the validate warnings
			}
			$ext = pathinfo($fileName, PATHINFO_EXTENSION);
			$newName = bin2hex(random_bytes(16)) . ($ext !== '' ? '.' . $ext : '');
			try {
				$this->imageFolder()->newFile($newName, $content);
				$writtenFiles[] = $newName;
				$imageFileNames[$oldId] = $newName;
			} catch (\Throwable $e) {
				$warnings[] = 'Bild konnte nicht geschrieben werden: ' . $fileName . ' – ' . $e->getMessage();
			}
		}

		$this->db->beginTransaction();
		try {
			$this->wipeAllTables();
			['counts' => $counts, 'meetingIds' => $meetingIds] = $this->insertAll($data, $userMap, $imageFileNames, $warnings);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			foreach ($writtenFiles as $name) {
				try {
					$this->imageFolder()->getFile($name)->delete();
				} catch (\Throwable) {
					// best effort cleanup
				}
			}
			throw $e;
		}

		// old image files are no longer referenced; remove them
		$this->deleteImageFiles(array_values($imageFileNames));

		return ['counts' => $counts, 'meetingIds' => $meetingIds];
	}

	/**
	 * Inserts all sections in foreign-key order, remapping every
	 * reference. Rich text is sanitized on the way in.
	 *
	 * @param array<string, mixed> $data
	 * @param array<string, string> $userMap
	 * @param array<int, string> $imageFileNames old image id => new file name
	 * @param string[] $warnings
	 * @return array{counts: array<string, int>, meetingIds: array<int, int>}
	 */
	private function insertAll(array $data, array $userMap, array $imageFileNames, array &$warnings): array {
		$counts = [];

		// meeting types and their default items
		$typeIds = [];
		foreach ($this->rows($data, 'meetingTypes') as $row) {
			$type = new MeetingType();
			$type->setName($this->str($row, 'name'));
			$type->setDefaultLocation($this->nullableStr($row, 'defaultLocation'));
			$type->setDefaultTime($this->nullableStr($row, 'defaultTime'));
			$type->setPosition($this->int($row, 'position'));
			$type->setCreatedAt($this->date($row, 'createdAt'));
			$type->setUpdatedAt($this->date($row, 'updatedAt'));
			$type = $this->meetingTypeMapper->insert($type);
			$typeIds[(int)$row['id']] = $type->getId();
		}
		$counts['meetingTypes'] = count($typeIds);

		foreach ($this->rows($data, 'typeItems') as $row) {
			$item = new TypeItem();
			$item->setTypeId($typeIds[(int)$row['typeId']] ?? 0);
			$item->setTitle($this->str($row, 'title'));
			$item->setDetails($this->sanitizedNullable($row, 'details'));
			$item->setPosition($this->int($row, 'position'));
			$item->setCreatedAt($this->date($row, 'createdAt'));
			$item->setUpdatedAt($this->date($row, 'updatedAt'));
			$this->typeItemMapper->insert($item);
		}
		$counts['typeItems'] = count($this->rows($data, 'typeItems'));

		// meetings
		$meetingIds = [];
		foreach ($this->rows($data, 'meetings') as $row) {
			$meeting = new Meeting();
			$meeting->setTitle($this->str($row, 'title'));
			$meeting->setStartDate($this->date($row, 'startDate'));
			$meeting->setEndDate($this->nullableDate($row, 'endDate'));
			$meeting->setStatus($this->enum($row, 'status', ['planned', 'active', 'ended']));
			$meeting->setAgendaFinalized($this->bool($row, 'agendaFinalized'));
			$meeting->setAgendaSentAt($this->nullableDate($row, 'agendaSentAt'));
			$meeting->setAgendaChangedAt($this->nullableDate($row, 'agendaChangedAt'));
			$meeting->setAgendaApproved($this->bool($row, 'agendaApproved'));
			$meeting->setProtocolStatus($this->enum($row, 'protocolStatus', ['draft', 'pending_approval', 'approved']));
			$meeting->setMinuteTaker($this->mappedUser($this->nullableStr($row, 'minuteTaker'), $userMap));
			$meeting->setLocation($this->nullableStr($row, 'location'));
			$meeting->setChair($this->mappedUser($this->nullableStr($row, 'chair'), $userMap));
			$typeId = $row['typeId'] ?? null;
			$meeting->setTypeId($typeId !== null && isset($typeIds[(int)$typeId]) ? $typeIds[(int)$typeId] : null);
			$meeting->setStartedAt($this->nullableDate($row, 'startedAt'));
			$meeting->setEndedAt($this->nullableDate($row, 'endedAt'));
			$meeting->setCreatedBy($this->mappedUser($this->str($row, 'createdBy'), $userMap));
			$meeting->setCreatedAt($this->date($row, 'createdAt'));
			$meeting->setUpdatedAt($this->date($row, 'updatedAt'));
			// PDFs are restored after the transaction
			$meeting->setProtocolPdfPath(null);
			$meeting->setProtocolPdfOwner(null);
			$meeting = $this->meetingMapper->insert($meeting);
			$meetingIds[(int)$row['id']] = $meeting->getId();
		}
		$counts['meetings'] = count($meetingIds);

		// agenda items
		$agendaItemIds = [];
		$agendaItemEntities = [];
		foreach ($this->rows($data, 'agendaItems') as $row) {
			$item = new AgendaItem();
			$item->setMeetingId($meetingIds[(int)$row['meetingId']] ?? 0);
			$item->setTitle($this->str($row, 'title'));
			$item->setDetails($this->sanitizedNullable($row, 'details'));
			$item->setPosition($this->int($row, 'position'));
			$item->setCreatedBy($this->mappedUser($this->str($row, 'createdBy'), $userMap));
			$item->setFromTypeDefault($this->bool($row, 'fromTypeDefault'));
			$item->setCreatedAt($this->date($row, 'createdAt'));
			$item->setUpdatedAt($this->date($row, 'updatedAt'));
			$item = $this->agendaItemMapper->insert($item);
			$agendaItemIds[(int)$row['id']] = $item->getId();
			$agendaItemEntities[(int)$row['id']] = $item;
		}
		$counts['agendaItems'] = count($agendaItemIds);

		// protocol entries
		$protocolEntryIds = [];
		$protocolEntryEntities = [];
		foreach ($this->rows($data, 'protocolEntries') as $row) {
			$entry = new ProtocolEntry();
			$entry->setAgendaItemId($agendaItemIds[(int)$row['agendaItemId']] ?? 0);
			$entry->setAuthor($this->mappedUser($this->str($row, 'author'), $userMap));
			$entry->setContent($this->richTextSanitizer->sanitize($this->str($row, 'content')));
			$entry->setCreatedAt($this->date($row, 'createdAt'));
			$entry->setUpdatedAt($this->date($row, 'updatedAt'));
			$entry = $this->protocolEntryMapper->insert($entry);
			$protocolEntryIds[(int)$row['id']] = $entry->getId();
			$protocolEntryEntities[(int)$row['id']] = $entry;
		}
		$counts['protocolEntries'] = count($protocolEntryIds);

		// resolutions
		foreach ($this->rows($data, 'resolutions') as $row) {
			$resolution = new Resolution();
			$resolution->setMeetingId($meetingIds[(int)$row['meetingId']] ?? 0);
			$resolution->setAgendaItemId($agendaItemIds[(int)$row['agendaItemId']] ?? 0);
			$resolution->setTitle($this->str($row, 'title'));
			$resolution->setDescription($this->nullableStr($row, 'description'));
			$resolution->setCreatedBy($this->mappedUser($this->str($row, 'createdBy'), $userMap));
			$resolution->setResult($this->nullableStr($row, 'result'));
			$resolution->setCreatedAt($this->date($row, 'createdAt'));
			$resolution->setUpdatedAt($this->date($row, 'updatedAt'));
			$this->resolutionMapper->insert($resolution);
		}
		$counts['resolutions'] = count($this->rows($data, 'resolutions'));

		// participants
		foreach ($this->rows($data, 'participants') as $row) {
			$participant = new Participant();
			$participant->setMeetingId($meetingIds[(int)$row['meetingId']] ?? 0);
			$participant->setUserId($this->mappedUser($this->str($row, 'userId'), $userMap));
			$participant->setParticipantTimestamp($this->date($row, 'participantTimestamp'));
			$this->participantMapper->insert($participant);
		}
		$counts['participants'] = count($this->rows($data, 'participants'));

		// todos and assignees
		$todoIds = [];
		foreach ($this->rows($data, 'todos') as $row) {
			$todo = new Todo();
			$todo->setAgendaItemId($agendaItemIds[(int)$row['agendaItemId']] ?? 0);
			$todo->setTitle($this->str($row, 'title'));
			$todo->setDescription($this->nullableStr($row, 'description'));
			$todo->setDeadline($this->nullableDate($row, 'deadline'));
			$todo->setStatus($this->str($row, 'status'));
			$todo->setCreatedBy($this->mappedUser($this->str($row, 'createdBy'), $userMap));
			$todo->setCreatedAt($this->date($row, 'createdAt'));
			$todo->setUpdatedAt($this->date($row, 'updatedAt'));
			$todo = $this->todoMapper->insert($todo);
			$todoIds[(int)$row['id']] = $todo->getId();
		}
		$counts['todos'] = count($todoIds);

		foreach ($this->rows($data, 'todoAssignees') as $row) {
			$assignee = new TodoAssignee();
			$assignee->setTodoId($todoIds[(int)$row['todoId']] ?? 0);
			$assignee->setUserId($this->mappedUser($this->str($row, 'userId'), $userMap));
			$this->todoAssigneeMapper->insert($assignee);
		}
		$counts['todoAssignees'] = count($this->rows($data, 'todoAssignees'));

		// images (rows; files were written before the transaction)
		$imageIds = [];
		foreach ($this->rows($data, 'images') as $row) {
			$oldId = (int)$row['id'];
			if (!isset($imageFileNames[$oldId])) {
				continue; // file missing in archive, reported as warning
			}
			$image = new Image();
			$image->setFileName($imageFileNames[$oldId]);
			$image->setUploadedBy($this->mappedUser($this->str($row, 'uploadedBy'), $userMap));
			$protocolEntryId = $row['protocolEntryId'] ?? null;
			$agendaItemId = $row['agendaItemId'] ?? null;
			$image->setProtocolEntryId($protocolEntryId !== null && isset($protocolEntryIds[(int)$protocolEntryId])
				? $protocolEntryIds[(int)$protocolEntryId] : null);
			$image->setAgendaItemId($agendaItemId !== null && isset($agendaItemIds[(int)$agendaItemId])
				? $agendaItemIds[(int)$agendaItemId] : null);
			$image->setCreatedAt($this->date($row, 'createdAt'));
			$image = $this->imageMapper->insert($image);
			$imageIds[$oldId] = $image->getId();
		}
		$counts['images'] = count($imageIds);

		// rewrite image URLs embedded in rich text to the new image ids
		$unresolved = $this->rewriteImageUrls($protocolEntryEntities, $agendaItemEntities, $imageIds);
		if ($unresolved > 0) {
			$warnings[] = $unresolved . ' Bild-Verweis(e) in Texten konnte(n) nicht aufgelöst werden (Bild fehlt im Archiv).';
		}

		return ['counts' => $counts, 'meetingIds' => $meetingIds];
	}

	/**
	 * Rewrites <img src=".../apps/sitzungen/api/v1/images/<oldId>"> in
	 * protocol entry content and agenda item details to the new absolute
	 * URLs of this instance.
	 *
	 * @param array<int, ProtocolEntry> $protocolEntries old id => entity
	 * @param array<int, AgendaItem> $agendaItems old id => entity
	 * @param array<int, int> $imageIds old image id => new image id
	 * @return int number of unresolved references
	 */
	private function rewriteImageUrls(array $protocolEntries, array $agendaItems, array $imageIds): int {
		$unresolved = 0;
		$replace = function (string $html) use ($imageIds, &$unresolved): string {
			return preg_replace_callback(
				'#(<img\b[^>]*?\bsrc=")[^"]*/apps/sitzungen/api/v1/images/(\d+)([^"]*")#',
				function (array $m) use ($imageIds, &$unresolved): string {
					$oldId = (int)$m[2];
					if (!isset($imageIds[$oldId])) {
						$unresolved++;
						return $m[0];
					}
					$url = $this->urlGenerator->linkToRouteAbsolute('sitzungen.image.serve', ['id' => $imageIds[$oldId]]);
					if (!str_contains($url, '/apps/sitzungen/api/v1/images/')) {
						// route not resolvable (e.g. app routes not loaded):
						// abort instead of writing broken image URLs
						throw new \RuntimeException('Bild-URL konnte nicht erzeugt werden: ' . $url);
					}
					return $m[1] . $url . $m[3];
				},
				$html,
			) ?? $html;
		};

		foreach ($protocolEntries as $entry) {
			$new = $replace($entry->getContent());
			if ($new !== $entry->getContent()) {
				$entry->setContent($new);
				$this->protocolEntryMapper->update($entry);
			}
		}
		foreach ($agendaItems as $item) {
			$details = $item->getDetails();
			if ($details === null) {
				continue;
			}
			$new = $replace($details);
			if ($new !== $details) {
				$item->setDetails($new);
				$this->agendaItemMapper->update($item);
			}
		}
		return $unresolved;
	}

	/**
	 * Restores the exported PDFs into the mapped owners' user folders
	 * and updates the meeting rows. Runs after the import transaction;
	 * failures only produce warnings.
	 *
	 * @param array<string, string> $userMap source userId => target userId
	 * @param array<int, int> $meetingIds old meeting id => new meeting id
	 * @return string[] warnings
	 */
	private function restorePdfs(\ZipArchive $zip, array $doc, array $userMap, string $pdfFolder, array $meetingIds): array {
		$warnings = [];
		$pdfs = is_array($doc['pdfs'] ?? null) ? $doc['pdfs'] : [];
		foreach ($pdfs as $info) {
			if (!is_array($info)) {
				continue;
			}
			$oldMeetingId = (int)($info['meetingId'] ?? 0);
			$newMeetingId = $meetingIds[$oldMeetingId] ?? null;
			if ($newMeetingId === null) {
				continue;
			}
			$content = $zip->getFromName((string)($info['file'] ?? ''));
			if ($content === false) {
				$warnings[] = 'PDF fehlt im Archiv für Meeting ' . $oldMeetingId;
				continue;
			}
			try {
				$meeting = $this->meetingMapper->findById($newMeetingId);
				$owner = $userMap[(string)($info['owner'] ?? '')] ?? null;
				if ($owner === null) {
					throw new \RuntimeException('Kein Zielbenutzer für den PDF-Besitzer zugeordnet');
				}
				[$path, ] = $this->writeUserFile(
					$owner,
					$pdfFolder,
					$meeting->getStartDate()->format('Y'),
					basename((string)($info['path'] ?? '')) ?: 'protokoll-' . $newMeetingId . '.pdf',
					$content,
				);
				$meeting->setProtocolPdfPath($path);
				$meeting->setProtocolPdfOwner($owner);
				$this->meetingMapper->update($meeting);
			} catch (\Throwable $e) {
				$warnings[] = 'PDF konnte nicht wiederhergestellt werden (Meeting ' . $oldMeetingId . '): ' . $e->getMessage();
			}
		}
		return $warnings;
	}

	/**
	 * Writes a file into a user's files folder under
	 * <pdfFolder>/<year>/<filename>, creating folders as needed and
	 * appending a counter on name collisions (same scheme as
	 * ProtocolPdfService::store).
	 *
	 * @return array{0: string, 1: int} stored path (relative to the user's files root) and file id
	 */
	private function writeUserFile(string $userId, string $pdfFolder, string $year, string $filename, string $content): array {
		$folder = $this->rootFolder->getUserFolder($userId);

		$segments = array_values(array_filter(
			explode('/', $pdfFolder),
			static fn (string $segment): bool => $segment !== '',
		));
		$segments[] = $year;

		foreach ($segments as $segment) {
			try {
				$next = $folder->get($segment);
				if (!$next instanceof Folder) {
					throw new \RuntimeException($segment . ' existiert, ist aber kein Ordner');
				}
				$folder = $next;
			} catch (NotFoundException) {
				$folder = $folder->newFolder($segment);
			}
		}

		$base = preg_replace('/\.pdf$/i', '', $filename) ?: $filename;
		$candidate = $base . '.pdf';
		for ($counter = 2; ; $counter++) {
			try {
				$existing = $folder->get($candidate);
				if ($existing instanceof \OCP\Files\File) {
					$candidate = $base . '-' . $counter . '.pdf';
					continue;
				}
				throw new \RuntimeException($candidate . ' existiert, ist aber kein Ordner');
			} catch (NotFoundException) {
				break;
			}
		}
		$file = $folder->newFile($candidate, $content);

		return ['/' . implode('/', $segments) . '/' . $candidate, $file->getId()];
	}

	/**
	 * @param array{chairGroup: ?string, memberGroup: ?string} $groupMappings
	 */
	private function applySettings(array $groupMappings, string $pdfFolder): void {
		if ($groupMappings['chairGroup'] !== null) {
			$this->appConfig->setValueString(Application::APP_ID, RoleService::CONFIG_CHAIR_GROUP, $groupMappings['chairGroup']);
		}
		if ($groupMappings['memberGroup'] !== null) {
			$this->appConfig->setValueString(Application::APP_ID, RoleService::CONFIG_MEMBER_GROUP, $groupMappings['memberGroup']);
		}
		$this->appConfig->setValueString(Application::APP_ID, ProtocolPdfService::CONFIG_PDF_FOLDER, $pdfFolder);
	}

	/**
	 * Deletes all rows from all app tables.
	 *
	 * @return array<string, int> deleted counts per table
	 */
	private function wipeAllTables(): array {
		$counts = [];
		foreach (self::ALL_TABLES as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table);
			$counts[$table] = $qb->executeStatement();
		}
		return $counts;
	}

	/**
	 * Deletes image files from the app data folder, optionally keeping
	 * the given file names.
	 *
	 * @param string[] $keep
	 */
	private function deleteImageFiles(array $keep = []): void {
		try {
			$folder = $this->imageFolder();
		} catch (\Throwable) {
			return;
		}
		foreach ($folder->getDirectoryListing() as $node) {
			if (in_array($node->getName(), $keep, true)) {
				continue;
			}
			try {
				$node->delete();
			} catch (\Throwable) {
				// best effort
			}
		}
	}

	private function imageFolder(): ISimpleFolder {
		$root = $this->appDataFactory->get(Application::APP_ID);
		try {
			return $root->getFolder(self::IMAGE_FOLDER);
		} catch (NotFoundException) {
			return $root->newFolder(self::IMAGE_FOLDER);
		}
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<int, array<string, mixed>>
	 */
	private function rows(array $data, string $section): array {
		$rows = $data[$section] ?? [];
		if (!is_array($rows)) {
			return [];
		}
		return array_values(array_filter($rows, 'is_array'));
	}

	/** @param array<string, mixed> $row */
	private function str(array $row, string $field): string {
		$value = $row[$field] ?? '';
		if (!is_string($value) || trim($value) === '') {
			throw new \InvalidArgumentException('Pflichtfeld fehlt oder ist ungültig: ' . $field);
		}
		return $value;
	}

	/** @param array<string, mixed> $row */
	private function nullableStr(array $row, string $field): ?string {
		$value = $row[$field] ?? null;
		return is_string($value) && $value !== '' ? $value : null;
	}

	/** @param array<string, mixed> $row */
	private function int(array $row, string $field): int {
		return (int)($row[$field] ?? 0);
	}

	/** @param array<string, mixed> $row */
	private function bool(array $row, string $field): bool {
		return (bool)($row[$field] ?? false);
	}

	/** @param array<string, mixed> $row */
	private function date(array $row, string $field): \DateTime {
		$value = $row[$field] ?? null;
		if (!is_string($value) || $value === '') {
			throw new \InvalidArgumentException('Datumsfeld fehlt oder ist ungültig: ' . $field);
		}
		return new \DateTime($value);
	}

	/** @param array<string, mixed> $row */
	private function nullableDate(array $row, string $field): ?\DateTime {
		$value = $row[$field] ?? null;
		return is_string($value) && $value !== '' ? new \DateTime($value) : null;
	}

	/** @param array<string, mixed> $row */
	private function enum(array $row, string $field, array $allowed): string {
		$value = $this->str($row, $field);
		if (!in_array($value, $allowed, true)) {
			throw new \InvalidArgumentException('Ungültiger Wert in ' . $field . ': ' . $value);
		}
		return $value;
	}

	/** @param array<string, mixed> $row */
	private function sanitizedNullable(array $row, string $field): ?string {
		$value = $this->nullableStr($row, $field);
		if ($value === null) {
			return null;
		}
		$sanitized = trim($this->richTextSanitizer->sanitize($value));
		return $sanitized === '' ? null : $sanitized;
	}

	/**
	 * @param array<string, string> $userMap
	 * @throws \InvalidArgumentException when the source user is not mapped
	 */
	private function mappedUser(?string $sourceId, array $userMap): ?string {
		if ($sourceId === null) {
			return null;
		}
		if (!isset($userMap[$sourceId])) {
			throw new \InvalidArgumentException('Benutzer ist nicht zugeordnet: ' . $sourceId);
		}
		return $userMap[$sourceId];
	}
}

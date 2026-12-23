<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use Dompdf\Dompdf;
use OCA\Sitzungen\AppInfo\Application;
use OCA\Sitzungen\Db\AgendaItem;
use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\Meeting;
use OCA\Sitzungen\Db\Participant;
use OCA\Sitzungen\Db\ParticipantMapper;
use OCA\Sitzungen\Db\ProtocolEntry;
use OCA\Sitzungen\Db\ProtocolEntryMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUserManager;

/**
 * Renders a meeting protocol as PDF and stores it in the user's files.
 */
class ProtocolPdfService {
	public const FOLDER_NAME = 'Protokolle';
	public const CONFIG_PDF_FOLDER = 'sitzungen_pdf_folder';

	public function __construct(
		private AgendaItemMapper $agendaItemMapper,
		private ProtocolEntryMapper $protocolEntryMapper,
		private ParticipantMapper $participantMapper,
		private IRootFolder $rootFolder,
		private IAppConfig $appConfig,
		private RichTextSanitizer $richTextSanitizer,
		private IUserManager $userManager,
		private IConfig $config,
	) {
	}

	/**
	 * Generates the protocol PDF of the given meeting and stores it in
	 * <configured folder>/<year of the meeting start>/<meeting title>.pdf
	 * of the given user's files (default folder: /Protokolle). When a file
	 * with the same name already exists, an incremental number is appended
	 * ("<title>-2.pdf", "<title>-3.pdf", ...) instead of overwriting.
	 *
	 * Server-recorded timestamps (end of the meeting, participant and entry
	 * times) are UTC instants and are rendered in the timezone of the
	 * approving user; user-entered wall times (start, planned end) are
	 * printed as entered.
	 *
	 * @return array{path: string, fileId: int} the stored file path (relative
	 *         to the user's files) and the file id for direct linking
	 * @throws \OCP\DB\Exception
	 * @throws \OCP\Files\NotPermittedException
	 */
	public function exportProtocol(Meeting $meeting, string $userId): array {
		$items = $this->agendaItemMapper->findByMeetingId($meeting->getId());
		$itemsData = [];
		foreach ($items as $item) {
			$itemsData[] = [
				'item' => $item,
				'entries' => $this->protocolEntryMapper->findByAgendaItemId($item->getId()),
			];
		}
		$participants = $this->participantMapper->findByMeetingId($meeting->getId());

		$pdf = $this->renderPdf($meeting, $itemsData, $participants, $this->userTimeZone($userId));

		return $this->store($meeting, $userId, $pdf);
	}

	/**
	 * Timezone of the given user (their Nextcloud personal setting),
	 * falling back to the server default and finally UTC.
	 */
	private function userTimeZone(string $userId): \DateTimeZone {
		$tzString = trim($this->config->getUserValue($userId, 'core', 'timezone', ''));
		if ($tzString === '') {
			$tzString = date_default_timezone_get();
		}
		try {
			return new \DateTimeZone($tzString);
		} catch (\Exception) {
			return new \DateTimeZone('UTC');
		}
	}

	/**
	 * @param array<int, array{item: AgendaItem, entries: ProtocolEntry[]}> $itemsData
	 * @param Participant[] $participants
	 */
	private function renderPdf(Meeting $meeting, array $itemsData, array $participants, \DateTimeZone $timeZone): string {
		$dompdf = new Dompdf();
		$dompdf->loadHtml($this->buildHtml($meeting, $itemsData, $participants, $timeZone));
		$dompdf->setPaper('A4', 'portrait');
		$dompdf->render();

		return $dompdf->output();
	}

	/**
	 * @param array<int, array{item: AgendaItem, entries: ProtocolEntry[]}> $itemsData
	 * @param Participant[] $participants
	 */
	private function buildHtml(Meeting $meeting, array $itemsData, array $participants, \DateTimeZone $timeZone): string {
		$e = static fn (?string $value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
		// user-entered wall times (start, planned end) are printed as stored
		$formatDate = static fn (?\DateTime $date): string => $date?->format('d.m.Y H:i') ?? '—';
		// server-recorded timestamps are stored as UTC wall time and are
		// shown in the approving user's timezone
		$formatInstant = static function (?\DateTime $date) use ($timeZone): string {
			if ($date === null) {
				return '—';
			}
			$utc = new \DateTime($date->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
			return $utc->setTimezone($timeZone)->format('d.m.Y H:i');
		};
		$displayName = fn (string $userId): string => $this->userManager->get($userId)?->getDisplayName() ?? $userId;

		$html = '<!DOCTYPE html><html><head><meta charset="utf-8">'
			. '<style>body{font-family:Helvetica,sans-serif;font-size:11pt;color:#222;}'
			. 'h1{font-size:18pt;} h2{font-size:13pt;margin-top:20pt;border-bottom:1px solid #999;padding-bottom:4pt;}'
			. 'h3{font-size:11pt;margin-bottom:4pt;} .meta{color:#666;font-size:9pt;}'
			. '.entry{margin-bottom:10pt;}</style></head><body>';

		$html .= '<h1>Protokoll: ' . $e($meeting->getTitle()) . '</h1>';
		// the actual end (a UTC instant) wins; a planned end_date is a
		// user-entered wall time and is printed as entered
		$end = $meeting->getEndedAt() !== null
			? $formatInstant($meeting->getEndedAt())
			: $formatDate($meeting->getEndDate());
		$html .= '<p class="meta">Beginn: ' . $e($formatDate($meeting->getStartDate()))
			. ' &nbsp;|&nbsp; Ende: ' . $e($end) . '</p>';

		$html .= '<h2>Teilnehmer</h2><ul>';
		foreach ($participants as $participant) {
			$html .= '<li>' . $e($displayName($participant->getUserId()))
				. ' <span class="meta">(' . $e($formatInstant($participant->getParticipantTimestamp())) . ')</span></li>';
		}
		$html .= '</ul>';

		// the complete agenda, without protocol entries
		$html .= '<h2>Tagesordnung</h2><ul>';
		foreach ($itemsData as $data) {
			$item = $data['item'];
			$html .= '<li>TOP ' . $e((string)($item->getPosition() + 1)) . ': ' . $e($item->getTitle()) . '</li>';
		}
		$html .= '</ul>';

		// the detailed protocol, one section per agenda item
		$html .= '<h2>Sitzungsprotokoll</h2>';
		foreach ($itemsData as $data) {
			$item = $data['item'];
			$html .= '<h3>TOP ' . $e((string)($item->getPosition() + 1)) . ': ' . $e($item->getTitle()) . '</h3>';
			foreach ($data['entries'] as $entry) {
				$html .= '<p class="entry"><strong>' . $e($displayName($entry->getAuthor())) . '</strong>'
					. ' <span class="meta">(' . $e($formatInstant($entry->getCreatedAt())) . ')</span><br>'
					. nl2br($this->richTextSanitizer->sanitize((string)$entry->getContent())) . '</p>';
			}
		}

		$html .= '</body></html>';

		return $html;
	}

	/**
	 * @return array{path: string, fileId: int}
	 * @throws \OCP\Files\NotPermittedException
	 */
	private function store(Meeting $meeting, string $userId, string $pdf): array {
		$folder = $this->rootFolder->getUserFolder($userId);

		// hierarchy: <configured folder>/<year of the meeting start>/ —
		// every segment is created when it does not exist yet
		$segments = array_values(array_filter(
			explode('/', $this->folderName()),
			static fn (string $segment): bool => $segment !== '',
		));
		$segments[] = $meeting->getStartDate()->format('Y');

		foreach ($segments as $segment) {
			try {
				$next = $folder->get($segment);
				if (!$next instanceof Folder) {
					throw new \RuntimeException($segment . ' exists but is not a folder');
				}
				$folder = $next;
			} catch (NotFoundException) {
				$folder = $folder->newFolder($segment);
			}
		}

		// the file is named after the meeting; on a name collision an
		// incremental number is appended instead of overwriting
		$base = $meeting->getTitle();
		$filename = $base . '.pdf';
		for ($counter = 2; ; $counter++) {
			try {
				$existing = $folder->get($filename);
				if (!$existing instanceof File) {
					throw new \RuntimeException($filename . ' exists but is not a file');
				}
				$filename = $base . '-' . $counter . '.pdf';
			} catch (NotFoundException) {
				break;
			}
		}
		$file = $folder->newFile($filename, $pdf);

		return [
			'path' => '/' . implode('/', $segments) . '/' . $filename,
			'fileId' => $file->getId(),
		];
	}

	/**
	 * Reads the stored protocol PDF of a meeting.
	 *
	 * @return array{content: string, filename: string}
	 * @throws DoesNotExistException if no PDF reference is stored or the file is missing
	 */
	public function readStoredProtocol(Meeting $meeting): array {
		$path = $meeting->getProtocolPdfPath();
		$owner = $meeting->getProtocolPdfOwner();
		if ($path === null || $owner === null) {
			throw new DoesNotExistException('Kein PDF vorhanden');
		}
		try {
			$file = $this->rootFolder->getUserFolder($owner)->get(ltrim($path, '/'));
		} catch (NotFoundException) {
			throw new DoesNotExistException('PDF-Datei nicht gefunden');
		}
		if (!$file instanceof File) {
			throw new DoesNotExistException('PDF-Datei nicht gefunden');
		}

		return [
			'content' => $file->getContent(),
			'filename' => basename($path),
		];
	}

	/**
	 * Locates the stored protocol PDF of a meeting in the given user's files.
	 * Used for meetings that were approved before the PDF reference was
	 * persisted. Mirrors the naming scheme of store():
	 * <folder>/<year>/<title>.pdf with incremental suffixes on collisions.
	 *
	 * @return array{path: string}|null the path relative to the user's files
	 */
	public function findStoredProtocol(Meeting $meeting, string $userId): ?array {
		$segments = array_values(array_filter(
			explode('/', $this->folderName()),
			static fn (string $segment): bool => $segment !== '',
		));
		$segments[] = $meeting->getStartDate()->format('Y');

		$folder = $this->rootFolder->getUserFolder($userId);
		foreach ($segments as $segment) {
			try {
				$next = $folder->get($segment);
			} catch (NotFoundException) {
				return null;
			}
			if (!$next instanceof Folder) {
				return null;
			}
			$folder = $next;
		}

		$base = $meeting->getTitle();
		for ($counter = 1; $counter <= 20; $counter++) {
			$filename = $counter === 1 ? $base . '.pdf' : $base . '-' . $counter . '.pdf';
			try {
				$file = $folder->get($filename);
			} catch (NotFoundException) {
				continue;
			}
			if ($file instanceof File) {
				return ['path' => '/' . implode('/', $segments) . '/' . $filename];
			}
		}

		return null;
	}

	/**
	 * Configured PDF destination folder (relative to the user's files),
	 * falls back to the default when unset or empty.
	 */
	private function folderName(): string {
		$configured = trim($this->appConfig->getValueString(
			Application::APP_ID,
			self::CONFIG_PDF_FOLDER,
			self::FOLDER_NAME,
		));

		return $configured !== '' ? trim($configured, '/') : self::FOLDER_NAME;
	}
}

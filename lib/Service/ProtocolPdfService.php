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
use OCP\Defaults;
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
		private ImageService $imageService,
		private Defaults $defaults,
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

		// design follows the Nextcloud "Design" admin settings (theming):
		// primary color for all headings, instance name and logo in the
		// page header that dompdf repeats on every page (position: fixed)
		$primary = $this->primaryColor();

		$html = '<!DOCTYPE html><html><head><meta charset="utf-8">'
			. '<style>'
			. '@page{margin:110pt 50pt 60pt 50pt;}'
			. 'body{font-family:Helvetica,sans-serif;font-size:11pt;color:#222;}'
			. '#page-header{position:fixed;top:-85pt;left:0;right:0;height:60pt;'
			. 'border-bottom:1.5pt solid ' . $primary . ';}'
			. '#page-header table{width:100%;border-collapse:collapse;}'
			. '#page-header td{vertical-align:middle;padding:0;border:none;}'
			. '#page-header .header-name{font-size:13pt;font-weight:bold;color:' . $primary . ';}'
			. '#page-header .header-logo{text-align:right;}'
			. 'h1{font-size:18pt;color:' . $primary . ';}'
			. 'h2{font-size:13pt;margin-top:20pt;border-bottom:1px solid ' . $primary . ';padding-bottom:4pt;color:' . $primary . ';page-break-after:avoid;}'
			. 'h3{font-size:11pt;margin-bottom:4pt;color:' . $primary . ';page-break-after:avoid;}'
			. '.meta{color:#666;font-size:9pt;}'
			. '.entry{margin-bottom:10pt;page-break-inside:avoid;}'
			. '.image-note{color:#666;font-size:9pt;font-style:italic;}'
			. '</style></head><body>';

		$html .= '<div id="page-header"><table><tr>'
			. '<td class="header-name">' . $e($this->defaults->getName()) . '</td>'
			. '<td class="header-logo">' . $this->logoTag() . '</td>'
			. '</tr></table></div>';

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
				$content = nl2br($this->richTextSanitizer->sanitize((string)$entry->getContent()));
				// div (not p): the rich text content contains block-level
				// tags itself, which would auto-close a surrounding <p>
				$html .= '<div class="entry"><strong>' . $e($displayName($entry->getAuthor())) . '</strong>'
					. ' <span class="meta">(' . $e($formatInstant($entry->getCreatedAt())) . ')</span><br>'
					. $this->embedImages($content) . '</div>';
			}
		}

		$html .= '</body></html>';

		return $html;
	}

	/**
	 * Replaces <img> tags that point at the image serving endpoint with
	 * inline data URIs so dompdf can render them (it cannot fetch the
	 * authenticated endpoint). Images are scaled down to fit the page via
	 * width/height attributes. Images that cannot be loaded (unknown id,
	 * missing file, external URL) are replaced by their alt text.
	 */
	private function embedImages(string $html): string {
		if (stripos($html, '<img') === false) {
			return $html;
		}

		$doc = new \DOMDocument();
		$previous = libxml_use_internal_errors(true);
		$doc->loadHTML(
			'<?xml encoding="UTF-8"><html><body><div id="sz-pdf-root">' . $html . '</div></body></html>',
			LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD,
		);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);

		$root = $doc->getElementById('sz-pdf-root');
		if (!$root instanceof \DOMElement) {
			return $html;
		}

		foreach (iterator_to_array($root->getElementsByTagName('img')) as $img) {
			if (!$img instanceof \DOMElement) {
				continue;
			}
			$src = $img->getAttribute('src');
			$data = null;
			if (preg_match('#/apps/sitzungen/api/v1/images/(\d+)#', $src, $m) === 1) {
				try {
					$data = $this->imageService->loadImageData((int)$m[1]);
				} catch (\Throwable) {
					$data = null;
				}
			}
			if ($data === null) {
				// not loadable: keep the information as text instead of a
				// broken image
				$note = trim($img->getAttribute('alt'));
				$replacement = $doc->createElement('span', $note !== '' ? '[Bild: ' . $note . ']' : '[Bild nicht verfügbar]');
				$replacement->setAttribute('class', 'image-note');
				$img->parentNode?->insertBefore($replacement, $img);
				$img->parentNode?->removeChild($img);
				continue;
			}
			$img->setAttribute('src', 'data:' . $data['mime'] . ';base64,' . base64_encode($data['content']));
			[$width, $height] = $this->scaledDimensions($data['content'], 620, 720);
			if ($width !== null && $height !== null) {
				$img->setAttribute('width', (string)$width);
				$img->setAttribute('height', (string)$height);
			}
		}

		$out = '';
		foreach ($root->childNodes as $child) {
			$out .= $doc->saveHTML($child);
		}
		return trim($out);
	}

	/**
	 * Themed primary color from the Nextcloud "Design" admin settings,
	 * validated before being inlined into the CSS.
	 */
	private function primaryColor(): string {
		$color = trim($this->defaults->getColorPrimary());
		if (preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $color) !== 1) {
			return '#0082c9';
		}
		return $color;
	}

	/**
	 * <img> tag for the themed logo (Nextcloud "Design" admin settings),
	 * embedded as data URI and scaled to the header height. Empty string
	 * when no logo is configured.
	 */
	private function logoTag(): string {
		$logo = $this->defaults->getLogoImage();
		if ($logo === null || $logo['content'] === '') {
			return '';
		}
		[$width, $height] = $this->scaledDimensions($logo['content'], 200, 48);
		$attr = $width !== null && $height !== null
			? ' width="' . $width . '" height="' . $height . '"'
			: '';
		return '<img src="data:' . $logo['mimeType'] . ';base64,' . base64_encode($logo['content'])
			. '" alt="Logo"' . $attr . '>';
	}

	/**
	 * Scales an image proportionally to fit into maxWidth x maxHeight
	 * (CSS px; dompdf renders 1px as 0.75pt).
	 *
	 * @return array{?int, ?int} width and height, or [null, null] when the
	 *         image dimensions cannot be determined
	 */
	private function scaledDimensions(string $content, int $maxWidth, int $maxHeight): array {
		$size = @getimagesizefromstring($content);
		if ($size === false) {
			return [null, null];
		}
		[$width, $height] = $size;
		if ($width <= 0 || $height <= 0) {
			return [null, null];
		}
		$scale = min(1, $maxWidth / $width, $maxHeight / $height);
		return [(int)round($width * $scale), (int)round($height * $scale)];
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

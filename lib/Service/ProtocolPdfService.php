<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use Dompdf\Dompdf;
use OCA\Sitzungen\AppInfo\Application;
use OCA\Sitzungen\Db\AgendaItem;
use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\Meeting;
use OCA\Sitzungen\Db\MeetingTypeMapper;
use OCA\Sitzungen\Db\Participant;
use OCA\Sitzungen\Db\ParticipantMapper;
use OCA\Sitzungen\Db\ProtocolEntry;
use OCA\Sitzungen\Db\ProtocolEntryMapper;
use OCA\Sitzungen\Db\Resolution;
use OCA\Sitzungen\Db\ResolutionMapper;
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

	/** German labels of the resolution result keys */
	private const RESULT_LABELS = [
		Resolution::RESULT_UNANIMOUS => 'Einstimmig angenommen',
		Resolution::RESULT_ADOPTED => 'Angenommen',
		Resolution::RESULT_REJECTED => 'Abgelehnt',
	];

	public function __construct(
		private AgendaItemMapper $agendaItemMapper,
		private ProtocolEntryMapper $protocolEntryMapper,
		private ResolutionMapper $resolutionMapper,
		private ParticipantMapper $participantMapper,
		private IRootFolder $rootFolder,
		private IAppConfig $appConfig,
		private RichTextSanitizer $richTextSanitizer,
		private IUserManager $userManager,
		private IConfig $config,
		private ImageService $imageService,
		private Defaults $defaults,
		private MeetingTypeMapper $meetingTypeMapper,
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
	 * The caller must set the meeting's updatedAt to the approval moment
	 * before calling this (both approve flows do); the page footer prints
	 * it as the approval date.
	 *
	 * @return array{path: string, fileId: int} the stored file path (relative
	 *                                          to the user's files) and the file id for direct linking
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
				'resolution' => $this->resolutionMapper->findByAgendaItemId($item->getId()),
			];
		}
		$participants = $this->participantMapper->findByMeetingId($meeting->getId());
		$resolutions = $this->resolutionMapper->findByMeetingId($meeting->getId());

		$pdf = $this->renderPdf($meeting, $itemsData, $participants, $resolutions, $this->userTimeZone($userId));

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
	 * @param array<int, array{item: AgendaItem, entries: ProtocolEntry[], resolution: ?Resolution}> $itemsData
	 * @param Participant[] $participants
	 * @param Resolution[] $resolutions all resolutions of the meeting (including those whose TOP was deleted)
	 */
	private function renderPdf(Meeting $meeting, array $itemsData, array $participants, array $resolutions, \DateTimeZone $timeZone): string {
		$dompdf = new Dompdf();
		$dompdf->loadHtml($this->buildHtml($meeting, $itemsData, $participants, $resolutions, $timeZone));
		$dompdf->setPaper('A4', 'portrait');
		$dompdf->render();

		// Page number ("Seite n / m"), right-aligned on the footer line of
		// every page. Drawn on the canvas instead of in the HTML footer
		// because dompdf does not resolve CSS counter(page); page_script
		// runs once per page with the actual number and count, so the text
		// width can be measured per page and the right edge stays flush
		// with the content area (A4 width minus the 50pt right @page
		// margin).
		//
		// Vertical calibration against the fixed HTML footer (see
		// buildHtml: @page bottom margin 60pt, footer bottom:-40pt, 11pt
		// text): the footer div's bottom edge sits 20pt above the paper
		// bottom and the baseline of its single 11pt line lies ~2.7pt
		// above that edge. CPDF::text() expects the BOTTOM of the text box
		// (baseline = y + font box height, 0.925em for Helvetica), so the
		// font box height is subtracted as well.
		$canvas = $dompdf->getCanvas();
		$fontMetrics = $dompdf->getFontMetrics();
		$font = $fontMetrics->getFont('Helvetica', 'normal');
		$size = 11.0;
		$rightEdge = 595.28 - 50.0;
		$textBottomY = 841.89 - 20.0 - 2.7 - 0.925 * $size;
		$canvas->page_script(static function (int $pageNumber, int $pageCount, $pageCanvas, $fm) use ($font, $size, $rightEdge, $textBottomY): void {
			$text = 'Seite ' . $pageNumber . ' / ' . $pageCount;
			$width = $fm->getTextWidth($text, $font, $size);
			$pageCanvas->text($rightEdge - $width, $textBottomY, $text, $font, $size, [0.133, 0.133, 0.133]);
		});

		return $dompdf->output();
	}

	/**
	 * @param array<int, array{item: AgendaItem, entries: ProtocolEntry[], resolution: ?Resolution}> $itemsData
	 * @param Participant[] $participants
	 * @param Resolution[] $resolutions all resolutions of the meeting (including those whose TOP was deleted)
	 */
	private function buildHtml(Meeting $meeting, array $itemsData, array $participants, array $resolutions, \DateTimeZone $timeZone): string {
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
		// date-only variant of formatInstant for the page footer
		$formatInstantDate = static function (?\DateTime $date) use ($timeZone): string {
			if ($date === null) {
				return '—';
			}
			$utc = new \DateTime($date->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
			return $utc->setTimezone($timeZone)->format('d.m.Y');
		};
		$displayName = fn (string $userId): string => $this->userManager->get($userId)?->getDisplayName() ?? $userId;

		// design follows the Nextcloud "Design" admin settings (theming):
		// primary color for all headings, instance name and logo in the
		// page header that dompdf repeats on every page (position: fixed).
		// The heading styles are scoped to the .doc class so that headings
		// inside protocol entry content (user-formatted h1-h3, which the
		// sanitizer strips of all attributes) keep their entered format:
		// bold and sized, but in normal text color without the border.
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
			. '#page-footer{position:fixed;bottom:-40pt;left:0;right:0;font-size:11pt;color:#222;text-align:left;'
			. 'border-top:1.5pt solid ' . $primary . ';padding-top:6pt;}'
			. 'h1.doc{font-size:18pt;color:' . $primary . ';}'
			. 'h2.doc{font-size:13pt;margin-top:20pt;border-bottom:1px solid ' . $primary . ';padding-bottom:4pt;color:' . $primary . ';page-break-after:avoid;}'
			. 'h3.doc{font-size:11pt;margin-bottom:4pt;color:' . $primary . ';page-break-after:avoid;}'
			. '.meta{color:#666;font-size:9pt;}'
			. '.agenda-plain{list-style:none;margin:0;padding-left:0;}'
			. '.entry{margin-bottom:10pt;page-break-inside:avoid;}'
			// the Beschluss block of a TOP (mirrors the "Beschlussfassung"
			// section of the detail view): accent bar in the primary color,
			// bold title and result line
			. '.resolution{margin:4pt 0 10pt;padding-left:8pt;border-left:2pt solid ' . $primary . ';page-break-inside:avoid;}'
			. '.resolution p{margin:0 0 3pt;}'
			. '.resolution-title{font-weight:bold;color:' . $primary . ';}'
			// entry headings come from the editor toolbar, which maps
			// H1 -> h2, H2 -> h3, H3 -> h4 (2pt smaller than h3).
			// h2/h3 keep the dompdf defaults (1.5em/1.17em, bold);
			// h4 would default to body size, so it is set explicitly:
			// h3 is 1.17em of the 11pt body = 12.87pt, minus 2pt.
			// A legacy h1 in entry content is rendered like an h2.
			. '.entry h1{font-size:1.5em;}'
			. '.entry h4{font-size:10.87pt;font-weight:bold;}'
			. '.image-note{color:#666;font-size:9pt;font-style:italic;}'
			// tables in protocol entry content: collapsed borders, header
			// row with light background, alternating row shading
			. '.entry table{border-collapse:collapse;width:100%;margin:6pt 0;page-break-inside:auto;}'
			. '.entry th,.entry td{border:0.75pt solid #999;padding:4pt 6pt;vertical-align:top;text-align:left;font-size:10pt;'
			. 'overflow-wrap:break-word;word-wrap:break-word;}'
			. '.entry th{background:#e8e8e8;font-weight:bold;}'
			. '.entry tr:nth-child(even) td{background:#f5f5f5;}'
			. '.entry tr{page-break-inside:avoid;}'
			. '</style></head><body>';

		$html .= '<div id="page-header"><table><tr>'
			. '<td class="header-name">' . $e($this->defaults->getName()) . '</td>'
			. '<td class="header-logo">' . $this->logoTag() . '</td>'
			. '</tr></table></div>';

		// page footer, repeated on every page like the header: protocol of
		// the meeting TYPE, the start date (user-entered wall time, printed
		// as entered) and the approval date. The approval date is the
		// meeting's updatedAt, which both approve flows set to the approval
		// moment immediately before rendering (the meeting is read-only
		// afterwards); as a server-recorded instant it is shown in the
		// approving user's timezone.
		$typeName = 'Sitzung';
		if ($meeting->getTypeId() !== null) {
			try {
				$typeName = $this->meetingTypeMapper->findById($meeting->getTypeId())->getName();
			} catch (DoesNotExistException) {
				// unknown type: keep the generic fallback
			}
		}
		$html .= '<div id="page-footer">Protokoll der ' . $e($typeName)
			. ' vom ' . $e($meeting->getStartDate()?->format('d.m.Y') ?? '—')
			. ' - genehmigt am ' . $e($formatInstantDate($meeting->getUpdatedAt())) . '</div>';

		// document title: protocol of the meeting TYPE (not the meeting
		// name, which usually starts with the date)
		$html .= '<h1 class="doc">Protokoll ' . $e($typeName) . '</h1>';
		// the actual end (a UTC instant) wins; a planned end_date is a
		// user-entered wall time and is printed as entered
		$end = $meeting->getEndedAt() !== null
			? $formatInstant($meeting->getEndedAt())
			: $formatDate($meeting->getEndDate());
		$html .= '<p class="meta">Beginn: ' . $e($formatDate($meeting->getStartDate()))
			. ' &nbsp;|&nbsp; Ende: ' . $e($end) . '</p>';
		// the two meeting roles, directly under the Beginn row
		$chair = $meeting->getChair();
		$minuteTaker = $meeting->getMinuteTaker();
		$html .= '<p class="meta">Leitung der Sitzung: '
			. $e($chair !== null && $chair !== '' ? $displayName($chair) : '—') . '</p>';
		$html .= '<p class="meta">Schriftführer: '
			. $e($minuteTaker !== null && $minuteTaker !== '' ? $displayName($minuteTaker) : '—') . '</p>';

		// consolidated list of all resolutions of the meeting, similar to
		// the Beschlüsse page; only rendered when the meeting has any.
		// Unlike the per-TOP blocks in the Sitzungsprotokoll section this
		// also includes resolutions whose TOP was deleted (item deletion
		// does not cascade to resolutions). Meeting and date are not
		// repeated per resolution: the whole document is the protocol of
		// this one meeting.
		if ($resolutions !== []) {
			$itemsById = [];
			foreach ($itemsData as $data) {
				$itemsById[$data['item']->getId()] = $data['item'];
			}
			$html .= '<h2 class="doc">Beschlüsse</h2>';
			foreach ($resolutions as $resolution) {
				$item = $itemsById[$resolution->getAgendaItemId()] ?? null;
				$topLabel = $item !== null
					? 'TOP ' . (string)($item->getPosition() + 1) . ': ' . $item->getTitle()
					: '–';
				$resultLabel = self::RESULT_LABELS[$resolution->getResult() ?? ''] ?? '—';
				$html .= '<div class="resolution">'
					. '<p class="resolution-title">' . $e($resolution->getTitle()) . '</p>'
					. '<p class="meta">' . $e($topLabel) . '</p>';
				$description = trim((string)$resolution->getDescription());
				if ($description !== '') {
					$html .= '<p>' . nl2br($e($description)) . '</p>';
				}
				$html .= '<p><strong>Ergebnis: ' . $e($resultLabel) . '</strong></p>'
					. '</div>';
			}
		}

		$html .= '<h2 class="doc">Teilnehmer</h2><ul>';
		foreach ($participants as $participant) {
			$html .= '<li>' . $e($displayName($participant->getUserId()))
				. ' <span class="meta">(' . $e($formatInstant($participant->getParticipantTimestamp())) . ')</span></li>';
		}
		$html .= '</ul>';

		// the complete agenda, without protocol entries: plain numbered
		// lines (no bullets, no "TOP" prefix); the numbers are rendered
		// explicitly from the item position so they match the TOP headers
		// of the protocol section even when positions have gaps
		$html .= '<h2 class="doc">Tagesordnung</h2><ul class="agenda-plain">';
		foreach ($itemsData as $data) {
			$item = $data['item'];
			$html .= '<li>' . $e((string)($item->getPosition() + 1)) . '. ' . $e($item->getTitle()) . '</li>';
		}
		$html .= '</ul>';

		// the detailed protocol, one section per agenda item
		$html .= '<h2 class="doc">Sitzungsprotokoll</h2>';
		foreach ($itemsData as $data) {
			$item = $data['item'];
			$html .= '<h3 class="doc">TOP ' . $e((string)($item->getPosition() + 1)) . ': ' . $e($item->getTitle()) . '</h3>';
			foreach ($data['entries'] as $entry) {
				$content = nl2br($this->richTextSanitizer->sanitize((string)$entry->getContent()));
				// div (not p): the rich text content contains block-level
				// tags itself, which would auto-close a surrounding <p>
				$html .= '<div class="entry">' . $this->embedImages($content) . '</div>';
			}
			// the Beschluss of the TOP, below its protocol entries like in
			// the detail view; only rendered when one exists
			$resolution = $data['resolution'];
			if ($resolution !== null) {
				$resultLabel = self::RESULT_LABELS[$resolution->getResult() ?? ''] ?? '—';
				$html .= '<div class="resolution">'
					. '<p class="resolution-title">Beschluss: ' . $e($resolution->getTitle()) . '</p>';
				$description = trim((string)$resolution->getDescription());
				if ($description !== '') {
					$html .= '<p>' . nl2br($e($description)) . '</p>';
				}
				$html .= '<p><strong>Ergebnis: ' . $e($resultLabel) . '</strong></p>'
					. '</div>';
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
	 *                           image dimensions cannot be determined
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

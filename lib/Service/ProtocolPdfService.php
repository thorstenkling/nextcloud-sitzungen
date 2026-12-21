<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use Dompdf\Dompdf;
use OCA\Sitzungen\Db\AgendaItem;
use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\Meeting;
use OCA\Sitzungen\Db\Participant;
use OCA\Sitzungen\Db\ParticipantMapper;
use OCA\Sitzungen\Db\ProtocolEntry;
use OCA\Sitzungen\Db\ProtocolEntryMapper;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;

/**
 * Renders a meeting protocol as PDF and stores it in the user's files.
 */
class ProtocolPdfService {
	public const FOLDER_NAME = 'Protokolle';

	public function __construct(
		private AgendaItemMapper $agendaItemMapper,
		private ProtocolEntryMapper $protocolEntryMapper,
		private ParticipantMapper $participantMapper,
		private IRootFolder $rootFolder,
	) {
	}

	/**
	 * Generates the protocol PDF of the given meeting and stores it in
	 * /Protokolle/protokoll-<meetingId>.pdf of the given user's files.
	 *
	 * @return string the stored file path, relative to the user's files
	 * @throws \OCP\DB\Exception
	 * @throws \OCP\Files\NotPermittedException
	 */
	public function exportProtocol(Meeting $meeting, string $userId): string {
		$items = $this->agendaItemMapper->findByMeetingId($meeting->getId());
		$itemsData = [];
		foreach ($items as $item) {
			$itemsData[] = [
				'item' => $item,
				'entries' => $this->protocolEntryMapper->findByAgendaItemId($item->getId()),
			];
		}
		$participants = $this->participantMapper->findByMeetingId($meeting->getId());

		$pdf = $this->renderPdf($meeting, $itemsData, $participants);

		return $this->store($userId, $meeting->getId(), $pdf);
	}

	/**
	 * @param array<int, array{item: AgendaItem, entries: ProtocolEntry[]}> $itemsData
	 * @param Participant[] $participants
	 */
	private function renderPdf(Meeting $meeting, array $itemsData, array $participants): string {
		$dompdf = new Dompdf();
		$dompdf->loadHtml($this->buildHtml($meeting, $itemsData, $participants));
		$dompdf->setPaper('A4', 'portrait');
		$dompdf->render();

		return $dompdf->output();
	}

	/**
	 * @param array<int, array{item: AgendaItem, entries: ProtocolEntry[]}> $itemsData
	 * @param Participant[] $participants
	 */
	private function buildHtml(Meeting $meeting, array $itemsData, array $participants): string {
		$e = static fn (?string $value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
		$formatDate = static fn (?\DateTime $date): string => $date?->format('d.m.Y H:i') ?? '—';

		$html = '<!DOCTYPE html><html><head><meta charset="utf-8">'
			. '<style>body{font-family:Helvetica,sans-serif;font-size:11pt;color:#222;}'
			. 'h1{font-size:18pt;} h2{font-size:13pt;margin-top:20pt;border-bottom:1px solid #999;padding-bottom:4pt;}'
			. 'h3{font-size:11pt;margin-bottom:4pt;} .meta{color:#666;font-size:9pt;}'
			. '.entry{margin-bottom:10pt;}</style></head><body>';

		$html .= '<h1>Protokoll: ' . $e($meeting->getTitle()) . '</h1>';
		$html .= '<p class="meta">Beginn: ' . $e($formatDate($meeting->getStartDate()))
			. ' &nbsp;|&nbsp; Ende: ' . $e($formatDate($meeting->getEndDate())) . '</p>';

		$html .= '<h2>Teilnehmer</h2><ul>';
		foreach ($participants as $participant) {
			$html .= '<li>' . $e($participant->getUserId())
				. ' <span class="meta">(' . $e($formatDate($participant->getParticipantTimestamp())) . ')</span></li>';
		}
		$html .= '</ul>';

		$html .= '<h2>Tagesordnung</h2>';
		foreach ($itemsData as $data) {
			$item = $data['item'];
			$html .= '<h3>TOP ' . $e((string)$item->getPosition()) . ': ' . $e($item->getTitle()) . '</h3>';
			foreach ($data['entries'] as $entry) {
				$html .= '<p class="entry"><strong>' . $e($entry->getAuthor()) . '</strong>'
					. ' <span class="meta">(' . $e($formatDate($entry->getCreatedAt())) . ')</span><br>'
					. nl2br($e($entry->getContent())) . '</p>';
			}
		}

		$html .= '</body></html>';

		return $html;
	}

	/**
	 * @throws \OCP\Files\NotPermittedException
	 */
	private function store(string $userId, int $meetingId, string $pdf): string {
		$userFolder = $this->rootFolder->getUserFolder($userId);

		try {
			$folder = $userFolder->get(self::FOLDER_NAME);
			if (!$folder instanceof Folder) {
				throw new \RuntimeException(self::FOLDER_NAME . ' exists but is not a folder');
			}
		} catch (NotFoundException) {
			$folder = $userFolder->newFolder(self::FOLDER_NAME);
		}

		$filename = 'protokoll-' . $meetingId . '.pdf';
		try {
			$file = $folder->get($filename);
			if (!$file instanceof File) {
				throw new \RuntimeException($filename . ' exists but is not a file');
			}
			$file->putContent($pdf);
		} catch (NotFoundException) {
			$folder->newFile($filename, $pdf);
		}

		return '/' . self::FOLDER_NAME . '/' . $filename;
	}
}

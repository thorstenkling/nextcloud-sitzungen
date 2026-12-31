<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Controller;

use OCA\Sitzungen\Service\ExportService;
use OCA\Sitzungen\Service\ImportService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

/**
 * Admin-only endpoints for data export, import and deletion.
 *
 * Unlike the board-facing controllers these methods deliberately carry
 * no #[NoAdminRequired] attribute: the framework then requires a
 * Nextcloud administrator for every action.
 */
class AdminController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private ExportService $exportService,
		private ImportService $importService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Export all app data as a ZIP archive (admin-only).
	 *
	 * NoCSRFRequired: the download is triggered by a plain browser
	 * navigation (window.location), which cannot send the requesttoken
	 * header. The endpoint is read-only and admin-gated; a cross-site
	 * trigger could only make the admin's own browser download the file,
	 * the response is not readable by the attacker. The state-changing
	 * methods below keep the CSRF check (called via axios, which sends
	 * the token).
	 *
	 * @return DataDownloadResponse|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 */
	#[NoCSRFRequired]
	public function export(): DataDownloadResponse|DataResponse {
		try {
			return $this->exportService->export();
		} catch (\Throwable $e) {
			return new DataResponse(['message' => 'Export fehlgeschlagen: ' . $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Validate an import archive and report what an import would do
	 * (admin-only). Nothing is written.
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 */
	public function importValidate(): DataResponse {
		$file = $this->request->getUploadedFile('file');
		if (empty($file)) {
			return new DataResponse(['message' => 'Keine Datei hochgeladen (Multipart-Feld „file“)'], Http::STATUS_BAD_REQUEST);
		}
		try {
			return new DataResponse($this->importService->validate($file));
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Execute an import, replacing all existing data (admin-only).
	 *
	 * @param string $mappings JSON: {"users": {sourceId: targetId}, "groups": {"chairGroup": gid|null, "memberGroup": gid|null}, "pdfFolder": string}
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 */
	public function import(string $mappings = ''): DataResponse {
		$file = $this->request->getUploadedFile('file');
		if (empty($file)) {
			return new DataResponse(['message' => 'Keine Datei hochgeladen (Multipart-Feld „file“)'], Http::STATUS_BAD_REQUEST);
		}
		$decoded = json_decode($mappings, true);
		if (!is_array($decoded)) {
			return new DataResponse(['message' => 'Ungültige Zuordnungen (mappings)'], Http::STATUS_BAD_REQUEST);
		}
		try {
			return new DataResponse($this->importService->import($file, $decoded));
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			return new DataResponse(['message' => 'Import fehlgeschlagen: ' . $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Delete all app data (admin-only). App configuration is kept.
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 */
	public function deleteAll(): DataResponse {
		try {
			return new DataResponse(['deleted' => $this->importService->deleteAll()]);
		} catch (\Throwable $e) {
			return new DataResponse(['message' => 'Löschen fehlgeschlagen: ' . $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}

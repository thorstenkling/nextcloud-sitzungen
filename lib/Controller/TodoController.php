<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Controller;

use OCA\Sitzungen\Db\Todo;
use OCA\Sitzungen\Exception\ForbiddenException;
use OCA\Sitzungen\Service\TodoService;
use OCP\AppFramework\ApiController;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

class TodoController extends ApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		private TodoService $todoService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Create a to-do for an agenda item (only the meeting's minute-taker)
	 *
	 * @param int $id agenda item id
	 * @param string $title
	 * @param ?string $description optional
	 * @param ?array $assignees optional list of user ids
	 * @param ?string $deadline optional ISO 8601 datetime
	 * @return DataResponse<Http::STATUS_CREATED, \OCA\Sitzungen\Db\Todo, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function create(
		int $id,
		string $title,
		?string $description = null,
		?array $assignees = null,
		?string $deadline = null,
	): DataResponse {
		$title = trim($title);
		if ($title === '' || mb_strlen($title) > 256) {
			return new DataResponse(['message' => 'Ungültiger Titel'], Http::STATUS_BAD_REQUEST);
		}
		$description = $this->normalizeOptionalText($description);
		$deadlineDate = $this->parseDeadline($deadline);
		if ($deadline !== null && trim($deadline) !== '' && $deadlineDate === null) {
			return new DataResponse(['message' => 'Ungültiges Format der Fälligkeit'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$todo = $this->todoService->createTodo($id, $title, $description, $assignees ?? [], $deadlineDate);
			return new DataResponse($todo, Http::STATUS_CREATED);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Tagesordnungspunkt nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * List all to-dos with meeting id/title and assignees (any board member)
	 *
	 * @return DataResponse<Http::STATUS_OK, array<int, array<string, mixed>>, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): DataResponse {
		try {
			return new DataResponse($this->todoService->listTodos());
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * Single to-do with meeting id/title and assignees (any board member)
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(int $id): DataResponse {
		try {
			return new DataResponse($this->todoService->getTodo($id));
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Todo nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * Update a to-do (only the meeting's minute-taker).
	 * Omitted fields stay unchanged; an empty assignees array clears all assignees.
	 *
	 * @param int $id
	 * @param ?string $title
	 * @param ?string $description
	 * @param ?array $assignees
	 * @param ?string $deadline ISO 8601 datetime
	 * @param ?string $status open|done
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\Todo, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function update(
		int $id,
		?string $title = null,
		?string $description = null,
		?array $assignees = null,
		?string $deadline = null,
		?string $status = null,
	): DataResponse {
		if ($title === null && $description === null && $assignees === null && $deadline === null && $status === null) {
			return new DataResponse(['message' => 'Nichts zu aktualisieren'], Http::STATUS_BAD_REQUEST);
		}
		if ($title !== null) {
			$title = trim($title);
			if ($title === '' || mb_strlen($title) > 256) {
				return new DataResponse(['message' => 'Ungültiger Titel'], Http::STATUS_BAD_REQUEST);
			}
		}
		if ($status !== null && !in_array($status, Todo::STATUSES, true)) {
			return new DataResponse(['message' => 'Ungültiger Status'], Http::STATUS_BAD_REQUEST);
		}
		$description = $this->normalizeOptionalText($description);
		$deadlineDate = $this->parseDeadline($deadline);
		if ($deadline !== null && trim($deadline) !== '' && $deadlineDate === null) {
			return new DataResponse(['message' => 'Ungültiges Format der Fälligkeit'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$todo = $this->todoService->updateTodo($id, $title, $description, $assignees, $deadlineDate, $status);
			return new DataResponse($todo);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Todo nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Delete a to-do (only the meeting's minute-taker)
	 *
	 * @param int $id
	 * @return DataResponse<Http::STATUS_OK, \OCA\Sitzungen\Db\Todo, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function destroy(int $id): DataResponse {
		try {
			$todo = $this->todoService->deleteTodo($id);
			return new DataResponse($todo);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'Todo nicht gefunden'], Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}
	}

	private function normalizeOptionalText(?string $value): ?string {
		if ($value === null) {
			return null;
		}
		$value = trim($value);
		return $value === '' ? null : $value;
	}

	private function parseDeadline(?string $deadline): ?\DateTime {
		if ($deadline === null || trim($deadline) === '') {
			return null;
		}
		try {
			return new \DateTime($deadline);
		} catch (\Exception) {
			return null;
		}
	}
}

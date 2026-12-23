<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\Db\AgendaItemMapper;
use OCA\Sitzungen\Db\Meeting;
use OCA\Sitzungen\Db\MeetingMapper;
use OCA\Sitzungen\Db\Todo;
use OCA\Sitzungen\Db\TodoAssignee;
use OCA\Sitzungen\Db\TodoAssigneeMapper;
use OCA\Sitzungen\Db\TodoMapper;
use OCA\Sitzungen\Exception\ForbiddenException;
use OCP\IUserManager;

/**
 * To-do use cases. Create/update/delete require the current user to be
 * the minute-taker of the meeting that owns the agenda item AND a member
 * of one of the configured board groups; listing requires board
 * membership. All permission checks happen here.
 */
class TodoService {
	public function __construct(
		private TodoMapper $todoMapper,
		private TodoAssigneeMapper $assigneeMapper,
		private AgendaItemMapper $agendaItemMapper,
		private MeetingMapper $meetingMapper,
		private RoleService $roleService,
		private IUserManager $userManager,
	) {
	}

	/**
	 * @param string[] $assignees user ids
	 * @throws ForbiddenException if the current user is not a board-member minute-taker of the meeting
	 * @throws \InvalidArgumentException if an assignee does not exist
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the agenda item does not exist
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function createTodo(
		int $agendaItemId,
		string $title,
		?string $description,
		array $assignees,
		?\DateTime $deadline,
	): Todo {
		$meeting = $this->getMeetingForAgendaItem($agendaItemId);
		$userId = $this->requireMinuteTaker($meeting);
		$this->validateAssignees($assignees);

		$now = new \DateTime('now');
		$todo = new Todo();
		$todo->setAgendaItemId($agendaItemId);
		$todo->setTitle($title);
		$todo->setDescription($description);
		$todo->setDeadline($deadline);
		$todo->setStatus(Todo::STATUS_OPEN);
		$todo->setCreatedBy($userId);
		$todo->setCreatedAt($now);
		$todo->setUpdatedAt($now);
		$todo = $this->todoMapper->insert($todo);

		$this->replaceAssignees($todo->getId(), $assignees);

		return $todo;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 * @throws ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function listTodos(): array {
		$this->roleService->requireBoardMember();

		return $this->assemble($this->todoMapper->findAll());
	}

	/**
	 * @return array<string, mixed>
	 * @throws ForbiddenException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function getTodo(int $id): array {
		$this->roleService->requireBoardMember();

		$todos = $this->assemble([$this->todoMapper->findById($id)]);
		return $todos[0];
	}

	/**
	 * @param string[]|null $assignees null means "no change", an empty array clears all assignees
	 * @throws ForbiddenException if the current user is not a board-member minute-taker of the meeting
	 * @throws \InvalidArgumentException if an assignee does not exist
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function updateTodo(
		int $id,
		?string $title,
		?string $description,
		?array $assignees,
		?\DateTime $deadline,
		?string $status,
	): Todo {
		$todo = $this->todoMapper->findById($id);
		$meeting = $this->getMeetingForAgendaItem($todo->getAgendaItemId());
		$this->requireMinuteTaker($meeting);

		if ($assignees !== null) {
			$this->validateAssignees($assignees);
		}

		if ($title !== null) {
			$todo->setTitle($title);
		}
		if ($description !== null) {
			$todo->setDescription($description);
		}
		if ($deadline !== null) {
			$todo->setDeadline($deadline);
		}
		if ($status !== null) {
			$todo->setStatus($status);
		}
		$todo->setUpdatedAt(new \DateTime('now'));
		$todo = $this->todoMapper->update($todo);

		if ($assignees !== null) {
			$this->replaceAssignees($id, $assignees);
		}

		return $todo;
	}

	/**
	 * @throws ForbiddenException if the current user is not a board-member minute-taker of the meeting
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	public function deleteTodo(int $id): Todo {
		$todo = $this->todoMapper->findById($id);
		$meeting = $this->getMeetingForAgendaItem($todo->getAgendaItemId());
		$this->requireMinuteTaker($meeting);

		$this->assigneeMapper->deleteByTodoId($id);
		return $this->todoMapper->delete($todo);
	}

	/**
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	private function getMeetingForAgendaItem(int $agendaItemId): Meeting {
		$item = $this->agendaItemMapper->findById($agendaItemId);
		return $this->meetingMapper->findById($item->getMeetingId());
	}

	/**
	 * @throws ForbiddenException if the current user is not a board-member minute-taker
	 */
	private function requireMinuteTaker(Meeting $meeting): string {
		$userId = $this->roleService->getCurrentUserId();
		$minuteTaker = $meeting->getMinuteTaker();
		if ($userId === null || $minuteTaker === null || $userId !== $minuteTaker) {
			throw new ForbiddenException('Nur der Schriftführer der Sitzung kann Todos verwalten');
		}
		if (!$this->roleService->isBoardMember()) {
			throw new ForbiddenException('Nur ein Vorstandsmitglied als Schriftführer kann Todos verwalten');
		}
		return $userId;
	}

	/**
	 * @param string[] $assignees
	 * @throws \InvalidArgumentException if an assignee does not exist
	 */
	private function validateAssignees(array $assignees): void {
		foreach ($assignees as $userId) {
			if (!is_string($userId) || trim($userId) === '') {
				throw new \InvalidArgumentException('Ungültiger Zuständiger');
			}
			if ($this->userManager->get($userId) === null) {
				throw new \InvalidArgumentException('Unbekannter Benutzer: ' . $userId);
			}
		}
	}

	/**
	 * @param string[] $assignees
	 * @throws \OCP\DB\Exception
	 */
	private function replaceAssignees(int $todoId, array $assignees): void {
		$this->assigneeMapper->deleteByTodoId($todoId);
		foreach (array_unique($assignees) as $userId) {
			$assignee = new TodoAssignee();
			$assignee->setTodoId($todoId);
			$assignee->setUserId($userId);
			$this->assigneeMapper->insert($assignee);
		}
	}

	/**
	 * @param Todo[] $todos
	 * @return array<int, array<string, mixed>>
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 */
	private function assemble(array $todos): array {
		$itemCache = [];
		$meetingCache = [];
		$result = [];
		foreach ($todos as $todo) {
			$agendaItemId = $todo->getAgendaItemId();
			if (!isset($itemCache[$agendaItemId])) {
				$itemCache[$agendaItemId] = $this->agendaItemMapper->findById($agendaItemId);
			}
			$meetingId = $itemCache[$agendaItemId]->getMeetingId();
			if (!isset($meetingCache[$meetingId])) {
				$meetingCache[$meetingId] = $this->meetingMapper->findById($meetingId);
			}
			$meeting = $meetingCache[$meetingId];

			$assignees = array_map(
				static fn (TodoAssignee $assignee): string => $assignee->getUserId(),
				$this->assigneeMapper->findByTodoId($todo->getId()),
			);

			$result[] = array_merge(
				$todo->jsonSerialize(),
				[
					'meetingId' => $meetingId,
					'meetingTitle' => $meeting->getTitle(),
					'assignees' => $assignees,
				],
			);
		}
		return $result;
	}
}

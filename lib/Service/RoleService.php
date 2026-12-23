<?php

declare(strict_types=1);

namespace OCA\Sitzungen\Service;

use OCA\Sitzungen\AppInfo\Application;
use OCA\Sitzungen\Exception\ForbiddenException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Resolves the board roles (chair / member) of the current user.
 *
 * The Nextcloud group IDs for both roles are stored in the app config
 * and can be changed by an admin; the constants below are the defaults.
 */
class RoleService {
	public const CONFIG_CHAIR_GROUP = 'sitzungen_chair_group';
	public const CONFIG_MEMBER_GROUP = 'sitzungen_member_group';
	public const DEFAULT_CHAIR_GROUP = 'Vorstandsvorsitzende';
	public const DEFAULT_MEMBER_GROUP = 'Vorstandsmitglieder';

	public function __construct(
		private IGroupManager $groupManager,
		private IUserSession $userSession,
		private IAppConfig $appConfig,
		private IConfig $config,
	) {
	}

	public function getChairGroupId(): string {
		return $this->appConfig->getValueString(
			Application::APP_ID,
			self::CONFIG_CHAIR_GROUP,
			self::DEFAULT_CHAIR_GROUP,
		);
	}

	public function getMemberGroupId(): string {
		return $this->appConfig->getValueString(
			Application::APP_ID,
			self::CONFIG_MEMBER_GROUP,
			self::DEFAULT_MEMBER_GROUP,
		);
	}

	public function getCurrentUserId(): ?string {
		return $this->userSession->getUser()?->getUID();
	}

	public function getCurrentUser(): ?IUser {
		return $this->userSession->getUser();
	}

	/**
	 * Nextcloud administrator (instance-wide super user).
	 */
	public function isAdmin(?IUser $user = null): bool {
		$user ??= $this->userSession->getUser();
		if ($user === null) {
			return false;
		}
		return $this->groupManager->isAdmin($user->getUID());
	}

	/**
	 * Timezone of the given user (their Nextcloud personal setting),
	 * falling back to the server default. Used to render server-recorded
	 * UTC instants (started_at, ended_at, created_at, ...) in the user's
	 * local time.
	 */
	public function getTimeZone(string $userId): string {
		$tz = trim($this->config->getUserValue($userId, 'core', 'timezone', ''));
		return $tz !== '' ? $tz : date_default_timezone_get();
	}

	public function isChair(?IUser $user = null): bool {
		$user ??= $this->userSession->getUser();
		if ($user === null) {
			return false;
		}
		return $this->groupManager->isInGroup($user->getUID(), $this->getChairGroupId());
	}

	/**
	 * Board member = member of the chair group or the member group.
	 */
	public function isBoardMember(?IUser $user = null): bool {
		$user ??= $this->userSession->getUser();
		if ($user === null) {
			return false;
		}
		return $this->groupManager->isInGroup($user->getUID(), $this->getChairGroupId())
			|| $this->groupManager->isInGroup($user->getUID(), $this->getMemberGroupId());
	}

	/**
	 * @throws ForbiddenException if the current user is no board member
	 */
	public function requireBoardMember(): string {
		$userId = $this->getCurrentUserId();
		if ($userId === null || !$this->isBoardMember()) {
			throw new ForbiddenException('Vorstandsmitgliedschaft erforderlich');
		}
		return $userId;
	}

	/**
	 * @throws ForbiddenException if the current user is not the chair
	 */
	public function requireChair(): string {
		$userId = $this->getCurrentUserId();
		if ($userId === null || !$this->isChair()) {
			throw new ForbiddenException('Rolle der Sitzungsleitung erforderlich');
		}
		return $userId;
	}

	/**
	 * Access to the meeting type configuration: members of the chair group
	 * (Vorstandsvorsitzende) and Nextcloud administrators.
	 *
	 * @throws ForbiddenException if the current user is neither
	 */
	public function requireChairOrAdmin(): string {
		$userId = $this->getCurrentUserId();
		if ($userId === null || (!$this->isChair() && !$this->isAdmin())) {
			throw new ForbiddenException('Rolle der Sitzungsleitung erforderlich');
		}
		return $userId;
	}

	/**
	 * User IDs of all members of both configured board groups.
	 *
	 * @return string[]
	 */
	public function getBoardMemberIds(): array {
		$ids = [];
		foreach ([$this->getChairGroupId(), $this->getMemberGroupId()] as $groupId) {
			$group = $this->groupManager->get($groupId);
			if ($group === null) {
				continue;
			}
			foreach ($group->getUsers() as $user) {
				$ids[$user->getUID()] = true;
			}
		}
		return array_keys($ids);
	}

	/**
	 * Members of the configured chair group with display names, for
	 * dropdowns (meeting chair / minute-taker).
	 *
	 * @return array<int, array{userId: string, displayName: string}>
	 */
	public function getChairGroupMembers(): array {
		return $this->getGroupMembers($this->getChairGroupId());
	}

	/**
	 * Members of the configured member group (Vorstandsmitglieder) with
	 * display names, for the attendance list (Anwesenheit).
	 *
	 * @return array<int, array{userId: string, displayName: string}>
	 */
	public function getMemberGroupMembers(): array {
		return $this->getGroupMembers($this->getMemberGroupId());
	}

	/**
	 * @return array<int, array{userId: string, displayName: string}>
	 */
	private function getGroupMembers(string $groupId): array {
		$group = $this->groupManager->get($groupId);
		if ($group === null) {
			return [];
		}

		$members = [];
		foreach ($group->getUsers() as $user) {
			$members[] = [
				'userId' => $user->getUID(),
				'displayName' => $user->getDisplayName(),
			];
		}
		return $members;
	}
}

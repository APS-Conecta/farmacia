<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Access;

use OCP\IGroupManager;
use OCP\IUserSession;

/**
 * Who edits (ADR-0006): the two pharmacist cargo groups the suite's
 * Provisionador creates, and Nextcloud administrators. Everyone else reads.
 */
class Access {
	private const EDITOR_GROUPS = ['role-jefe-farmacia', 'role-quimico-farmaceutico'];

	public function __construct(
		private IGroupManager $groups,
		private IUserSession $session,
	) {
	}

	/** Whether the signed-in account edits. */
	public function edits(): bool {
		$uid = $this->session->getUser()?->getUID();
		if ($uid === null) {
			return false;
		}
		foreach (self::EDITOR_GROUPS as $group) {
			if ($this->groups->isInGroup($uid, $group)) {
				return true;
			}
		}

		return $this->groups->isAdmin($uid);
	}
}

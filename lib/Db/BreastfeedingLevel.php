<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One Nivel de lactancia of the pharmacy's vocabulary — see CONTEXT.md.
 *
 * @method string getName()
 * @method void setName(string $name)
 * @method int getSortOrder()
 * @method void setSortOrder(int $sortOrder)
 * @method string getColour()
 * @method void setColour(string $colour)
 */
class BreastfeedingLevel extends Entity {
	protected $name = '';
	protected $sortOrder = 0;
	// red, orange, green or grey.
	protected $colour = '';

	public function __construct() {
		$this->addType('sortOrder', 'integer');
	}
}

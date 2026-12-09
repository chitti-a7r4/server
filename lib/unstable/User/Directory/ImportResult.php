<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\User\Directory;

/**
 * Outcome of {@see IUserDirectory::import()}, by external id
 *
 * @experimental 36.0.0
 */
final readonly class ImportResult {
	/**
	 * @param array<string, IDirectoryEntry> $imported
	 * @param array<string, ?IDirectoryEntry> $conflicts
	 * @experimental 36.0.0
	 */
	public function __construct(
		private array $imported,
		private array $conflicts,
	) {
	}

	/**
	 * The users added to the directory
	 *
	 * @return array<string, IDirectoryEntry>
	 * @experimental 36.0.0
	 */
	public function getImported(): array {
		return $this->imported;
	}

	/**
	 * The users not added because their legacy user id, identifier, external id or
	 * external reference is taken, with the user holding it, or null when another
	 * user of the same import holds it
	 *
	 * @return array<string, ?IDirectoryEntry>
	 * @experimental 36.0.0
	 */
	public function getConflicts(): array {
		return $this->conflicts;
	}
}

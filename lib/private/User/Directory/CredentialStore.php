<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\User\Directory;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Password hashes of directory entries. They are stored in the directory but
 * not mapped on {@see DirectoryEntry}, so they are never loaded with user listings.
 */
class CredentialStore {
	public function __construct(
		private readonly IDBConnection $connection,
	) {
	}

	public function getPasswordHash(string $entryId): ?string {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('password')
			->from('user_directory')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($entryId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$hash = (string)$result->fetchOne();
		$result->closeCursor();
		return $hash === '' ? null : $hash;
	}

	public function setPasswordHash(string $entryId, ?string $hash): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->update('user_directory')
			->set('password', $qb->createNamedParameter($hash))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($entryId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}

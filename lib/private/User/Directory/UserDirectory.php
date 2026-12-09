<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\User\Directory;

use NCU\User\Directory\AccountStatus;
use NCU\User\Directory\AlreadyAssignedException;
use NCU\User\Directory\IDirectoryEntry;
use NCU\User\Directory\IUserDirectory;
use OCP\Cache\CappedMemoryCache;
use OCP\Config\IUserConfig;
use OCP\DB\Exception;
use Override;

class UserDirectory implements IUserDirectory {
	/** @var CappedMemoryCache<DirectoryEntry|false> entries by uid */
	private CappedMemoryCache $byUid;

	/** @var CappedMemoryCache<DirectoryEntry|false> entries by lowercased identifier */
	private CappedMemoryCache $byIdentifier;

	/** @var CappedMemoryCache<DirectoryEntry|false> entries by backend and external id */
	private CappedMemoryCache $byExternalId;

	public function __construct(
		private readonly DirectoryEntryRepository $repository,
		private readonly IUserConfig $userConfig,
	) {
		$this->byUid = new CappedMemoryCache();
		$this->byIdentifier = new CappedMemoryCache();
		$this->byExternalId = new CappedMemoryCache();
	}

	#[Override]
	public function getByLegacyUid(string $legacyUid): ?DirectoryEntry {
		if ($legacyUid === '') {
			return null;
		}

		if (!$this->byUid->hasKey($legacyUid)) {
			$this->byUid[$legacyUid] = $this->repository->findByUid($legacyUid) ?? false;
		}
		return $this->byUid[$legacyUid] ?: null;
	}

	#[Override]
	public function getByIdentifier(string $identifier): ?DirectoryEntry {
		if ($identifier === '') {
			return null;
		}

		$key = mb_strtolower($identifier);
		if (!$this->byIdentifier->hasKey($key)) {
			$this->byIdentifier[$key] = $this->repository->findByIdentifier($identifier) ?? false;
		}
		return $this->byIdentifier[$key] ?: null;
	}

	#[Override]
	public function getByExternalId(string $backendId, string $externalId): ?DirectoryEntry {
		$key = $this->externalIdKey($backendId, $externalId);
		if (!$this->byExternalId->hasKey($key)) {
			$this->byExternalId[$key] = $this->repository->findByExternalId($backendId, $externalId) ?? false;
		}
		return $this->byExternalId[$key] ?: null;
	}

	#[Override]
	public function getByExternalIds(string $backendId, array $externalIds): array {
		$entries = [];
		$missing = [];
		foreach (array_unique($externalIds) as $externalId) {
			$key = $this->externalIdKey($backendId, $externalId);
			if (!$this->byExternalId->hasKey($key)) {
				$missing[] = $externalId;
			} elseif ($this->byExternalId[$key] instanceof DirectoryEntry) {
				$entries[$externalId] = $this->byExternalId[$key];
			}
		}

		foreach ($this->repository->findByExternalIds($backendId, $missing) as $entry) {
			$entries[$entry->externalId] = $entry;
			$this->cache($entry);
		}
		return $entries;
	}

	#[Override]
	public function getByExternalRef(string $backendId, string $externalRef): ?DirectoryEntry {
		if ($externalRef === '') {
			return null;
		}

		$entry = $this->repository->findByExternalRefHash($this->hashExternalRef($backendId, $externalRef));
		if (!$entry instanceof DirectoryEntry || $entry->backend !== $backendId || $entry->externalRef !== $externalRef) {
			return null;
		}
		return $entry;
	}

	#[Override]
	public function getByExternalRefs(string $backendId, array $externalRefs): array {
		$hashes = [];
		foreach ($externalRefs as $externalRef) {
			if ($externalRef !== '') {
				$hashes[] = $this->hashExternalRef($backendId, $externalRef);
			}
		}

		$entries = [];
		foreach ($this->repository->findByExternalRefHashes(array_values(array_unique($hashes))) as $entry) {
			if ($entry->backend === $backendId && $entry->externalRef !== null) {
				$entries[$entry->externalRef] = $entry;
			}
		}
		return $entries;
	}

	#[Override]
	public function getByEmail(string $backendId, string $email): array {
		if (trim($email) === '') {
			return [];
		}
		return $this->repository->findByEmail($backendId, $email);
	}

	#[Override]
	public function assign(string $backendId, string $externalId, string $legacyUid, ?string $displayName = null, ?string $identifier = null, ?string $externalRef = null, ?string $home = null): DirectoryEntry {
		$identifier ??= $legacyUid;
		$this->assertAvailable($legacyUid, null);
		if (mb_strtolower($identifier) !== mb_strtolower($legacyUid)) {
			$this->assertAvailable($identifier, null);
		}
		if ($this->getByExternalId($backendId, $externalId) instanceof DirectoryEntry) {
			throw new AlreadyAssignedException('External id ' . $externalId . ' of backend ' . $backendId . ' is already assigned');
		}
		$externalRef = $externalRef === '' ? null : $externalRef;
		if ($externalRef !== null && $this->getByExternalRef($backendId, $externalRef) instanceof DirectoryEntry) {
			throw new AlreadyAssignedException('External reference ' . $externalRef . ' of backend ' . $backendId . ' is already assigned');
		}

		$entry = new DirectoryEntry();
		$entry->uid = $legacyUid;
		$entry->uidLower = mb_strtolower($legacyUid);
		$entry->identifier = $identifier;
		$entry->identifierLower = mb_strtolower($identifier);
		$entry->backend = $backendId;
		$entry->externalId = $externalId;
		$entry->externalRef = $externalRef;
		$entry->externalRefHash = $externalRef === null ? null : $this->hashExternalRef($backendId, $externalRef);
		$entry->displayName = $displayName;
		$entry->home = $home === '' ? null : $home;

		try {
			$this->repository->insert($entry);
		} catch (Exception $exception) {
			if ($exception->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new AlreadyAssignedException('User id ' . $legacyUid . ' or identifier ' . $identifier . ' is already assigned', 0, $exception);
			}
			throw $exception;
		}

		$email = $this->userConfig->getValueString($legacyUid, 'settings', 'email');
		if ($email !== '') {
			$this->repository->updateEmail($legacyUid, $email);
		}
		if (!$this->userConfig->getValueBool($legacyUid, 'core', 'enabled', true)) {
			$this->repository->updateStatus($legacyUid, AccountStatus::Disabled);
		}
		$this->byUid->clear();
		$this->cache($entry);
		return $entry;
	}

	#[Override]
	public function setExternalId(IDirectoryEntry $entry, string $externalId): DirectoryEntry {
		$entry = $this->getOwnEntry($entry);
		$existing = $this->getByExternalId($entry->backend, $externalId);
		if ($existing instanceof DirectoryEntry && $existing->getId() !== $entry->getId()) {
			throw new AlreadyAssignedException('External id ' . $externalId . ' of backend ' . $entry->backend . ' is already assigned');
		}

		$previousKey = $this->externalIdKey($entry->backend, $entry->externalId);
		$entry->externalId = $externalId;
		try {
			$this->repository->update($entry);
		} catch (Exception $exception) {
			if ($exception->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new AlreadyAssignedException('External id ' . $externalId . ' of backend ' . $entry->backend . ' is already assigned', 0, $exception);
			}
			throw $exception;
		}

		$this->byExternalId->remove($previousKey);
		$this->cache($entry);
		return $entry;
	}

	#[Override]
	public function reassign(IDirectoryEntry $entry, string $backendId, string $externalId, ?string $externalRef = null): DirectoryEntry {
		$entry = $this->getOwnEntry($entry);
		$existing = $this->getByExternalId($backendId, $externalId);
		if ($existing instanceof DirectoryEntry && $existing->getId() !== $entry->getId()) {
			throw new AlreadyAssignedException('External id ' . $externalId . ' of backend ' . $backendId . ' is already assigned');
		}
		$externalRef = $externalRef === '' ? null : $externalRef;
		if ($externalRef !== null) {
			$existing = $this->getByExternalRef($backendId, $externalRef);
			if ($existing instanceof DirectoryEntry && $existing->getId() !== $entry->getId()) {
				throw new AlreadyAssignedException('External reference ' . $externalRef . ' of backend ' . $backendId . ' is already assigned');
			}
		}

		$previousKey = $this->externalIdKey($entry->backend, $entry->externalId);
		$entry->backend = $backendId;
		$entry->externalId = $externalId;
		$entry->externalRef = $externalRef;
		$entry->externalRefHash = $externalRef === null ? null : $this->hashExternalRef($backendId, $externalRef);
		try {
			$this->repository->update($entry);
		} catch (Exception $exception) {
			if ($exception->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new AlreadyAssignedException('External id ' . $externalId . ' or reference of backend ' . $backendId . ' is already assigned', 0, $exception);
			}
			throw $exception;
		}

		$this->byExternalId->remove($previousKey);
		$this->cache($entry);
		return $entry;
	}

	#[Override]
	public function setIdentifier(IDirectoryEntry $entry, string $identifier): DirectoryEntry {
		$entry = $this->getOwnEntry($entry);
		if ($identifier === '') {
			throw new \InvalidArgumentException('The identifier must not be empty');
		}
		$this->assertAvailable($identifier, $entry);

		$this->byIdentifier->remove($entry->identifierLower);
		$entry->identifier = $identifier;
		$entry->identifierLower = mb_strtolower($identifier);
		try {
			$this->repository->update($entry);
		} catch (Exception $exception) {
			if ($exception->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new AlreadyAssignedException('Identifier ' . $identifier . ' is already assigned', 0, $exception);
			}
			throw $exception;
		}

		$this->cache($entry);
		return $entry;
	}

	#[Override]
	public function setExternalRef(IDirectoryEntry $entry, ?string $externalRef): DirectoryEntry {
		$entry = $this->getOwnEntry($entry);
		$externalRef = $externalRef === '' ? null : $externalRef;
		if ($externalRef !== null) {
			$existing = $this->getByExternalRef($entry->backend, $externalRef);
			if ($existing instanceof DirectoryEntry && $existing->getId() !== $entry->getId()) {
				throw new AlreadyAssignedException('External reference ' . $externalRef . ' of backend ' . $entry->backend . ' is already assigned');
			}
		}

		$entry->externalRef = $externalRef;
		$entry->externalRefHash = $externalRef === null ? null : $this->hashExternalRef($entry->backend, $externalRef);
		try {
			$this->repository->update($entry);
		} catch (Exception $exception) {
			if ($exception->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new AlreadyAssignedException('External reference ' . ($externalRef ?? '') . ' of backend ' . $entry->backend . ' is already assigned', 0, $exception);
			}
			throw $exception;
		}

		$this->cache($entry);
		return $entry;
	}

	#[Override]
	public function setDisplayName(IDirectoryEntry $entry, ?string $displayName): DirectoryEntry {
		$entry = $this->getOwnEntry($entry);
		$entry->displayName = $displayName;

		$this->repository->update($entry);
		$this->cache($entry);
		return $entry;
	}

	#[Override]
	public function setHome(IDirectoryEntry $entry, ?string $home): DirectoryEntry {
		$entry = $this->getOwnEntry($entry);
		$entry->home = $home === '' ? null : $home;

		$this->repository->update($entry);
		$this->cache($entry);
		return $entry;
	}

	#[Override]
	public function unassign(IDirectoryEntry $entry): void {
		$entry = $this->getOwnEntry($entry);
		$this->repository->delete($entry);
		$this->byUid->clear();
		$this->byIdentifier->remove($entry->identifierLower);
		$this->byExternalId->remove($this->externalIdKey($entry->backend, $entry->externalId));
	}

	#[Override]
	public function unassignAll(string $backendId): int {
		$count = $this->repository->deleteByBackend($backendId);
		$this->byUid->clear();
		$this->byIdentifier->clear();
		$this->byExternalId->clear();
		return $count;
	}

	#[Override]
	public function getByBackend(string $backendId, ?int $limit = null, ?int $offset = null, ?string $externalIdPrefix = null): array {
		return $this->repository->findByBackend($backendId, $limit, $offset, $externalIdPrefix);
	}

	#[Override]
	public function search(string $backendId, string $pattern, ?int $limit = null, ?int $offset = null, bool $matchEmail = true): array {
		return $this->repository->search($backendId, $pattern, $limit, $offset, $matchEmail);
	}

	#[Override]
	public function searchKnownUsers(string $backendId, string $searcher, string $pattern, ?int $limit = null, ?int $offset = null): array {
		return $this->repository->searchKnownUsers($backendId, $searcher, $pattern, $limit, $offset);
	}

	#[Override]
	public function count(string $backendId, ?string $externalIdPrefix = null): int {
		return $this->repository->countByBackend($backendId, $externalIdPrefix);
	}

	/**
	 * Uids and identifiers share one namespace, so a user can never log in as,
	 * or be mistaken for, another user
	 *
	 * @throws AlreadyAssignedException
	 */
	private function assertAvailable(string $value, ?DirectoryEntry $owner): void {
		foreach ($this->repository->findByUidOrIdentifier($value) as $existing) {
			if (!$owner instanceof DirectoryEntry || $existing->getId() !== $owner->getId()) {
				throw new AlreadyAssignedException($value . ' is already assigned to another user');
			}
		}
	}

	/**
	 * External references are unique per backend, so the backend is part of the hash
	 */
	private function hashExternalRef(string $backendId, string $externalRef): string {
		return hash('sha256', $backendId . "\0" . $externalRef);
	}

	private function cache(DirectoryEntry $entry): void {
		$this->byUid[$entry->uid] = $entry;
		$this->byIdentifier[$entry->identifierLower] = $entry;
		$this->byExternalId[$this->externalIdKey($entry->backend, $entry->externalId)] = $entry;
	}

	private function externalIdKey(string $backendId, string $externalId): string {
		return $backendId . "\0" . $externalId;
	}

	private function getOwnEntry(IDirectoryEntry $entry): DirectoryEntry {
		if (!$entry instanceof DirectoryEntry) {
			throw new \InvalidArgumentException('Entry was not provided by the user directory');
		}
		return $entry;
	}
}

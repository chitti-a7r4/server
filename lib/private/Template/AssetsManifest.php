<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Template;

use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;

/**
 * Reads an assets-manifest.json and resolves the static import closure of an
 * entry script.
 *
 * The manifest is a bundler-independent contract: each record is keyed by its
 * source path (entries) or chunk key (chunks) and has a `file` (output path
 * relative to the build outDir), optionally `isEntry`, `imports` (record keys
 * of statically imported chunks) and `css` (output stylesheets).
 * All other fields are ignored.
 *
 * Resolved closures are cached per entry in the local cache, keyed by manifest
 * path, mtime, size and server version, so rebuilds and upgrades bust the cache.
 */
class AssetsManifest {
	protected ICache $cache;

	/** @var array<string, array<string, array>|null> manifest memoized per request, keyed by path */
	protected array $manifests = [];

	public function __construct(
		ICacheFactory $cacheFactory,
		protected IConfig $config,
	) {
		$this->cache = $cacheFactory->createLocal('assets-manifest_');
	}

	/**
	 * Resolve the closure of an entry.
	 *
	 * Manifest records are keyed by their source path (entries) or chunk key
	 * (chunks), while `imports` values reference those keys — not the `file`
	 * output names. Traversal therefore goes by key, and results are reported
	 * as output files.
	 *
	 * @param string $manifestPath absolute path of assets-manifest.json
	 * @param string $entryFile entry output file, e.g. 'files-main.mjs'
	 * @return null|array{preloads: string[], css: string[]} output files; null when the manifest or entry is missing
	 */
	public function resolveEntry(string $manifestPath, string $entryFile): ?array {
		$versionKey = $this->versionKey($manifestPath);
		if ($versionKey === null) {
			return null;
		}
		$cacheKey = $versionKey !== '' ? $versionKey . $entryFile : null;
		if ($cacheKey !== null) {
			$cached = $this->cache->get($cacheKey);
			if (is_array($cached)) {
				return $cached;
			}
		}

		$manifest = $this->loadManifest($manifestPath);
		if ($manifest === null) {
			return null;
		}

		// index JS records by key and map output file back to key
		$byKey = [];
		$fileToKey = [];
		foreach ($manifest as $key => $record) {
			if (isset($record['file']) && is_string($record['file']) && preg_match('/\.m?js$/', $record['file'])) {
				$byKey[$key] = $record;
				$fileToKey[$record['file']] = $key;
			}
		}

		if (!isset($fileToKey[$entryFile])) {
			return null;
		}
		$entryKey = $fileToKey[$entryFile];

		// Full static import closure over record keys, cycle-safe
		$closure = [];
		$visited = [];
		$queue = [$entryKey];
		while ($queue !== []) {
			$key = array_shift($queue);
			if (isset($visited[$key])) {
				continue;
			}
			$visited[$key] = true;
			$closure[] = $key;
			foreach ($byKey[$key]['imports'] ?? [] as $import) {
				if (is_string($import) && isset($byKey[$import]) && !isset($visited[$import])) {
					$queue[] = $import;
				}
			}
		}

		// CSS of the whole closure, deduplicated, imports first then own (Vite guide order)
		$css = [];
		foreach (array_slice($closure, 1) as $key) {
			foreach ($byKey[$key]['css'] ?? [] as $cssFile) {
				if (is_string($cssFile)) {
					$css[$cssFile] = $cssFile;
				}
			}
		}
		foreach ($byKey[$entryKey]['css'] ?? [] as $cssFile) {
			if (is_string($cssFile)) {
				$css[$cssFile] = $cssFile;
			}
		}

		// Preload only the entry itself: Rollup hoists transitive imports into the
		// entry's direct imports list, so including them would preload the whole
		// closure (~130 tags), which starves LCP resources of bandwidth. Chromium
		// fetches a preloaded module's own static imports automatically.
		$preloads = [$entryFile];

		$result = [
			'preloads' => $preloads,
			'css' => array_values($css),
		];

		if ($cacheKey !== null) {
			$this->cache->set($cacheKey, $result, 86400);
		}

		return $result;
	}

	/**
	 * All entry output files of a manifest, used to detect that a dist entry
	 * (and its generated entry-point css) is covered by the manifest.
	 *
	 * @return array<string, true> entry file => true, relative to the outDir
	 */
	public function getEntryFiles(string $manifestPath): array {
		$versionKey = $this->versionKey($manifestPath);
		if ($versionKey === null) {
			return [];
		}
		$cacheKey = $versionKey !== '' ? $versionKey . '__entries__' : null;
		if ($cacheKey !== null) {
			$cached = $this->cache->get($cacheKey);
			if (is_array($cached)) {
				return $cached;
			}
		}

		$manifest = $this->loadManifest($manifestPath);
		$entries = [];
		foreach ($manifest ?? [] as $record) {
			if (!empty($record['isEntry']) && isset($record['file']) && is_string($record['file'])) {
				$entries[$record['file']] = true;
			}
		}

		if ($cacheKey !== null) {
			$this->cache->set($cacheKey, $entries, 86400);
		}
		return $entries;
	}

	/**
	 * Cache key prefix identifying the current manifest version: null when the
	 * manifest does not exist, empty string when caching is disabled (debug).
	 * mtime and size identify rebuilds (mtime alone collides on same-second
	 * rebuilds), the server version busts the cache on upgrades.
	 */
	private function versionKey(string $manifestPath): ?string {
		$mtime = @filemtime($manifestPath);
		$size = @filesize($manifestPath);
		if ($mtime === false || $size === false) {
			return null;
		}
		if ($this->config->getSystemValueBool('debug', false)) {
			return '';
		}
		return $manifestPath . ':' . $mtime . ':' . $size . ':' . $this->config->getSystemValueString('version', '') . ':';
	}

	/**
	 * Load and memoize a manifest; null when missing or corrupt.
	 *
	 * @return array<string, array<string, mixed>>|null
	 */
	protected function loadManifest(string $manifestPath): ?array {
		if (array_key_exists($manifestPath, $this->manifests)) {
			return $this->manifests[$manifestPath];
		}
		$manifest = null;
		$raw = @file_get_contents($manifestPath);
		if (is_string($raw)) {
			$decoded = json_decode($raw, true);
			if (is_array($decoded)) {
				$manifest = $decoded;
			}
		}
		return $this->manifests[$manifestPath] = $manifest;
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Template;

use OC\Template\AssetsManifest;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use PHPUnit\Framework\MockObject\MockObject;

class AssetsManifestTest extends \Test\TestCase {
	private ICacheFactory&MockObject $cacheFactory;
	private IConfig&MockObject $config;
	private ICache&MockObject $cache;
	private AssetsManifest $assetsManifest;

	private string $fixtureDir;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->cache = $this->createMock(ICache::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->cacheFactory->method('createLocal')->willReturn($this->cache);
		$this->config = $this->createMock(IConfig::class);
		$this->config->method('getSystemValueBool')->willReturn(false);

		$this->assetsManifest = new AssetsManifest($this->cacheFactory, $this->config);
		$this->fixtureDir = \OC::$SERVERROOT . '/tests/lib/Template/data/assets-manifest';
	}

	private function manifestPath(string $file = 'manifest.json'): string {
		return $this->fixtureDir . '/' . $file;
	}

	public function testResolveEntryClosure(): void {
		$this->cache->method('get')->willReturn(null);

		$result = $this->assetsManifest->resolveEntry($this->manifestPath(), 'app-main.mjs');

		$this->assertNotNull($result);
		// only the entry itself is preloaded, not its import closure
		$this->assertSame(['app-main.mjs'], $result['preloads']);
		// css of the whole closure in output file names, imports first then own, deduplicated
		$this->assertSame(['shared.css', 'lazy.css', 'base.css', 'app-main.css'], $result['css']);
	}

	public function testResolveEntryWithoutImports(): void {
		$this->cache->method('get')->willReturn(null);

		$result = $this->assetsManifest->resolveEntry($this->manifestPath(), 'other-entry.mjs');

		$this->assertNotNull($result);
		$this->assertSame(['other-entry.mjs'], $result['preloads']);
		$this->assertSame(['other.css'], $result['css']);
	}

	public function testUnknownEntryReturnsNull(): void {
		$this->cache->method('get')->willReturn(null);

		$this->assertNull($this->assetsManifest->resolveEntry($this->manifestPath(), 'missing-main.mjs'));
	}

	public function testMissingManifestReturnsNull(): void {
		$this->assertNull($this->assetsManifest->resolveEntry($this->fixtureDir . '/nope.json', 'app-main.mjs'));
	}

	public function testCorruptManifestReturnsNull(): void {
		$this->assertNull($this->assetsManifest->resolveEntry($this->manifestPath('corrupt.json'), 'app-main.mjs'));
	}

	public function testNonJsRecordsAreIgnored(): void {
		$this->cache->method('get')->willReturn(null);

		// style.css is a record without isEntry/imports and must not break resolution
		$result = $this->assetsManifest->resolveEntry($this->manifestPath(), 'app-main.mjs');
		$this->assertNotNull($result);
		$this->assertNotContains('style.css', $result['css']);
	}

	public function testResultIsCachedPerEntryMtimeSizeAndVersion(): void {
		$this->config->method('getSystemValueString')->with('version', '')->willReturn('32.0.0.0');
		$path = $this->manifestPath();
		$key = $path . ':' . filemtime($path) . ':' . filesize($path) . ':32.0.0.0:app-main.mjs';
		$cached = ['preloads' => ['cached.mjs'], 'css' => []];

		$this->cache->expects($this->once())
			->method('get')
			->with($key)
			->willReturn($cached);

		$this->assertSame($cached, $this->assetsManifest->resolveEntry($path, 'app-main.mjs'));
	}

	public function testCacheIsSkippedInDebugMode(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->with('debug', false)->willReturn(true);
		$manifest = new AssetsManifest($this->cacheFactory, $config);

		$this->cache->expects($this->never())->method('get');
		$this->cache->expects($this->never())->method('set');

		$result = $manifest->resolveEntry($this->manifestPath(), 'app-main.mjs');
		$this->assertNotNull($result);
		$this->assertSame(['app-main.mjs'], $result['preloads']);
	}

	public function testGetEntryFiles(): void {
		$this->cache->method('get')->willReturn(null);

		$entries = $this->assetsManifest->getEntryFiles($this->manifestPath());

		$this->assertSame(['app-main.mjs' => true, 'other-entry.mjs' => true], $entries);
	}

	public function testGetEntryFilesMissingManifest(): void {
		$this->assertSame([], $this->assetsManifest->getEntryFiles($this->fixtureDir . '/nope.json'));
	}
}

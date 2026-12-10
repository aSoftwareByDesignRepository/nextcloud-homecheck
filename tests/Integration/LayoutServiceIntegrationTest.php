<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Docker integration: exercises LayoutService against real IConfig + navigation.
 */

namespace OCA\HomeCheck\Tests\Integration;

use OCA\HomeCheck\AppInfo\Application;
use OCA\HomeCheck\Service\AppOrderFlattener;
use OCA\HomeCheck\Service\LayoutMerger;
use OCA\HomeCheck\Service\LayoutService;
use OCA\HomeCheck\Service\LayoutValidator;
use OCA\HomeCheck\Service\LayoutWriteGuard;
use OCA\HomeCheck\Service\NavigationHrefGuard;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class LayoutServiceIntegrationTest extends TestCase
{
	private string $uid;

	protected function setUp(): void
	{
		/* Stub-mode guard: the standalone Doctrine/OCP stubs define \OC::$server
		   with a dummy container — require the real IServerContainer. */
		if (!isset(\OC::$server) || !(\OC::$server instanceof \OCP\IServerContainer)) {
			$this->markTestSkipped('Nextcloud runtime required (run via docker compose exec)');
		}
		$users = Server::get(IUserManager::class);
		$this->uid = 'hmk_it_' . substr(bin2hex(random_bytes(4)), 0, 8);
		$users->createUser($this->uid, 'Hmk9!' . bin2hex(random_bytes(12)));
	}

	protected function tearDown(): void
	{
		if (!isset($this->uid)) {
			return;
		}
		$config = Server::get(IConfig::class);
		$config->deleteUserValue($this->uid, Application::APP_ID, LayoutService::USER_LAYOUT_KEY);
		$config->deleteUserValue($this->uid, Application::APP_ID, LayoutService::USER_CTA_DISMISS_KEY);
		$config->deleteUserValue($this->uid, 'core', 'apporder');
		$config->deleteUserValue($this->uid, 'core', 'defaultapp');
		$users = Server::get(IUserManager::class);
		$user = $users->get($this->uid);
		if ($user !== null) {
			$user->delete();
		}
	}

	private function service(): LayoutService
	{
		return new LayoutService(
			Server::get(IConfig::class),
			Server::get(INavigationManager::class),
			new LayoutValidator(),
			new LayoutMerger(),
			new AppOrderFlattener(),
			new NavigationHrefGuard(Server::get(IURLGenerator::class)),
			new LayoutWriteGuard(Server::get(IDBConnection::class)),
			Server::get(LoggerInterface::class),
		);
	}

	public function testGetSaveAndApporderPersist(): void
	{
		$svc = $this->service();
		$got = $svc->getForUser($this->uid);
		$this->assertGreaterThanOrEqual(1, $got['layout']['revision']);
		$this->assertNotEmpty($got['entries']);

		$firstId = $got['entries'][0]['id'];
		$items = [['type' => 'app', 'id' => $firstId]];
		foreach (array_slice($got['entries'], 1) as $e) {
			$items[] = ['type' => 'app', 'id' => $e['id']];
		}
		// Reverse order
		$items = array_reverse($items);

		$saved = $svc->saveForUser($this->uid, [
			'version' => 1,
			'revision' => $got['layout']['revision'],
			'items' => $items,
		]);
		$this->assertTrue($saved['apporderSynced']);

		$config = Server::get(IConfig::class);
		$apporder = json_decode($config->getUserValue($this->uid, 'core', 'apporder', '[]'), true, 512, JSON_THROW_ON_ERROR);
		$this->assertIsArray($apporder);
		$this->assertNotEmpty($apporder);
		$lastItem = $items[count($items) - 1];
		$this->assertArrayHasKey($lastItem['id'], $apporder);
	}

	public function testUserIsolation(): void
	{
		$svc = $this->service();
		$a = $svc->getForUser($this->uid);
		$users = Server::get(IUserManager::class);
		$uid2 = $this->uid . '_b';
		$users->createUser($uid2, 'Hmk9!' . bin2hex(random_bytes(12)));
		try {
			$b = $svc->getForUser($uid2);
			$ids = array_map(static fn (array $e) => $e['id'], $a['entries']);
			if (count($ids) < 2) {
				/* Isolation still checked via distinct folder marker when nav is tiny. */
				$folderId = 'fld_iso' . substr(bin2hex(random_bytes(4)), 0, 8);
				$svc->saveForUser($this->uid, [
					'version' => 1,
					'revision' => $a['layout']['revision'],
					'items' => [
						['type' => 'folder', 'id' => $folderId, 'name' => 'IsoA', 'children' => $ids === [] ? [] : [$ids[0]]],
					],
				]);
				$a2 = $svc->getForUser($this->uid);
				$b2 = $svc->getForUser($uid2);
				$aHas = false;
				foreach ($a2['layout']['items'] as $it) {
					if (($it['type'] ?? '') === 'folder' && ($it['id'] ?? '') === $folderId) {
						$aHas = true;
					}
				}
				$bHas = false;
				foreach ($b2['layout']['items'] as $it) {
					if (($it['type'] ?? '') === 'folder' && ($it['id'] ?? '') === $folderId) {
						$bHas = true;
					}
				}
				$this->assertTrue($aHas, 'user A must keep their folder');
				$this->assertFalse($bHas, 'user B must not inherit user A folder');
				return;
			}
			$itemsA = array_map(static fn (string $id) => ['type' => 'app', 'id' => $id], $ids);
			$itemsB = array_reverse($itemsA);
			$svc->saveForUser($this->uid, [
				'version' => 1,
				'revision' => $a['layout']['revision'],
				'items' => $itemsA,
			]);
			$svc->saveForUser($uid2, [
				'version' => 1,
				'revision' => $b['layout']['revision'],
				'items' => $itemsB,
			]);
			$a2 = $svc->getForUser($this->uid);
			$b2 = $svc->getForUser($uid2);
			$this->assertSame($ids[0], $a2['layout']['items'][0]['id'] ?? null);
			$this->assertSame($ids[count($ids) - 1], $b2['layout']['items'][0]['id'] ?? null);
			$this->assertNotSame(
				$a2['layout']['items'][0]['id'] ?? null,
				$b2['layout']['items'][0]['id'] ?? null,
			);
		} finally {
			$config = Server::get(IConfig::class);
			$config->deleteUserValue($uid2, Application::APP_ID, LayoutService::USER_LAYOUT_KEY);
			$config->deleteUserValue($uid2, 'core', 'apporder');
			$u = $users->get($uid2);
			if ($u !== null) {
				$u->delete();
			}
		}
	}

	public function testConcurrentSaveSecondGetsConflict(): void
	{
		$svc = $this->service();
		$got = $svc->getForUser($this->uid);
		$rev = $got['layout']['revision'];
		$items = array_map(static fn (array $e) => ['type' => 'app', 'id' => $e['id']], $got['entries']);
		$svc->saveForUser($this->uid, [
			'version' => 1,
			'revision' => $rev,
			'items' => $items,
		]);
		$this->expectException(\OCA\HomeCheck\Exception\DomainException::class);
		$svc->saveForUser($this->uid, [
			'version' => 1,
			'revision' => $rev,
			'items' => array_reverse($items),
		]);
	}

	public function testResyncAppOrderPersistsWithoutBump(): void
	{
		$svc = $this->service();
		$got = $svc->getForUser($this->uid);
		$rev = $got['layout']['revision'];
		$result = $svc->resyncAppOrderForUser($this->uid);
		$this->assertTrue($result['apporderSynced']);
		$this->assertSame($rev, $result['layout']['revision']);
		$config = Server::get(IConfig::class);
		$apporder = json_decode($config->getUserValue($this->uid, 'core', 'apporder', '[]'), true, 512, JSON_THROW_ON_ERROR);
		$this->assertIsArray($apporder);
		$this->assertNotEmpty($apporder);
	}
}

<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 EMPREINTE
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\EmpreinteLive\Tests\Unit\Service;

use OCA\EmpreinteLive\Service\CalendarEventService;
use OCA\EmpreinteLive\Service\EmpreinteApiService;
use OCA\EmpreinteLive\Service\LiveCalendarSyncService;
use OCA\EmpreinteLive\Service\OAuthService;
use OCA\EmpreinteLive\Service\TokenService;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * L'etat du compte est tenu en double, comme dans Nextcloud : la base, et la copie
 * gardee en memoire par la requete, que seul forgetCache() rafraichit.
 */
class LiveCalendarSyncServiceTest extends TestCase {
	private const LIVES = [['id' => 1], ['id' => 2]];

	private EmpreinteApiService&MockObject $api;
	private CalendarEventService&MockObject $events;
	private ILockingProvider&MockObject $locks;
	private LoggerInterface&MockObject $logger;
	private LiveCalendarSyncService $sync;

	/** @var array{email:string, scoped:bool} */
	private array $db = ['email' => 'a@x', 'scoped' => true];
	/** @var array{email:string, scoped:bool} */
	private array $cache = ['email' => 'a@x', 'scoped' => true];
	/** @var list<string> */
	private array $steps = [];

	protected function setUp(): void {
		$this->api = $this->createMock(EmpreinteApiService::class);
		$this->events = $this->createMock(CalendarEventService::class);
		$this->locks = $this->createMock(ILockingProvider::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$oauth = $this->createMock(OAuthService::class);
		$oauth->method('getAccountEmail')->willReturnCallback(fn (): string => $this->cache['email']);
		$tokens = $this->createMock(TokenService::class);
		$tokens->method('hasScopedToken')->willReturnCallback(fn (): bool => $this->cache['scoped']);
		$tokens->method('hasToken')->willReturn(true);
		$tokens->method('forgetCache')->willReturnCallback(function (): void {
			$this->cache = $this->db;
		});
		$this->sync = new LiveCalendarSyncService($this->api, $this->events, $oauth, $tokens, $this->locks, $this->logger);
	}

	/** Trace l'ordre des etapes ; $duringLives et $duringBackfill simulent une autre requete. */
	private function trace(?callable $duringLives = null, ?callable $duringBackfill = null): void {
		$this->api->method('getMeetings')->willReturnCallback(function () use ($duringLives): array {
			$this->steps[] = 'lives';
			$duringLives !== null && $duringLives();
			return self::LIVES;
		});
		$this->locks->method('acquireLock')->willReturnCallback(function (): void {
			$this->steps[] = 'lock';
		});
		$this->locks->method('releaseLock')->willReturnCallback(function (): void {
			$this->steps[] = 'unlock';
		});
		$this->events->method('backfillMissingEvents')->willReturnCallback(function () use ($duringBackfill): int {
			$this->steps[] = 'backfill';
			$duringBackfill !== null && $duringBackfill();
			return 1;
		});
		$this->events->method('pruneForeignEvents')->willReturnCallback(function (string $u, array $keep): int {
			$this->steps[] = 'prune[' . implode(',', $keep) . ']';
			return 1;
		});
	}

	public function testLivesAreReadBeforeTheLock(): void {
		$this->trace();
		$this->sync->reconcile('u');
		$this->assertSame(['lives', 'lock', 'backfill', 'prune[1,2]', 'unlock'], $this->steps);
	}

	/** @dataProvider changesDuringLives */
	public function testNothingIsWrittenWhenTheAccountIsNoLongerTheSame(array $newState): void {
		$this->trace(duringLives: function () use ($newState): void {
			$this->db = $newState;
		});
		$this->sync->reconcile('u');
		$this->assertSame(['lives', 'lock', 'unlock'], $this->steps);
	}

	public static function changesDuringLives(): array {
		return [
			'deconnexion' => [['email' => 'a@x', 'scoped' => false]],
			'autre compte' => [['email' => 'b@x', 'scoped' => true]],
			'autre compte, consentement en attente' => [['email' => 'b@x', 'scoped' => false]],
		];
	}

	public function testDisconnectionDuringTheBackfillEmptiesTheCalendar(): void {
		$this->trace(duringBackfill: function (): void {
			$this->db['scoped'] = false;
		});
		$this->sync->reconcile('u');
		$this->assertSame(['lives', 'lock', 'backfill', 'prune[]', 'unlock'], $this->steps);
	}

	public function testAccountChangeDuringTheBackfillSkipsThePrune(): void {
		$this->trace(duringBackfill: function (): void {
			$this->db['email'] = 'b@x';
		});
		$this->sync->reconcile('u');
		$this->assertSame(['lives', 'lock', 'backfill', 'unlock'], $this->steps);
	}

	public function testApiFailureTakesNoLock(): void {
		$this->api->method('getMeetings')->willThrowException(new RuntimeException('boom'));
		$this->locks->expects($this->never())->method('acquireLock');
		$this->events->expects($this->never())->method('pruneForeignEvents');
		$this->sync->reconcile('u');
	}

	public function testClearAllRunsUnderTheLock(): void {
		$this->trace();
		$this->sync->clearAll('u');
		$this->assertSame(['lock', 'prune[]', 'unlock'], $this->steps);
	}

	/** @dataProvider methods */
	public function testLockIsReleasedAfterAnException(string $method): void {
		$this->api->method('getMeetings')->willReturn(self::LIVES);
		$this->events->method('backfillMissingEvents')->willThrowException(new RuntimeException('boom'));
		$this->events->method('pruneForeignEvents')->willThrowException(new RuntimeException('boom'));
		$this->locks->expects($this->once())->method('acquireLock')
			->with('empreintelive:sync:u', ILockingProvider::LOCK_EXCLUSIVE);
		$this->locks->expects($this->once())->method('releaseLock')
			->with('empreintelive:sync:u', ILockingProvider::LOCK_EXCLUSIVE);
		$this->logger->expects($this->once())->method('warning');
		$this->sync->$method('u');
	}

	/** @dataProvider methods */
	public function testBusyLockIsRetriedThenLogged(string $method): void {
		$this->api->method('getMeetings')->willReturn(self::LIVES);
		$this->locks->expects($this->exactly(5))->method('acquireLock')->willThrowException(new LockedException('x'));
		$this->locks->expects($this->never())->method('releaseLock');
		$this->events->expects($this->never())->method($this->anything());
		$this->logger->expects($this->once())->method('warning');
		$this->sync->$method('u');
	}

	public static function methods(): array {
		return ['reconcile' => ['reconcile'], 'clearAll' => ['clearAll']];
	}

	public function testLockFreedMeanwhileIsTaken(): void {
		$calls = 0;
		$this->locks->method('acquireLock')->willReturnCallback(function () use (&$calls): void {
			if (++$calls < 3) {
				throw new LockedException('x');
			}
		});
		$this->locks->expects($this->once())->method('releaseLock');
		$this->events->expects($this->once())->method('pruneForeignEvents')->with('u', []);
		$this->sync->clearAll('u');
	}

	public function testLockKeyFitsTheColumnForLongUserIds(): void {
		$keys = [];
		$this->locks->method('acquireLock')->willReturnCallback(function (string $key) use (&$keys): void {
			$keys[] = $key;
		});
		$this->sync->clearAll(str_repeat('a', 63) . '1');
		$this->sync->clearAll(str_repeat('a', 63) . '2');
		$this->assertLessThanOrEqual(64, strlen($keys[0]));
		$this->assertNotSame($keys[0], $keys[1]);
	}
}

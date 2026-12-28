<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 EMPREINTE
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\EmpreinteLive\Tests\Unit\Service;

use OCA\EmpreinteLive\Service\TokenService;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\Security\ICrypto;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

class TokenServiceTest extends TestCase {
	private IConfig&MockObject $config;
	private IUserConfig&MockObject $userConfig;
	private LoggerInterface&MockObject $logger;
	private TokenService $service;

	protected function setUp(): void {
		$this->config = $this->createMock(IConfig::class);
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		// Chiffrement factice mais reversible : « ENC: » + base64.
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn (string $v): string => 'ENC:' . base64_encode($v));
		$crypto->method('decrypt')->willReturnCallback(static function (string $v): string {
			if (!str_starts_with($v, 'ENC:')) {
				throw new RuntimeException('HMAC does not match: ' . $v);
			}
			return (string)base64_decode(substr($v, 4));
		});
		$this->service = new TokenService($this->config, $this->userConfig, $crypto, $this->logger);
	}

	private static function open(string $stored): mixed {
		return json_decode((string)base64_decode(substr($stored, 4)), true);
	}

	/** Preferences en memoire, partagees par la lecture et l'ecriture. */
	private function store(?string &$value): void {
		$this->config->method('getUserValue')->willReturnCallback(
			static function ($u, $a, $k, $default) use (&$value) {
				return $value ?? $default;
			}
		);
		$this->config->method('setUserValue')->willReturnCallback(
			static function ($u, $a, $k, $new) use (&$value): void {
				$value = $new;
			}
		);
	}

	public function testStoredTokenIsEncryptedAndReadBack(): void {
		$stored = null;
		$this->store($stored);

		$this->service->saveToken('alice', ['access_token' => 'SECRET-A', 'refresh_token' => 'SECRET-R']);

		$this->assertStringStartsWith('ENC:', $stored);
		$this->assertStringNotContainsString('SECRET', $stored);
		$this->assertSame('SECRET-A', $this->service->loadToken('alice')['access_token']);
		$this->assertSame('SECRET-R', $this->service->loadToken('alice')['refresh_token']);
	}

	public function testLegacyClearTokenStaysUsableAndIsEncryptedOnFirstRead(): void {
		$legacy = ['access_token' => 'A', 'refresh_token' => 'R', 'scope' => 'live:read', 'expires_at' => 123];
		$stored = json_encode($legacy);
		$this->store($stored);

		$this->assertTrue($this->service->hasScopedToken('alice'));

		$this->assertStringStartsWith('ENC:', $stored);
		$this->assertSame($legacy, $this->service->loadToken('alice'));
	}

	public function testLegacyTokenDeletedMeanwhileIsNotWrittenBack(): void {
		$stored = json_encode(['access_token' => 'A']);
		$this->store($stored);
		// Une autre requete a deconnecte l'utilisateur : la relecture en base le voit.
		$this->userConfig->expects($this->once())->method('clearCache')->with('alice')
			->willReturnCallback(static function () use (&$stored): void {
				$stored = null;
			});

		$this->service->loadToken('alice');

		$this->assertNull($stored);
	}

	public function testLegacyTokenStaysUsableWhenEncryptionFails(): void {
		$this->config->method('getUserValue')->willReturn(json_encode(['access_token' => 'A']));
		$this->config->method('setUserValue')->willThrowException(new RuntimeException('base en lecture seule'));
		$this->logger->expects($this->once())->method('warning');
		$this->assertSame('A', $this->service->loadToken('alice')['access_token']);
	}

	public function testUnreadableTokenMeansNotConnectedAndIsLoggedWithoutContent(): void {
		$this->config->method('getUserValue')->willReturn('abc|SECRET|def|3');
		$this->config->expects($this->never())->method('setUserValue');
		$this->logger->expects($this->exactly(2))->method('warning')->willReturnCallback(
			function (string $message, array $context): void {
				$this->assertStringNotContainsString('SECRET', $message . json_encode($context));
				$this->assertArrayNotHasKey('exception', $context);
			}
		);
		$this->assertNull($this->service->loadToken('alice'));
		$this->assertFalse($this->service->hasScopedToken('alice'));
	}

	public function testSaveTokenComputesExpiresAt(): void {
		$captured = null;
		$this->config->expects($this->once())
			->method('setUserValue')
			->with('alice', 'empreintelive', 'tokens', $this->callback(function ($json) use (&$captured) {
				$captured = self::open($json);
				return is_array($captured);
			}));

		$before = time();
		$this->service->saveToken('alice', [
			'access_token' => 'A',
			'refresh_token' => 'R',
			'token_type' => 'Bearer',
			'scope' => 'live:read',
			'expires_in' => 3600,
		]);

		$this->assertSame('A', $captured['access_token']);
		$this->assertSame('R', $captured['refresh_token']);
		$this->assertSame('Bearer', $captured['token_type']);
		$this->assertSame('live:read', $captured['scope']);
		$this->assertGreaterThanOrEqual($before + 3600, $captured['expires_at']);
		$this->assertLessThanOrEqual(time() + 3600, $captured['expires_at']);
	}

	public function testSaveTokenNullExpiresWhenNoExpiresIn(): void {
		$captured = null;
		$this->config->method('setUserValue')
			->willReturnCallback(function ($u, $a, $k, $v) use (&$captured): void {
				$captured = self::open($v);
			});

		$this->service->saveToken('alice', ['access_token' => 'A']);
		$this->assertNull($captured['expires_at']);
	}

	public function testLoadTokenReturnsNullWhenEmpty(): void {
		$this->config->method('getUserValue')->willReturn('');
		$this->assertNull($this->service->loadToken('alice'));
	}

	public function testLoadTokenDecodes(): void {
		$this->config->method('getUserValue')->willReturn(json_encode(['access_token' => 'A']));
		$this->assertSame('A', $this->service->loadToken('alice')['access_token']);
	}

	public function testLoadTokenReturnsNullOnInvalidJson(): void {
		$this->config->method('getUserValue')->willReturn('{not json');
		$this->assertNull($this->service->loadToken('alice'));
	}

	public function testHasTokenTrue(): void {
		$this->config->method('getUserValue')->willReturn(json_encode(['access_token' => 'A']));
		$this->assertTrue($this->service->hasToken('alice'));
	}

	public function testHasTokenFalseWhenNoAccessToken(): void {
		$this->config->method('getUserValue')->willReturn(json_encode(['refresh_token' => 'R']));
		$this->assertFalse($this->service->hasToken('alice'));
	}

	public function testIsExpiredNullNeverExpires(): void {
		$this->assertFalse($this->service->isExpired(['expires_at' => null]));
	}

	public function testIsExpiredInThePast(): void {
		$this->assertTrue($this->service->isExpired(['expires_at' => time() - 10]));
	}

	public function testIsExpiredWithinLeeway(): void {
		// Leeway = 30s : un token expirant dans 15s est considere expire.
		$this->assertTrue($this->service->isExpired(['expires_at' => time() + 15]));
	}

	public function testIsExpiredFarInFuture(): void {
		$this->assertFalse($this->service->isExpired(['expires_at' => time() + 3600]));
	}
}

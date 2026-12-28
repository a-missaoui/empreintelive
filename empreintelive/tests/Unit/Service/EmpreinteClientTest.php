<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 EMPREINTE
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\EmpreinteLive\Tests\Unit\Service;

use OCA\EmpreinteLive\Service\EmpreinteClient;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

class EmpreinteClientTest extends TestCase {
	/** L'exception du client HTTP porte les en-tetes : ni elle ni sa trace ne ressortent. */
	public function testNetworkFailureNeverExposesTheToken(): void {
		$original = new RuntimeException('cURL error 28');
		$http = $this->createMock(IClient::class);
		$http->method('post')->willThrowException($original);
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($http);
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnArgument(2);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->willReturnCallback(
			function (string $message, array $context): void {
				$this->assertArrayNotHasKey('exception', $context);
				$this->assertStringContainsString('cURL error 28', $context['error']);
				$this->assertStringNotContainsString('SECRET', (string)json_encode($context));
			}
		);

		try {
			(new EmpreinteClient($clients, $config, $logger))
				->request('/oauth/revoke', 'POST', ['token' => 'SECRET'], ['Authorization' => 'Bearer SECRET']);
			$this->fail('une exception est attendue');
		} catch (RuntimeException $e) {
			$this->assertSame('cURL error 28', $e->getMessage());
			$this->assertNotSame($original, $e);
			$this->assertNull($e->getPrevious());
		}
	}
}

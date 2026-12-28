<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 EMPREINTE
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\EmpreinteLive\Tests\Unit\Service;

use OCA\EmpreinteLive\Exception\NotConnectedException;
use OCA\EmpreinteLive\Service\EmpreinteApiService;
use OCA\EmpreinteLive\Service\EmpreinteClient;
use OCA\EmpreinteLive\Service\OAuthService;
use OCP\Collaboration\Reference\IReferenceManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class EmpreinteApiServiceTest extends TestCase {
	private EmpreinteClient&MockObject $client;
	private OAuthService&MockObject $oauth;
	private IReferenceManager&MockObject $references;
	private EmpreinteApiService $api;

	protected function setUp(): void {
		$this->client = $this->createPartialMock(EmpreinteClient::class, ['request']);
		$this->oauth = $this->createMock(OAuthService::class);
		$this->oauth->method('getAuthorizationHeader')->willReturn('Bearer tok');
		$this->references = $this->createMock(IReferenceManager::class);
		$this->api = new EmpreinteApiService($this->client, $this->oauth, $this->references);
	}

	public function testCreateLiveNormalizesResponseAndMapsPayload(): void {
		$captured = null;
		$this->client->method('request')->willReturnCallback(
			function (string $path, string $method, $body, array $headers) use (&$captured): array {
				$captured = ['path' => $path, 'method' => $method, 'body' => $body];
				return [
					'status' => 201,
					'body' => ['data' => ['id' => 42, 'admin_url' => 'A'], 'liveUrl' => 'https://join/42'],
					'location' => null,
				];
			}
		);

		$res = $this->api->createLive('u', ['title' => 'T', 'startTime' => '2026-01-01T10:00:00Z']);

		// Reponse aplatie
		$this->assertSame(42, $res['id']);
		$this->assertSame('https://join/42', $res['url']);
		$this->assertSame('A', $res['admin_url']);

		// Mapping du payload metier -> champs API
		$this->assertSame('/lives', $captured['path']);
		$this->assertSame('POST', $captured['method']);
		$this->assertSame('T', $captured['body']['title']);
		$this->assertSame('2026-01-01T10:00:00Z', $captured['body']['dateStartDiffusion']);
		// endTime absent -> une heure apres le debut
		$this->assertSame('2026-01-01T11:00:00+00:00', $captured['body']['dateEndDiffusion']);
	}

	/** L'API refuse une description vide, a la creation comme a la mise a jour. */
	public function testEmptyDescriptionIsReplacedByTheTitle(): void {
		$sent = [];
		$this->client->method('request')->willReturnCallback(
			function (string $path, string $method, $body) use (&$sent): array {
				$sent[] = $body['description'];
				return ['status' => 200, 'body' => ['data' => ['id' => 42]], 'location' => null];
			}
		);

		$this->api->createLive('u', ['title' => 'T', 'description' => '']);
		$this->api->updateLive('u', '42', ['title' => 'T', 'description' => "  \n"]);
		$this->api->updateLive('u', '42', ['title' => 'T', 'description' => 'Ordre du jour']);

		$this->assertSame(['T', 'T', 'Ordre du jour'], $sent);
	}

	public function testDeleteLiveSucceedsOn2xx(): void {
		$this->client->method('request')->willReturn(['status' => 204, 'body' => null, 'location' => null]);
		$this->references->expects($this->once())->method('invalidateCache')->with('42');
		$this->api->deleteLive('u', '42');
	}

	public function testDeleteLiveThrowsWithApiMessage(): void {
		$this->client->method('request')->willReturn(['status' => 500, 'body' => ['message' => 'boom'], 'location' => null]);
		$this->references->expects($this->never())->method('invalidateCache');
		$this->expectExceptionMessage('boom');
		$this->api->deleteLive('u', '42');
	}

	public function testUpdateLiveInvalidatesMeetingCards(): void {
		$this->client->method('request')->willReturn(['status' => 200, 'body' => ['data' => ['id' => 42]], 'location' => null]);
		$this->references->expects($this->once())->method('invalidateCache')->with('42');
		$this->api->updateLive('u', '42', ['title' => 'T']);
	}

	public function testFailedUpdateKeepsMeetingCards(): void {
		$this->client->method('request')->willReturn(['status' => 500, 'body' => ['message' => 'boom'], 'location' => null]);
		$this->references->expects($this->never())->method('invalidateCache');
		$this->expectExceptionMessage('boom');
		$this->api->updateLive('u', '42', ['title' => 'T']);
	}

	public function testAuthedRetriesAfterRefreshOn401(): void {
		$calls = 0;
		$this->client->method('request')->willReturnCallback(
			function () use (&$calls): array {
				$calls++;
				if ($calls === 1) {
					return ['status' => 401, 'body' => null, 'location' => null];
				}
				return ['status' => 200, 'body' => ['data' => ['id' => 7], 'liveUrl' => null], 'location' => null];
			}
		);
		$this->oauth->expects($this->once())->method('refresh')->with('u');

		$res = $this->api->getLive('u', '7');
		$this->assertSame(7, $res['id']);
		$this->assertSame(2, $calls);
	}

	/**
	 * Compte supprime cote EMPREINTE : le middleware repond 401 avec le detail
	 * dans error_description. Ce detail doit remonter (et non le code
	 * « invalid_token »), et le token inutilisable doit etre oublie.
	 */
	public function testCreateLiveThrowsNotConnectedWhenApiStillRejectsTokenAfterRefresh(): void {
		$this->client->method('request')->willReturn([
			'status' => 401,
			'body' => ['error' => 'invalid_token', 'error_description' => 'User not found'],
			'location' => null,
		]);
		$this->oauth->expects($this->once())->method('refresh')->with('u');
		$this->oauth->expects($this->once())->method('logout')->with('u');

		$this->expectException(NotConnectedException::class);
		$this->expectExceptionMessage('User not found');
		$this->api->createLive('u', ['title' => 'T']);
	}

	public function testApiReasonIsKeptWhenRefreshAlsoFails(): void {
		$this->client->method('request')->willReturn([
			'status' => 401,
			'body' => ['error' => 'invalid_token', 'error_description' => 'User not found'],
			'location' => null,
		]);
		$this->oauth->method('refresh')->willThrowException(new NotConnectedException('Echec du rafraichissement'));

		$this->expectException(NotConnectedException::class);
		$this->expectExceptionMessage('User not found');
		$this->api->createLive('u', ['title' => 'T']);
	}

	public function testMissingScopeIsTreatedAsNotConnected(): void {
		$this->client->method('request')->willReturn([
			'status' => 403,
			'body' => ['error' => 'insufficient_scope', 'error_description' => 'Missing required scope: live:write'],
			'location' => null,
		]);
		$this->oauth->expects($this->never())->method('refresh');
		$this->oauth->expects($this->once())->method('logout')->with('u');

		$this->expectException(NotConnectedException::class);
		$this->expectExceptionMessage('Missing required scope: live:write');
		$this->api->createLive('u', ['title' => 'T']);
	}

	public function testErrorDescriptionIsPreferredOverErrorCode(): void {
		$this->client->method('request')->willReturn([
			'status' => 404,
			'body' => ['error' => 'invalid_request', 'error_description' => 'user not found'],
			'location' => null,
		]);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('user not found');
		$this->api->deleteLive('u', '42');
	}

	/**
	 * Une heure sans fin utilisable, a la creation comme a la mise a jour ; une fin
	 * valide part telle quelle.
	 *
	 * @dataProvider endTimes
	 */
	public function testEndTimeSentToTheApi(?string $start, ?string $end, ?string $expected): void {
		$sent = [];
		$this->client->method('request')->willReturnCallback(
			function (string $path, string $method, $body) use (&$sent): array {
				$sent[] = $body['dateEndDiffusion'];
				return ['status' => 200, 'body' => ['data' => ['id' => 42]], 'location' => null];
			}
		);
		$data = ['title' => 'T', 'startTime' => $start, 'endTime' => $end];

		$this->api->createLive('u', $data);
		$this->api->updateLive('u', '42', $data);

		$this->assertSame([$expected, $expected], $sent);
	}

	public static function endTimes(): array {
		return [
			'absente' => ['2026-01-01T10:00:00Z', null, '2026-01-01T11:00:00+00:00'],
			'vide' => ['2026-01-01T10:00:00Z', '', '2026-01-01T11:00:00+00:00'],
			'egale au debut' => ['2026-01-01T10:00:00Z', '2026-01-01T10:00:00Z', '2026-01-01T11:00:00+00:00'],
			'egale, autre fuseau' => ['2026-01-01T10:00:00Z', '2026-01-01T12:00:00+02:00', '2026-01-01T11:00:00+00:00'],
			'avant le debut' => ['2026-01-01T10:00:00Z', '2026-01-01T09:00:00Z', '2026-01-01T11:00:00+00:00'],
			'fuseau du debut conserve' => ['2026-01-01T10:00:00+02:00', null, '2026-01-01T11:00:00+02:00'],
			'valide' => ['2026-01-01T10:00:00Z', '2026-01-01T10:30:00Z', '2026-01-01T10:30:00Z'],
			'debut absent' => [null, null, null],
		];
	}
}

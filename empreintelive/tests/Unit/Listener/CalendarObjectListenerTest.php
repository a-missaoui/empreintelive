<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 EMPREINTE
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\EmpreinteLive\Tests\Unit\Listener;

use OCA\EmpreinteLive\Listener\CalendarObjectListener;
use OCA\EmpreinteLive\Service\EmpreinteApiService;
use OCA\EmpreinteLive\Service\SyncGuard;
use OCP\Calendar\Events\CalendarObjectDeletedEvent;
use OCP\Calendar\Events\CalendarObjectMovedToTrashEvent;
use OCP\Calendar\Events\CalendarObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

class CalendarObjectListenerTest extends TestCase {
	private EmpreinteApiService&MockObject $api;
	private SyncGuard $guard;
	private LoggerInterface&MockObject $logger;
	/** Utilisateur de la session ; null : aucune session. */
	private ?string $actor = 'u';
	private CalendarObjectListener $listener;

	protected function setUp(): void {
		$this->api = $this->createMock(EmpreinteApiService::class);
		$this->guard = new SyncGuard();
		$this->logger = $this->createMock(LoggerInterface::class);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(function (): ?IUser {
			if ($this->actor === null) {
				return null;
			}
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($this->actor);
			return $user;
		});
		$this->listener = new CalendarObjectListener($this->api, $this->guard, $session, $this->logger);
	}

	/** ICS d'un evenement EMPREINTE resolvant le liveId 274. */
	private function empreinteEvent(): CalendarObjectDeletedEvent {
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:x\r\nLOCATION:https://meet.empreinte.live/274\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		return new CalendarObjectDeletedEvent(1, ['principaluri' => 'principals/users/u'], [], ['calendardata' => $ics]);
	}

	public function testHandleIgnoresUnrelatedEvents(): void {
		$this->api->expects($this->never())->method('deleteLive');
		$this->listener->handle(new Event());
	}

	public function testDeletionDeletesLiveWhenNotSuppressed(): void {
		$this->api->expects($this->once())->method('deleteLive')->with('u', '274');
		$this->listener->handle($this->empreinteEvent());
	}

	public function testDeletionSkippedWhenGuardSuppressed(): void {
		// Prune initie par l'app : le garde est actif -> on ne touche PAS au Live.
		$this->guard->suppress();
		$this->api->expects($this->never())->method('deleteLive');
		$this->listener->handle($this->empreinteEvent());
	}

	public function testExtractUserIdFromPrincipal(): void {
		$m = new ReflectionMethod(CalendarObjectListener::class, 'extractUserId');
		$m->setAccessible(true);
		$this->assertSame('admin', $m->invoke($this->listener, ['principaluri' => 'principals/users/admin']));
		$this->assertNull($m->invoke($this->listener, ['principaluri' => 'principals/system/foo']));
		$this->assertNull($m->invoke($this->listener, []));
	}

	/** @param list<string> $lines lignes du VEVENT en plus de l'UID et du lien */
	private function updated(array $lines): CalendarObjectUpdatedEvent {
		$ics = implode("\r\n", [
			'BEGIN:VCALENDAR', 'VERSION:2.0', 'BEGIN:VEVENT', 'UID:x', 'LOCATION:https://meet.empreinte.live/274',
			...$lines,
			'END:VEVENT', 'END:VCALENDAR', '',
		]);
		return new CalendarObjectUpdatedEvent(1, ['principaluri' => 'principals/users/u'], [], ['calendardata' => $ics]);
	}

	/** Donnees envoyees a l'API pour une modification de l'evenement. */
	private function sentFor(array $lines): array {
		$sent = null;
		$this->api->expects($this->once())->method('updateLive')->with('u', '274')->willReturnCallback(
			function ($user, $id, array $data) use (&$sent): array {
				$sent = $data;
				return [];
			}
		);
		$this->listener->handle($this->updated($lines));
		return $sent;
	}

	private function expectLog(string $action, ?string $actor): void {
		$this->logger->expects($this->once())->method('info')->with(
			$this->anything(),
			['app' => 'empreintelive', 'action' => $action, 'actor' => $actor, 'owner' => 'u', 'liveId' => '274'],
		);
	}

	public function testOwnerUpdateReachesTheMeeting(): void {
		$this->expectLog('update', 'u');
		$this->assertSame('Titre', $this->sentFor(['SUMMARY:Titre'])['title']);
	}

	public function testOwnerDeletionIsLogged(): void {
		$this->expectLog('delete', 'u');
		$this->api->expects($this->once())->method('deleteLive')->with('u', '274');
		$this->listener->handle($this->empreinteEvent());
	}

	/** @dataProvider otherActors */
	public function testOthersNeverUpdateTheMeeting(?string $actor): void {
		$this->actor = $actor;
		$this->expectLog('update', $actor);
		$this->api->expects($this->never())->method($this->anything());
		$this->listener->handle($this->updated(['SUMMARY:Titre']));
	}

	/** @dataProvider otherActors */
	public function testOthersNeverDeleteTheMeeting(?string $actor): void {
		$this->actor = $actor;
		$this->expectLog('delete', $actor);
		$this->api->expects($this->never())->method($this->anything());
		$this->listener->handle($this->empreinteEvent());
	}

	/** @dataProvider otherActors */
	public function testOthersNeverDeleteTheMeetingThroughTheTrash(?string $actor): void {
		$this->actor = $actor;
		$this->expectLog('delete', $actor);
		$this->api->expects($this->never())->method($this->anything());
		$data = $this->empreinteEvent()->getObjectData();
		$this->listener->handle(new CalendarObjectMovedToTrashEvent(1, ['principaluri' => 'principals/users/u'], [], $data));
	}

	public static function otherActors(): array {
		return ['collegue' => ['collegue'], 'aucune session' => [null]];
	}

	/** @dataProvider ends */
	public function testEndOfTheEvent(array $lines, ?string $expected): void {
		$this->assertSame($expected, $this->sentFor($lines)['endTime']);
	}

	public static function ends(): array {
		return [
			'DTEND' => [['DTSTART:20260101T100000Z', 'DTEND:20260101T103000Z'], '2026-01-01T10:30:00+00:00'],
			'DURATION' => [['DTSTART:20260101T100000Z', 'DURATION:PT1H30M'], '2026-01-01T11:30:00+00:00'],
			'DURATION avec fuseau' => [['DTSTART;TZID=Europe/Paris:20260701T100000', 'DURATION:PT45M'], '2026-07-01T10:45:00+02:00'],
			// L'heure par defaut est posee par EmpreinteApiService::livePayload().
			'ni l\'un ni l\'autre' => [['DTSTART:20260101T100000Z'], null],
		];
	}

	/** @dataProvider descriptions */
	public function testCleanDescription(string $description, string $expected): void {
		$m = new ReflectionMethod(CalendarObjectListener::class, 'cleanDescription');
		$m->setAccessible(true);
		$this->assertSame($expected, $m->invoke($this->listener, $description));
	}

	public static function descriptions(): array {
		$line = 'Visioconférence EMPREINTE : https://join.empreinte.live/fr?room=274-x';
		return [
			'note sous le lien' => ["Ordre du jour\n\n$line\nApporter le devis", "Ordre du jour\n\nApporter le devis"],
			'lien seul' => [$line, ''],
			'fins de ligne CRLF' => ["Ordre du jour\r\n$line\r\nApporter le devis", "Ordre du jour\r\nApporter le devis"],
			'lien en derniere ligne' => ["Ordre du jour\n\n$line", 'Ordre du jour'],
			'sans lien' => ['Ordre du jour', 'Ordre du jour'],
			'mention dans une phrase' => ['Voir Visioconférence EMPREINTE : salle 2', 'Voir Visioconférence EMPREINTE : salle 2'],
			'UTF-8 invalide' => ["Note \xE9", "Note \xE9"],
		];
	}
}

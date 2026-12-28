<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 EMPREINTE
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\EmpreinteLive\Tests\Unit\Service;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\EmpreinteLive\Service\CalendarEventService;
use OCA\EmpreinteLive\Service\SyncGuard;
use OCP\Calendar\ICalendar;
use OCP\Calendar\ICalendarEventBuilder;
use OCP\Calendar\ICreateFromString;
use OCP\Calendar\IManager;
use OCP\Constants;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Calendrier a la fois inscriptible (ICreateFromString) et introspectable (ICalendar). */
interface WritableTestCalendar extends ICreateFromString, ICalendar {
}

class CalendarEventServiceTest extends TestCase {
	private function calendar(string $uri, int $perms = Constants::PERMISSION_CREATE, bool $deleted = false, string $key = '7'): WritableTestCalendar {
		$calendar = $this->createMock(WritableTestCalendar::class);
		$calendar->method('isDeleted')->willReturn($deleted);
		$calendar->method('getPermissions')->willReturn($perms);
		$calendar->method('getUri')->willReturn($uri);
		$calendar->method('getKey')->willReturn($key);
		return $calendar;
	}

	/** ICS minimal dont le liveId (room=<id>) est resolvable depuis LOCATION. */
	private function icsWithLiveId(string $liveId): string {
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:$liveId\r\nLOCATION:https://join.empreinte.live/fr?room=$liveId-simple_live_x&token=t\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
	}

	private function builderWriting(ICreateFromString $target, string $uid = 'uid-123', ?string $expectedLocation = null): ICalendarEventBuilder {
		$builder = $this->createMock(ICalendarEventBuilder::class);
		$builder->method('setSummary')->willReturnSelf();
		$builder->method('setStartDate')->willReturnSelf();
		$builder->method('setEndDate')->willReturnSelf();
		$builder->method('setDescription')->willReturnSelf();
		if ($expectedLocation !== null) {
			$builder->expects($this->once())->method('setLocation')->with($expectedLocation)->willReturnSelf();
		} else {
			$builder->method('setLocation')->willReturnSelf();
		}
		$builder->expects($this->once())->method('createInCalendar')->with($target)->willReturn($uid);
		return $builder;
	}

	public function testUsesDedicatedCalendarWhenItAlreadyExists(): void {
		$empreinte = $this->calendar('empreinte-live');

		$manager = $this->createMock(IManager::class);
		$manager->method('getCalendarsForPrincipal')->with('principals/users/u')->willReturn([$empreinte]);
		$manager->method('createEventBuilder')->willReturn($this->builderWriting($empreinte, 'uid-1', 'https://meet.empreinte.live/274'));

		$dav = $this->createMock(CalDavBackend::class);
		// Le calendrier existe deja : on ne doit jamais tenter de le recreer.
		$dav->expects($this->never())->method('createCalendar');

		$svc = new CalendarEventService($manager, $dav, $this->createMock(IUserManager::class), new SyncGuard(), $this->createMock(LoggerInterface::class));
		$uid = $svc->createEventForLive('u',
			['participant_url' => 'https://meet.empreinte.live/274'],
			['title' => 'T', 'startTime' => '2026-01-01T10:00:00Z', 'endTime' => '2026-01-01T11:00:00Z'],
		);

		$this->assertSame('uid-1', $uid);
	}

	public function testEventAlwaysCarriesParticipantUrl(): void {
		// Meme pour le createur : le lien organisateur ne va jamais dans l'evenement.
		$live = [
			'admin_url' => 'https://join.empreinte.live/fr?room=401-admin',
			'participant_url' => 'https://join.empreinte.live/fr?room=401-participant',
			'created_by' => 'empadmin@empreinte.dev',
		];

		$empreinte = $this->calendar('empreinte-live');
		$manager = $this->createMock(IManager::class);
		$manager->method('getCalendarsForPrincipal')->willReturn([$empreinte]);
		$manager->method('createEventBuilder')->willReturn(
			$this->builderWriting($empreinte, 'uid-part', 'https://join.empreinte.live/fr?room=401-participant'),
		);
		$svc = new CalendarEventService($manager, $this->createMock(CalDavBackend::class), $this->createMock(IUserManager::class), new SyncGuard(), $this->createMock(LoggerInterface::class));
		$this->assertSame('uid-part', $svc->createEventForLive(
			'u', $live, ['startTime' => '2026-01-01T10:00:00Z'],
		));
	}

	public function testCreatesDedicatedCalendarWhenMissingThenWritesToIt(): void {
		$personal = $this->calendar('personal');
		$empreinte = $this->calendar('empreinte-live');

		$manager = $this->createMock(IManager::class);
		// 1er appel : le calendrier dedie n'existe pas encore. 2e appel (apres creation) : il est la.
		$manager->method('getCalendarsForPrincipal')->willReturnOnConsecutiveCalls([$personal], [$personal, $empreinte]);
		$manager->method('createEventBuilder')->willReturn($this->builderWriting($empreinte, 'uid-2'));

		$dav = $this->createMock(CalDavBackend::class);
		$dav->expects($this->once())->method('createCalendar')->with(
			'principals/users/u',
			'empreinte-live',
			$this->callback(fn (array $p) => ($p['{DAV:}displayname'] ?? null) === 'EMPREINTE Live'
				&& ($p['{http://apple.com/ns/ical/}calendar-color'] ?? null) === '#660099'),
		);

		$svc = new CalendarEventService($manager, $dav, $this->createMock(IUserManager::class), new SyncGuard(), $this->createMock(LoggerInterface::class));
		$uid = $svc->createEventForLive('u', ['participant_url' => 'x'], ['startTime' => '2026-01-01T10:00:00Z']);

		$this->assertSame('uid-2', $uid);
	}

	public function testFallsBackToWritableCalendarWhenCreationFails(): void {
		$personal = $this->calendar('personal');

		$manager = $this->createMock(IManager::class);
		// Le calendrier dedie reste introuvable (creation en echec) -> fallback sur "personal".
		$manager->method('getCalendarsForPrincipal')->willReturn([$personal]);
		$manager->method('createEventBuilder')->willReturn($this->builderWriting($personal, 'uid-3'));

		$dav = $this->createMock(CalDavBackend::class);
		$dav->method('createCalendar')->willThrowException(new \RuntimeException('boom'));

		$svc = new CalendarEventService($manager, $dav, $this->createMock(IUserManager::class), new SyncGuard(), $this->createMock(LoggerInterface::class));
		$uid = $svc->createEventForLive('u', ['participant_url' => 'x'], ['startTime' => '2026-01-01T10:00:00Z']);

		$this->assertSame('uid-3', $uid);
	}

	public function testReturnsNullWhenNoWritableCalendar(): void {
		$manager = $this->createMock(IManager::class);
		$manager->method('getCalendarsForPrincipal')->willReturn([]);

		$dav = $this->createMock(CalDavBackend::class);
		$dav->method('createCalendar')->willThrowException(new \RuntimeException('boom'));

		$svc = new CalendarEventService($manager, $dav, $this->createMock(IUserManager::class), new SyncGuard(), $this->createMock(LoggerInterface::class));
		$this->assertNull($svc->createEventForLive('u', ['participant_url' => 'x'], ['startTime' => '2026-01-01T10:00:00Z']));
	}

	public function testAttendeesAddedWithOrganizerWhenUserHasEmail(): void {
		$empreinte = $this->calendar('empreinte-live');

		$builder = $this->createMock(ICalendarEventBuilder::class);
		$builder->method('setSummary')->willReturnSelf();
		$builder->method('setStartDate')->willReturnSelf();
		$builder->method('setEndDate')->willReturnSelf();
		$builder->method('setDescription')->willReturnSelf();
		$builder->method('setLocation')->willReturnSelf();
		$builder->expects($this->once())->method('setOrganizer')->with('me@corp.fr', 'Moi')->willReturnSelf();
		// L'organisateur est exclu, les doublons aussi -> 2 participants distincts.
		$builder->expects($this->exactly(2))->method('addAttendee')->willReturnSelf();
		$builder->method('createInCalendar')->willReturn('uid-att');

		$manager = $this->createMock(IManager::class);
		$manager->method('getCalendarsForPrincipal')->willReturn([$empreinte]);
		$manager->method('createEventBuilder')->willReturn($builder);

		$user = $this->createMock(IUser::class);
		$user->method('getEMailAddress')->willReturn('me@corp.fr');
		$user->method('getDisplayName')->willReturn('Moi');
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->with('u')->willReturn($user);

		$svc = new CalendarEventService($manager, $this->createMock(CalDavBackend::class), $users, new SyncGuard(), $this->createMock(LoggerInterface::class));
		$uid = $svc->createEventForLive('u', ['participant_url' => 'x'], [
			'startTime' => '2026-01-01T10:00:00Z',
			'attendees' => ['alice@corp.fr', 'ALICE@corp.fr', 'me@corp.fr', 'bob@corp.fr', 'not-an-email'],
		]);

		$this->assertSame('uid-att', $uid);
	}

	public function testAttendeesSkippedWhenUserHasNoEmail(): void {
		$empreinte = $this->calendar('empreinte-live');

		$builder = $this->createMock(ICalendarEventBuilder::class);
		$builder->method('setSummary')->willReturnSelf();
		$builder->method('setStartDate')->willReturnSelf();
		$builder->method('setEndDate')->willReturnSelf();
		$builder->method('setDescription')->willReturnSelf();
		$builder->method('setLocation')->willReturnSelf();
		// Pas d'email organisateur -> aucun ATTENDEE (sinon le planificateur echoue).
		$builder->expects($this->never())->method('setOrganizer');
		$builder->expects($this->never())->method('addAttendee');
		$builder->method('createInCalendar')->willReturn('uid-noatt');

		$manager = $this->createMock(IManager::class);
		$manager->method('getCalendarsForPrincipal')->willReturn([$empreinte]);
		$manager->method('createEventBuilder')->willReturn($builder);

		$user = $this->createMock(IUser::class);
		$user->method('getEMailAddress')->willReturn('');
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($user);

		$svc = new CalendarEventService($manager, $this->createMock(CalDavBackend::class), $users, new SyncGuard(), $this->createMock(LoggerInterface::class));
		$uid = $svc->createEventForLive('u', ['participant_url' => 'x'], [
			'startTime' => '2026-01-01T10:00:00Z',
			'attendees' => ['alice@corp.fr'],
		]);

		$this->assertSame('uid-noatt', $uid);
	}

	public function testPruneRemovesForeignEmpreinteEventsOnlyUnderGuard(): void {
		$empreinte = $this->calendar('empreinte-live', Constants::PERMISSION_CREATE, false, '7');

		$manager = $this->createMock(IManager::class);
		$manager->method('getCalendarsForPrincipal')->willReturn([$empreinte]);

		$dav = $this->createMock(CalDavBackend::class);
		$dav->method('getCalendarObjects')->with(7)->willReturn([
			['uri' => 'keep.ics'],     // liveId 100 -> conserve (dans keep)
			['uri' => 'foreign.ics'],  // liveId 200 -> retire (autre compte)
			['uri' => 'plain.ics'],    // pas une visio EMPREINTE -> jamais touche
		]);
		$dav->method('getCalendarObject')->willReturnMap([
			[7, 'keep.ics', CalDavBackend::CALENDAR_TYPE_CALENDAR, ['calendardata' => $this->icsWithLiveId('100')]],
			[7, 'foreign.ics', CalDavBackend::CALENDAR_TYPE_CALENDAR, ['calendardata' => $this->icsWithLiveId('200')]],
			[7, 'plain.ics', CalDavBackend::CALENDAR_TYPE_CALENDAR, ['calendardata' => "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:p\r\nLOCATION:Paris\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"]],
		]);
		// Seul l'evenement de l'autre compte est supprime, en dur (forceDeletePermanently=true).
		$dav->expects($this->once())->method('deleteCalendarObject')
			->with(7, 'foreign.ics', CalDavBackend::CALENDAR_TYPE_CALENDAR, true);

		$guard = new SyncGuard();
		$svc = new CalendarEventService($manager, $dav, $this->createMock(IUserManager::class), $guard, $this->createMock(LoggerInterface::class));

		$removed = $svc->pruneForeignEvents('u', ['100']);

		$this->assertSame(1, $removed);
		$this->assertFalse($guard->isSuppressed(), 'le garde doit etre relache apres le prune');
	}

	public function testReadOnlyCalendarIsSkipped(): void {
		$readonly = $this->calendar('contact_birthdays', Constants::PERMISSION_READ);

		$manager = $this->createMock(IManager::class);
		$manager->method('getCalendarsForPrincipal')->willReturn([$readonly]);
		// Ni calendrier dedie ni calendrier inscriptible -> pas de builder cree.
		$manager->expects($this->never())->method('createEventBuilder');

		$dav = $this->createMock(CalDavBackend::class);
		$dav->method('createCalendar')->willThrowException(new \RuntimeException('boom'));

		$svc = new CalendarEventService($manager, $dav, $this->createMock(IUserManager::class), new SyncGuard(), $this->createMock(LoggerInterface::class));
		$this->assertNull($svc->createEventForLive('u', ['participant_url' => 'x'], ['startTime' => '2026-01-01T10:00:00Z']));
	}

	/** Service ecrivant dans le calendrier dedie ; $written recoit ce que porte l'evenement. */
	private function serviceCapturing(array &$written, ?LoggerInterface $logger = null): CalendarEventService {
		$empreinte = $this->calendar('empreinte-live');
		$manager = $this->createMock(IManager::class);
		$manager->method('getCalendarsForPrincipal')->willReturn([$empreinte]);
		$manager->method('createEventBuilder')->willReturnCallback(function () use (&$written): ICalendarEventBuilder {
			$event = [];
			$builder = $this->createMock(ICalendarEventBuilder::class);
			foreach (['setStartDate', 'setEndDate', 'setDescription', 'setLocation'] as $setter) {
				$builder->method($setter)->willReturnCallback(function ($value) use (&$event, $setter, $builder) {
					$event[$setter] = $value;
					return $builder;
				});
			}
			$builder->method('createInCalendar')->willReturnCallback(function () use (&$event, &$written): string {
				$written[] = $event;
				return 'uid';
			});
			return $builder;
		});
		return new CalendarEventService(
			$manager,
			$this->createMock(CalDavBackend::class),
			$this->createMock(IUserManager::class),
			new SyncGuard(),
			$logger ?? $this->createMock(LoggerInterface::class),
		);
	}

	/** @dataProvider livesWithoutParticipantLink */
	public function testNoEventWithoutParticipantLink(array $live): void {
		$written = [];
		$logged = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly(2))->method('warning')->willReturnCallback(
			function (string $message, array $context) use (&$logged): void {
				$logged[] = $message . json_encode($context);
			}
		);
		$svc = $this->serviceCapturing($written, $logger);

		$this->assertNull($svc->createEventForLive('u', $live, ['startTime' => '2026-01-01T10:00:00Z']));
		$this->assertSame(0, $svc->backfillMissingEvents('u', [$live]));

		$this->assertSame([], $written);
		$this->assertStringContainsString('401', $logged[0]);
		$this->assertStringNotContainsString('ORGA', implode('', $logged), 'aucun lien dans les logs');
	}

	public static function livesWithoutParticipantLink(): array {
		$link = 'https://join.empreinte.live/fr?room=401-x&token=ORGA';
		return [
			'admin_url' => [['id' => 401, 'admin_url' => $link]],
			'url' => [['id' => 401, 'url' => $link]],
			'organiserUrl' => [['id' => 401, 'organiserUrl' => $link]],
			'participant vide' => [['id' => 401, 'participant_url' => '', 'url' => $link, 'admin_url' => $link]],
		];
	}

	public function testCamelCaseParticipantLinkIsAccepted(): void {
		$written = [];
		$this->serviceCapturing($written)->createEventForLive(
			'u', ['participantUrl' => 'https://p', 'url' => 'https://orga'], ['startTime' => '2026-01-01T10:00:00Z'],
		);
		$this->assertSame('https://p', $written[0]['setLocation']);
		$this->assertSame('Visioconférence EMPREINTE : https://p', $written[0]['setDescription']);
	}

	public function testBackfillDoesNotRepublishAnOldLinkLine(): void {
		$written = [];
		$this->serviceCapturing($written)->backfillMissingEvents('u', [[
			'id' => 401,
			'participant_url' => 'https://p',
			'description' => "Ordre du jour\n\nVisioconférence EMPREINTE : https://orga",
			'dateStartDiffusion' => '2026-01-01T10:00:00Z',
		]]);
		$this->assertSame("Ordre du jour\n\nVisioconférence EMPREINTE : https://p", $written[0]['setDescription']);
	}

	/** @dataProvider eventEnds */
	public function testEventEnd(?string $end, string $expected): void {
		$written = [];
		$this->serviceCapturing($written)->createEventForLive(
			'u', ['participant_url' => 'https://p'], ['startTime' => '2026-01-01T10:00:00Z', 'endTime' => $end],
		);
		$this->assertSame($expected, $written[0]['setEndDate']->format('H:i'));
	}

	public static function eventEnds(): array {
		return [
			'absente' => [null, '11:00'],
			'egale au debut' => ['2026-01-01T10:00:00Z', '11:00'],
			'avant le debut' => ['2026-01-01T09:00:00Z', '11:00'],
			'valide' => ['2026-01-01T10:30:00Z', '10:30'],
		];
	}
}

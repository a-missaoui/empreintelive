<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 EMPREINTE
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Horaires d'une reunion. Sans heure de fin, ou avec une fin qui ne suit pas le
 * debut, une reunion dure une heure : meme regle que defaultEnd() et endOf() dans
 * src/utils/meetings.js.
 */

namespace OCA\EmpreinteLive\Service;

use DateTimeImmutable;
use Throwable;
use function is_string;

final class MeetingSchedule {
	public static function parse(mixed $iso): ?DateTimeImmutable {
		if (!is_string($iso) || $iso === '') {
			return null;
		}
		try {
			return new DateTimeImmutable($iso);
		} catch (Throwable) {
			return null;
		}
	}

	public static function end(DateTimeImmutable $start, ?DateTimeImmutable $end): DateTimeImmutable {
		return $end !== null && $end > $start ? $end : $start->modify('+1 hour');
	}
}

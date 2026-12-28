<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 EMPREINTE
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Lien d'une reunion destine a etre publie (evenement calendrier, message Talk).
 * Une seule regle, la meme que participantLink() dans src/utils/meetings.js : le
 * lien participant, ou rien. Le lien organisateur donne les droits d'animation a
 * quiconque l'ouvre, et le lien generique (url) peut etre le lien organisateur.
 */

namespace OCA\EmpreinteLive\Service;

use function is_string;
use function preg_replace;
use function trim;

final class MeetingLink {
	/**
	 * @param array<string,mixed> $live La reunion, sous l'une des formes de l'API
	 * @return string|null Le lien participant, ou null s'il est inconnu
	 */
	public static function participant(array $live): ?string {
		foreach (['participant_url', 'participantUrl'] as $key) {
			$url = $live[$key] ?? null;
			if (is_string($url) && $url !== '') {
				return $url;
			}
		}
		return null;
	}

	/** Ligne ajoutee a la description de l'evenement calendrier. */
	public static function descriptionLine(string $url): string {
		return 'Visioconférence EMPREINTE : ' . $url;
	}

	/** Retire cette ligne, et elle seule : le texte place dessous est conserve. */
	public static function stripDescriptionLine(string $description): string {
		$stripped = preg_replace('/^Visioconf\x{00E9}rence EMPREINTE\s*:[^\r\n]*(?:\R|$)/mu', '', $description);
		return trim((string)($stripped ?? $description));
	}
}

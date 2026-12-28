/**
 * SPDX-FileCopyrightText: 2026 EMPREINTE
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Adresse de la salle : « ?live=<id> ». Un rechargement rouvre la même réunion et
 * « Précédent » revient à la liste.
 */

/** Marque les entrées d'historique ajoutées par la page elle-même. */
const MARK = 'empreintelive-room'

/**
 * @return {string|null} Réunion demandée par l'adresse courante.
 */
export function requestedRoom() {
	return new URLSearchParams(window.location.search).get('live') || null
}

/**
 * Ajoute la salle à l'historique, au-dessus de la liste.
 *
 * @param {string} id - Identifiant de la réunion.
 */
export function pushRoom(id) {
	const url = window.location.pathname + '?live=' + encodeURIComponent(id)
	window.history.pushState({ [MARK]: true }, '', url)
}

/**
 * @return {boolean} Vrai si la liste se trouve juste derrière dans l'historique.
 */
export function hasRoomEntry() {
	return window.history.state?.[MARK] === true
}

/** Arrivée directe dans la salle : l'adresse redevient celle de la liste. */
export function replaceWithList() {
	window.history.replaceState(null, '', window.location.pathname)
}

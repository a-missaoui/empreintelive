/**
 * SPDX-FileCopyrightText: 2026 EMPREINTE
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Adresse de la salle (src/utils/roomHistory.js).
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { hasRoomEntry, pushRoom, replaceWithList, requestedRoom } from '../src/utils/roomHistory.js'

beforeEach(() => {
	const location = { pathname: '/apps/empreintelive/', search: '' }
	const go = (state, _, url) => {
		history.state = state
		location.search = url.includes('?') ? url.slice(url.indexOf('?')) : ''
	}
	const history = { state: null, pushState: vi.fn(go), replaceState: vi.fn(go) }
	vi.stubGlobal('window', { location, history })
})

describe('adresse de la salle', () => {
	it('ouvrir une réunion ajoute ?live=<id> à l\'historique', () => {
		pushRoom('42')
		expect(window.history.pushState).toHaveBeenCalledWith(expect.anything(), '', '/apps/empreintelive/?live=42')
		expect(requestedRoom()).toBe('42')
		expect(hasRoomEntry()).toBe(true)
	})

	it('une arrivée directe n\'a pas la liste derrière elle', () => {
		window.location.search = '?live=42'
		expect(requestedRoom()).toBe('42')
		expect(hasRoomEntry()).toBe(false)
	})

	it('revenir à la liste retire la réunion de l\'adresse', () => {
		window.location.search = '?live=42&talk=abc'
		replaceWithList()
		expect(requestedRoom()).toBeNull()
	})
})

<!--
  - SPDX-FileCopyrightText: 2026 EMPREINTE
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Réunions du compte : en cours, aujourd'hui, à venir, terminées.
-->
<template>
	<div class="ec-list" :aria-busy="loading">
		<NcLoadingIcon v-if="loading && !meetings.length" :size="32" class="ec-list__loading" />

		<NcEmptyContent
			v-else-if="!meetings.length"
			:name="t('empreintelive', 'No video meetings')"
			:description="t('empreintelive', 'Create your first meeting and invite your participants.')">
			<template #icon>
				<VideoIcon />
			</template>
			<template #action>
				<NcButton variant="primary" @click="$emit('create')">
					{{ t('empreintelive', 'New meeting') }}
				</NcButton>
			</template>
		</NcEmptyContent>

		<template v-else>
			<!-- En cours : en tête et mise en avant, c'est ce qu'on vient chercher. -->
			<section v-if="groups.live.length" class="ec-group" aria-labelledby="ec-group-live">
				<h3 id="ec-group-live" class="ec-group__title">
					{{ t('empreintelive', 'In progress') }}
				</h3>
				<ul class="ec-group__items">
					<MeetingItem
						v-for="m in groups.live"
						:key="meetingId(m)"
						:meeting="m"
						:now="now"
						:talkAvailable="talkAvailable"
						v-on="itemListeners(m)" />
				</ul>
			</section>

			<section
				v-for="group in dayGroups"
				:key="group.key"
				class="ec-group"
				:aria-labelledby="'ec-group-' + group.key">
				<h3 :id="'ec-group-' + group.key" class="ec-group__title">
					{{ group.name }}
				</h3>
				<p v-if="!group.meetings.length" class="ec-group__none">
					{{ group.empty }}
				</p>
				<ul v-else class="ec-group__items">
					<MeetingItem
						v-for="m in group.meetings"
						:key="meetingId(m)"
						:meeting="m"
						:now="now"
						:talkAvailable="talkAvailable"
						v-on="itemListeners(m)" />
				</ul>
			</section>

			<!-- Terminées repliées : la page reste courte. Masqué s'il n'y en a aucune. -->
			<section v-if="groups.past.length" class="ec-group" aria-labelledby="ec-group-past">
				<h3 id="ec-group-past" class="ec-group__title">
					{{ t('empreintelive', 'Ended meetings') }}
				</h3>
				<NcButton
					variant="tertiary"
					:aria-expanded="showPast ? 'true' : 'false'"
					@click="showPast = !showPast">
					<template #icon>
						<ChevronUp v-if="showPast" :size="20" />
						<ChevronDown v-else :size="20" />
					</template>
					{{ showPast
						? t('empreintelive', 'Hide ended meetings')
						: n('empreintelive', 'Show %n ended meeting', 'Show %n ended meetings', groups.past.length) }}
				</NcButton>
				<ul v-if="showPast" class="ec-group__items">
					<MeetingItem
						v-for="m in groups.past"
						:key="meetingId(m)"
						:meeting="m"
						:now="now"
						:talkAvailable="talkAvailable"
						v-on="itemListeners(m)" />
				</ul>
			</section>
		</template>

		<ShareInConversationDialog
			v-if="sharing"
			:link="sharing"
			@close="sharing = null" />
	</div>
</template>

<script>
import { showConfirmation, showError, showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import ChevronDown from 'vue-material-design-icons/ChevronDown.vue'
import ChevronUp from 'vue-material-design-icons/ChevronUp.vue'
import VideoIcon from 'vue-material-design-icons/Video.vue'
import MeetingItem from './MeetingItem.vue'
import ShareInConversationDialog from './ShareInConversationDialog.vue'
import api from '../services/api.js'
import talk from '../services/talk.js'
import { groupMeetings, meetingId, participantLink } from '../utils/meetings.js'

export default {
	name: 'MeetingList',
	components: {
		ChevronDown,
		ChevronUp,
		MeetingItem,
		NcButton,
		NcEmptyContent,
		NcLoadingIcon,
		ShareInConversationDialog,
		VideoIcon,
	},

	emits: ['open', 'create', 'notConnected'],

	data() {
		return {
			loading: false,
			meetings: [],
			// Rafraîchi chaque minute : une réunion passe « en cours » puis
			// « terminée » sans qu'on recharge la page.
			now: Date.now(),
			clock: null,
			// Talk activé pour l'utilisateur : sans lui, aucun bouton Talk.
			talkAvailable: loadState('empreintelive', 'talk-available', false),
			// Lien participant en cours de publication dans une conversation.
			sharing: null,
			// Réunions terminées dépliées.
			showPast: false,
		}
	},

	computed: {
		groups() {
			return groupMeetings(this.meetings, this.now)
		},

		dayGroups() {
			return [
				{
					key: 'today',
					name: this.t('empreintelive', 'Today'),
					empty: this.t('empreintelive', 'Nothing else planned today'),
					meetings: this.groups.today,
				},
				{
					key: 'upcoming',
					name: this.t('empreintelive', 'Upcoming'),
					empty: this.t('empreintelive', 'No upcoming meetings'),
					meetings: this.groups.upcoming,
				},
			]
		},
	},

	async mounted() {
		await this.reload()
		this.clock = setInterval(() => {
			this.now = Date.now()
		}, 60000)
	},

	beforeUnmount() {
		clearInterval(this.clock)
	},

	methods: {
		meetingId,

		/**
		 * Les mêmes actions pour toutes les réunions, quel que soit leur groupe.
		 *
		 * @param {object} m - La visioconférence.
		 * @return {object} Écouteurs à brancher sur la ligne.
		 */
		itemListeners(m) {
			return {
				open: () => this.$emit('open', m),
				copy: () => this.copyLink(m),
				talk: () => this.createConversation(m),
				share: () => { this.sharing = participantLink(m) },
				remove: () => this.confirmRemove(m),
			}
		},

		async reload() {
			this.loading = true
			try {
				this.meetings = await api.listMeetings()
				this.now = Date.now()
			} catch (e) {
				if (e?.response?.data?.error === 'not_connected') {
					this.$emit('notConnected', e.response.data.message ?? '')
					return
				}
				showError(this.t('empreintelive', 'Could not load the video meetings.'))
			} finally {
				this.loading = false
			}
		},

		/**
		 * Supprimer une visio la supprime aussi côté EMPREINTE : ce n'est pas un
		 * geste qu'on fait par erreur en visant le bouton voisin.
		 *
		 * @param {object} m - La visioconférence.
		 */
		async confirmRemove(m) {
			const ok = await showConfirmation({
				name: this.t('empreintelive', 'Delete the video meeting?'),
				text: this.t('empreintelive', '"{title}" will be deleted for all participants.', { title: this.meetingTitle(m) }),
				labelConfirm: this.t('empreintelive', 'Delete'),
				labelReject: this.t('empreintelive', 'Cancel'),
				severity: 'warning',
			})
			if (ok) {
				await this.remove(m)
			}
		},

		async copyLink(m) {
			try {
				// Lien participant : c'est le lien qu'on colle dans un message ou une
				// conversation, il ne doit pas donner les droits d'organisateur.
				await navigator.clipboard.writeText(participantLink(m))
				showSuccess(this.t('empreintelive', 'Link copied.'))
			} catch {
				showError(this.t('empreintelive', 'Could not copy.'))
			}
		},

		/**
		 * Conversation Talk de la réunion : créée au nom de l'utilisateur (Talk
		 * applique ses restrictions de création), avec le lien participant en
		 * premier message, puis ouverte dans un nouvel onglet.
		 *
		 * @param {object} m - La visioconférence.
		 */
		async createConversation(m) {
			try {
				const room = await talk.createRoom(this.meetingTitle(m))
				await talk.postMessage(room.token, participantLink(m))
				window.open(generateUrl('/call/{token}', { token: room.token }), '_blank')
			} catch {
				showError(this.t('empreintelive', 'The Talk conversation could not be created.'))
			}
		},

		async remove(m) {
			const id = meetingId(m)
			if (!id) {
				return
			}
			try {
				await api.deleteLive(id)
				this.meetings = this.meetings.filter((x) => meetingId(x) !== id)
				showSuccess(this.t('empreintelive', 'Video meeting deleted.'))
			} catch {
				showError(this.t('empreintelive', 'Could not delete.'))
			}
		},

		meetingTitle(m) {
			return m?.title || m?.name || this.t('empreintelive', 'Untitled')
		},
	},
}
</script>

<style scoped lang="scss">
.ec-list {
	display: flex;
	flex-direction: column;
	gap: 28px;

	&__loading {
		padding: 32px 0;
	}
}

.ec-group {
	&__title {
		margin: 0 0 8px;
		font-size: 1em;
		font-weight: 600;
		color: var(--color-text-maxcontrast);
	}

	&__none {
		margin: 0;
		color: var(--color-text-maxcontrast);
	}

	// Autant de colonnes que la largeur en permet : une seule sur mobile.
	&__items {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(100%, 420px), 1fr));
		gap: 12px;
		margin: 0;
		padding: 0;
		list-style: none;
	}
}
</style>

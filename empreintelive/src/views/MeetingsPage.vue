<!--
  - SPDX-FileCopyrightText: 2026 EMPREINTE
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ec-root" :class="activeMeeting ? 'ec-root--room' : 'ec-root--page'">
		<!-- Un seul écran à la fois : la salle, ou la liste des réunions. -->
		<MeetingRoom
			v-if="activeMeeting"
			ref="room"
			:key="activeId"
			:meeting="activeMeeting"
			@close="closeRoom" />

		<div v-else class="ec-page">
			<header class="ec-page__head">
				<h2 ref="heading" class="ec-page__title" tabindex="-1">
					{{ t('empreintelive', 'EMPREINTE Live') }}
				</h2>

				<div v-if="connected" class="ec-page__tools">
					<NcButton variant="primary" @click="creating = true">
						<template #icon>
							<Plus :size="20" />
						</template>
						{{ t('empreintelive', 'New meeting') }}
					</NcButton>
					<NcButton
						variant="tertiary"
						:aria-label="t('empreintelive', 'Refresh')"
						:title="t('empreintelive', 'Refresh')"
						@click="refreshMeetings">
						<template #icon>
							<Refresh :size="20" />
						</template>
					</NcButton>
					<NcActions
						:aria-label="t('empreintelive', 'EMPREINTE account')"
						:title="t('empreintelive', 'EMPREINTE account')"
						forceMenu>
						<template #icon>
							<AccountCircle :size="20" />
						</template>
						<NcActionText>
							<template #icon>
								<CheckCircle :size="20" />
							</template>
							{{ accountEmail
								? t('empreintelive', 'Connected as {email}', { email: accountEmail })
								: t('empreintelive', 'EMPREINTE account connected.') }}
						</NcActionText>
						<NcActionButton :closeAfterClick="true" @click="onLogout">
							<template #icon>
								<Logout :size="20" />
							</template>
							{{ t('empreintelive', 'Disconnect account') }}
						</NcActionButton>
					</NcActions>
				</div>
			</header>

			<div v-if="loading" class="ec-center">
				<NcLoadingIcon :size="32" />
			</div>

			<!-- Non connecté : formulaire login / register -->
			<div v-else-if="!connected" class="ec-page__connect">
				<p>{{ t('empreintelive', 'Connect your EMPREINTE account to create and manage your video meetings from Nextcloud.') }}</p>
				<!-- Compte refusé par EMPREINTE : motif renvoyé par l'API. -->
				<NcNoteCard v-if="connectionReason" type="warning">
					{{ connectionReason }}
				</NcNoteCard>
				<ConnectionForm @connected="onConnected" />
			</div>

			<template v-else>
				<MeetingList
					ref="list"
					@open="openRoom"
					@create="creating = true"
					@notConnected="onRejected" />

				<!-- Le bot Talk existe mais rien ne l'annonce : on le dit ici. -->
				<TalkBotHint v-if="talkAvailable" />
			</template>
		</div>

		<NewMeetingDialog
			v-if="creating"
			@close="creating = false"
			@created="onCreated"
			@notConnected="onRejected" />

		<!-- Lien publié par le bot Talk : ?live=<id>&talk=<token> -->
		<InviteMembersDialog
			v-if="invite"
			:liveId="invite.liveId"
			:token="invite.token"
			@close="invite = null" />
	</div>
</template>

<script>
import { showConfirmation, showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionText from '@nextcloud/vue/components/NcActionText'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import AccountCircle from 'vue-material-design-icons/AccountCircle.vue'
import CheckCircle from 'vue-material-design-icons/CheckCircle.vue'
import Logout from 'vue-material-design-icons/Logout.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import Refresh from 'vue-material-design-icons/Refresh.vue'
import ConnectionForm from '../components/ConnectionForm.vue'
import InviteMembersDialog from '../components/InviteMembersDialog.vue'
import MeetingList from '../components/MeetingList.vue'
import MeetingRoom from '../components/MeetingRoom.vue'
import NewMeetingDialog from '../components/NewMeetingDialog.vue'
import TalkBotHint from '../components/TalkBotHint.vue'
import api from '../services/api.js'
import { meetingId } from '../utils/meetings.js'
import { hasRoomEntry, pushRoom, replaceWithList, requestedRoom } from '../utils/roomHistory.js'

export default {
	name: 'MeetingsPage',
	components: {
		AccountCircle,
		CheckCircle,
		ConnectionForm,
		InviteMembersDialog,
		Logout,
		MeetingList,
		MeetingRoom,
		NcActionButton,
		NcActions,
		NcActionText,
		NcButton,
		NcLoadingIcon,
		NcNoteCard,
		NewMeetingDialog,
		Plus,
		Refresh,
		TalkBotHint,
	},

	data() {
		return {
			loading: true,
			connected: false,
			// Reunion affichee dans la page composite, ou null pour la liste.
			activeMeeting: null,
			// Boîte de dialogue « Nouvelle réunion » ouverte.
			creating: false,
			// Invitation des membres d'une conversation Talk, ou null.
			invite: null,
			// Motif donné par EMPREINTE quand il refuse le compte.
			connectionReason: '',
			// Adresse du compte EMPREINTE connecté.
			accountEmail: '',
			// Talk activé pour l'utilisateur : sans lui, aucune mention du bot.
			talkAvailable: loadState('empreintelive', 'talk-available', false),
		}
	},

	computed: {
		activeId() {
			return meetingId(this.activeMeeting)
		},
	},

	async mounted() {
		window.addEventListener('popstate', this.onPopState)
		await this.fetchStatus()
		await this.openRequestedMeeting()
		this.openRequestedInvitation()
	},

	beforeUnmount() {
		window.removeEventListener('popstate', this.onPopState)
	},

	methods: {
		/**
		 * « ?live=<id> » : ouverture directe d'une réunion, depuis l'app Files, un
		 * rechargement de la salle ou le bouton « Suivant » du navigateur.
		 */
		async openRequestedMeeting() {
			const id = requestedRoom()
			if (!id || !this.connected) {
				return
			}
			try {
				const meetings = await api.listMeetings()
				// L'utilisateur a pu revenir à la liste pendant le chargement.
				if (requestedRoom() === id) {
					this.activeMeeting = meetings.find((m) => meetingId(m) === id) ?? null
				}
			} catch {
				// Réunion introuvable ou liste indisponible : on reste sur la liste.
			}
		},

		/**
		 * « ?live=<id>&talk=<token> » : lien « Inviter les membres » publié par le
		 * bot dans une conversation Talk.
		 */
		openRequestedInvitation() {
			const params = new URLSearchParams(window.location.search)
			const liveId = params.get('live')
			const token = params.get('talk')
			if (this.connected && liveId && token) {
				this.invite = { liveId, token }
			}
		},

		openRoom(meeting) {
			pushRoom(meetingId(meeting))
			this.activeMeeting = meeting
		},

		/** Retour à la liste, par le bouton de la salle. */
		async closeRoom() {
			if (!await this.confirmLeave()) {
				return
			}
			if (hasRoomEntry()) {
				// Entrée ajoutée par openRoom() : on la dépile, « Précédent » reste juste.
				this.leaveConfirmed = true
				window.history.back()
				return
			}
			// Arrivée directe par un lien : aucune liste derrière dans l'historique.
			replaceWithList()
			this.showList()
		},

		/** « Précédent » et « Suivant » du navigateur. */
		async onPopState() {
			const id = requestedRoom()
			if (id === this.activeId) {
				return
			}
			if (this.activeMeeting && !this.leaveConfirmed && this.$refs.room?.saving) {
				// Le navigateur a déjà changé d'adresse : on la rétablit, puis on demande.
				pushRoom(this.activeId)
				await this.closeRoom()
				return
			}
			this.leaveConfirmed = false
			if (id === null) {
				this.showList()
			} else {
				await this.openRequestedMeeting()
			}
		},

		/** Quitter la salle pendant l'envoi d'un enregistrement se confirme. */
		async confirmLeave() {
			if (!this.$refs.room?.saving) {
				return true
			}
			return showConfirmation({
				name: this.t('empreintelive', 'Leave the meeting?'),
				text: this.t('empreintelive', 'The recording is still being saved to Nextcloud. Keep this page open.'),
				labelConfirm: this.t('empreintelive', 'Leave'),
				labelReject: this.t('empreintelive', 'Stay'),
				severity: 'warning',
			})
		},

		showList() {
			this.activeMeeting = null
			this.$nextTick(() => this.$refs.heading?.focus())
		},

		async fetchStatus() {
			this.loading = true
			try {
				const { connected, email } = await api.status()
				this.connected = !!connected
				this.accountEmail = email ?? ''
			} catch {
				showError(this.t('empreintelive', 'Could not check the connection.'))
			} finally {
				this.loading = false
			}
		},

		/**
		 * EMPREINTE a refusé le compte (supprimé, jeton expiré) : l'app l'a
		 * déconnecté côté serveur, on repropose la connexion.
		 *
		 * @param {string} reason - Motif donné par EMPREINTE.
		 */
		onRejected(reason) {
			this.creating = false
			this.connected = false
			this.connectionReason = reason
		},

		async onConnected() {
			this.connected = true
			this.connectionReason = ''
			this.openRequestedInvitation()
			// Adresse du compte qui vient d'être connecté, pour le menu du compte.
			try {
				this.accountEmail = (await api.status()).email ?? ''
			} catch {
				this.accountEmail = ''
			}
		},

		async onLogout() {
			try {
				await api.logout()
				this.connected = false
				this.accountEmail = ''
			} catch {
				showError(this.t('empreintelive', 'Could not disconnect.'))
			}
		},

		onCreated() {
			this.creating = false
			this.refreshMeetings()
		},

		refreshMeetings() {
			this.$refs.list?.reload()
		},
	},
}
</script>

<style scoped lang="scss">
.ec-center {
	display: flex;
	justify-content: center;
	padding: 24px 0;
}

// Mode salle : on libère toute la largeur ET toute la hauteur disponibles.
// .app-content de Nextcloud est un élément flex à hauteur définie, donc un
// height: 100% ici se résout correctement jusqu'à l'iframe.
.ec-root--room {
	height: 100%;
	min-height: 0;
	overflow: hidden;
}

.ec-page {
	display: flex;
	flex-direction: column;
	gap: 24px;
	box-sizing: border-box;
	width: 100%;
	padding: 12px 32px 32px;

	&__head {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: 8px 16px;
	}

	&__title {
		margin: 0;
		outline: none;
	}

	&__tools {
		display: flex;
		align-items: center;
		gap: 4px;
	}

	&__connect {
		width: 100%;
		max-width: 480px;
	}

	@media (max-width: 600px) {
		padding: 12px 12px 24px;
	}
}
</style>
